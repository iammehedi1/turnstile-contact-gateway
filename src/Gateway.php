<?php

declare(strict_types=1);

namespace ContactGateway;

use ContactGateway\Security\FormStamp;
use ContactGateway\Verification\Verifier;
use PDO;

/**
 * Accepts a contact submission and queues its deliveries. Checks, cheapest first:
 *
 *   size -> honeypot -> form stamp (fill time) -> validation -> rate limits (IP, email)
 *   -> idempotency replay -> token reuse -> Turnstile siteverify -> duplicate content -> enqueue
 *
 * Nothing is delivered here: a 202 means "durably stored with one queued job per channel".
 * The Worker delivers, retries with backoff, and dead-letters. Every response carries a
 * trace of the stages it passed, used for logs, the conformance vectors and the simulator.
 */
final class Gateway
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Verifier $verifier,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    /**
     * @param array<mixed> $input decoded request body
     * @param bool $signed true when the request came through a verified server-to-server signature
     */
    public function submit(array $input, string $ip, int $bodyBytes, ?string $idempotencyHeader = null, bool $signed = false): Response
    {
        $trace = new Trace();
        $now = $this->clock->now();

        if ($bodyBytes > $this->config->maxBodyBytes) {
            return $trace->stop('size', $this->error(413, 'payload_too_large', 'The request is too large.'));
        }
        $trace->pass('size');

        // Honeypot: a field humans never see. Answer exactly like a success so the bot learns nothing.
        $trap = $input[$this->config->honeypotField] ?? '';
        if ($trap !== '') {
            return $trace->stop('honeypot', $this->accepted('sub_' . bin2hex(random_bytes(12)), 'auto-' . bin2hex(random_bytes(8))), 'trap');
        }
        $trace->pass('honeypot');

        if ($this->config->requireFormStamp) {
            $key = $signed ? $this->config->inboundSecret : $this->config->formStampKey;
            $stamp = is_string($input['form_stamp'] ?? null) ? $input['form_stamp'] : '';
            [$verdict, $wait] = FormStamp::check($stamp, $key, $now, $this->config->minFillSeconds, $this->config->maxFormAge);
            if ($verdict !== FormStamp::OK) {
                $response = match ($verdict) {
                    FormStamp::TOO_FAST => $this->error(400, $verdict, 'That was quick. Wait a moment and send again.', ['retry_after' => $wait], ['Retry-After' => (string) $wait]),
                    FormStamp::EXPIRED => $this->error(400, $verdict, 'This form has expired. Reload the page and send again.'),
                    default => $this->error(400, $verdict, 'This form could not be checked. Reload the page and send again.'),
                };

                return $trace->stop('stamp', $response);
            }
        }
        $trace->pass('stamp');

        if ($idempotencyHeader !== null) {
            $input['idempotency_key'] = trim($idempotencyHeader, " \t\""); // RFC 8941 sf-string quotes are optional here
        }
        [$clean, $errors] = Validator::validate($input);
        if ($errors !== []) {
            return $trace->stop('validate', new Response(422, ['ok' => false, 'error' => 'validation', 'message' => 'Some fields need attention.', 'fields' => $errors]));
        }
        $trace->pass('validate');

        $blocked = (new RateLimiter($this->pdo, $this->clock))->hit([
            ['bucket' => 'ip:' . $this->hash('ip', $ip), 'max' => $this->config->ipLimit, 'window' => $this->config->ipWindow],
            ['bucket' => 'email:' . $this->hash('email', self::emailBucket($clean['email'])), 'max' => $this->config->emailLimit, 'window' => $this->config->emailWindow],
        ]);
        if ($blocked !== null) {
            return $trace->stop('rate_limit', $this->error(429, 'rate_limited', 'Too many messages. Try again later.', [
                'limit' => $blocked['rule'],
                'retry_after' => $blocked['retry_after'],
            ], ['Retry-After' => (string) $blocked['retry_after']]), $blocked['rule']);
        }
        $trace->pass('rate_limit');

        $contentHash = hash('sha256', implode("\0", [mb_strtolower($clean['email']), $clean['name'], $clean['subject'], $clean['message']]));
        $explicitKey = $clean['idempotency_key'] ?? null;
        if ($explicitKey !== null && ($replay = $this->replay($explicitKey, $contentHash)) !== null) {
            return $trace->stop('idempotency', $replay, $replay->status === 422 ? 'idempotency_key_reused' : 'replay');
        }
        $trace->pass('idempotency');

        // Tokens are single-use whatever the verdict: claim before asking Cloudflare, so a
        // replay racing a slow siteverify call cannot slip through.
        if (!$this->claimOnce('token', $clean['token'], $this->config->tokenTtl)) {
            return $trace->stop('token', $this->error(409, 'token_reused', 'This verification token was already used. Complete the check again.'));
        }
        $trace->pass('token');

        $verdict = $this->verifier->verify($clean['token'], $ip !== '' ? $ip : null);
        if (!$verdict->success) {
            $response = match (true) {
                $verdict->isSpentToken() => $this->error(409, 'token_reused', 'This verification token was already used. Complete the check again.'),
                $verdict->isUnavailable() => $this->error(503, 'verification_unavailable', 'Verification is unavailable right now. Try again in a minute.', [], ['Retry-After' => '30']),
                default => $this->error(403, 'verification_failed', 'Verification failed. Complete the check again.'),
            };

            return $trace->stop('siteverify', $response, implode(',', $verdict->errorCodes));
        }
        $trace->pass('siteverify');

        $twin = $this->pdo->prepare('SELECT 1 FROM submissions WHERE content_hash = ? AND created_at > ? LIMIT 1');
        $twin->execute([$contentHash, $now - $this->config->duplicateWindow]);
        if ($twin->fetchColumn() !== false) {
            return $trace->stop('duplicate', $this->error(409, 'content_duplicate', 'This message was already sent.'));
        }
        $trace->pass('duplicate');

        $id = 'sub_' . bin2hex(random_bytes(12));
        $key = $explicitKey ?? 'auto-' . bin2hex(random_bytes(8));
        $response = $this->accepted($id, $key);
        try {
            $this->store($id, $key, $contentHash, $clean, $response, $now);
        } catch (\PDOException $e) {
            // Two requests with the same new key raced past the replay check; the loser replays the winner.
            if ($explicitKey !== null && str_contains($e->getMessage(), 'UNIQUE') && ($replay = $this->replay($explicitKey, $contentHash)) !== null) {
                return $trace->stop('enqueue', $replay, 'replay');
            }
            throw $e;
        }

        return $trace->stop('enqueue', $response, count($this->config->channels) . ' jobs');
    }

    /** Stored response for a known key, 422 when the key belongs to other content, null when new. */
    private function replay(string $key, string $contentHash): ?Response
    {
        $stmt = $this->pdo->prepare('SELECT content_hash, response FROM submissions WHERE idempotency_key = ?');
        $stmt->execute([$key]);
        /** @var array{content_hash:string, response:string}|false $row */
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        if (!hash_equals($row['content_hash'], $contentHash)) {
            return $this->error(422, 'idempotency_key_reused', 'This idempotency key was already used for a different message.');
        }
        $body = json_decode($row['response'], true);
        /** @var array<string,mixed> $body */
        $body = is_array($body) ? $body : [];

        return new Response(202, $body, ['Idempotent-Replayed' => 'true']);
    }

    /** @param array<string,string> $clean */
    private function store(string $id, string $key, string $contentHash, array $clean, Response $response, int $now): void
    {
        unset($clean['token'], $clean['idempotency_key']);
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $this->pdo->prepare('INSERT INTO submissions (id, idempotency_key, content_hash, payload, response, created_at) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$id, $key, $contentHash, json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), json_encode($response->body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $now]);
            $job = $this->pdo->prepare("INSERT INTO jobs (submission_id, channel, status, next_attempt_at, created_at, updated_at) VALUES (?, ?, 'queued', ?, ?, ?)");
            foreach ($this->config->channelNames() as $channel) {
                $job->execute([$id, $channel, $now, $now, $now]);
            }
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    private function accepted(string $id, string $key): Response
    {
        return new Response(202, [
            'ok' => true,
            'status' => 'accepted',
            'submission_id' => $id,
            'idempotency_key' => $key,
            'deliveries' => array_map(static fn (string $c): array => ['channel' => $c, 'status' => 'queued'], $this->config->channelNames()),
            'message' => 'Thanks, your message was received.',
        ]);
    }

    /** Remembers a single-use value (Turnstile token, signed request id) as an HMAC; false if seen before. */
    public function claimOnce(string $purpose, string $value, int $ttl): bool
    {
        $now = $this->clock->now();
        $this->pdo->prepare('DELETE FROM used_tokens WHERE expires_at <= ?')->execute([$now]);
        $insert = $this->pdo->prepare('INSERT OR IGNORE INTO used_tokens (token_hash, expires_at) VALUES (?, ?)');
        $insert->execute([$this->hash($purpose, $value), $now + $ttl]);

        return $insert->rowCount() === 1;
    }

    /** One rate bucket per mailbox: case-insensitive, and "+tag" sub-addresses share it. */
    public static function emailBucket(string $email): string
    {
        $email = mb_strtolower($email);
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }
        $local = substr($email, 0, $at);
        $plus = strpos($local, '+');

        return ($plus === false || $plus === 0 ? $local : substr($local, 0, $plus)) . substr($email, $at);
    }

    private function hash(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $purpose . "\0" . $value, $this->config->hashKey);
    }

    /**
     * @param array<string,mixed> $extra
     * @param array<string,string> $headers
     */
    private function error(int $status, string $code, string $message, array $extra = [], array $headers = []): Response
    {
        return new Response($status, ['ok' => false, 'error' => $code, 'message' => $message] + $extra, $headers);
    }
}
