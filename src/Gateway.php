<?php

declare(strict_types=1);

namespace ContactGateway;

use ContactGateway\Delivery\DeliveryFailed;
use ContactGateway\Delivery\Message;
use ContactGateway\Delivery\Transport;
use ContactGateway\Verification\Verifier;
use PDO;

/**
 * Contact submission pipeline. Order of checks:
 *   payload size -> field validation -> IP rate limit -> token reuse -> Turnstile
 *   -> idempotency / duplicate content -> delivery.
 *
 * Retry rule: a failed delivery stays stored as "pending". A later request with the
 * same idempotency key (and the same content) makes exactly one new delivery attempt.
 * A key whose message is already delivered is answered from storage and never sent again.
 */
final class Gateway
{
    public const DEFAULTS = [
        'ip_hash_key' => '',
        'max_body_bytes' => 16384,
        'rate_limit_max' => 5,
        'rate_limit_window' => 600,
        'token_ttl' => 86400,
        'duplicate_window' => 86400,
        'mail_to' => 'inbox@example.com',
        'mail_from' => 'Contact Gateway <gateway@example.com>',
    ];

    /** @var array<string,mixed> */
    private array $config;
    private RateLimiter $limiter;

    /** @param array<string,mixed> $config */
    public function __construct(
        private readonly PDO $pdo,
        private readonly Verifier $verifier,
        private readonly Transport $transport,
        private readonly Clock $clock,
        array $config,
    ) {
        $this->config = $config + self::DEFAULTS;
        if (strlen((string) $this->config['ip_hash_key']) < 16) {
            throw new \InvalidArgumentException('ip_hash_key must be at least 16 characters.');
        }
        $this->limiter = new RateLimiter($pdo, $clock);
    }

    /** @param array<mixed> $input */
    public function submit(array $input, string $ip, int $bodyBytes): Response
    {
        if ($bodyBytes > $this->config['max_body_bytes']) {
            return $this->error(413, 'payload_too_large', 'The request is too large.');
        }

        [$clean, $errors] = Validator::validate($input);
        if ($errors !== []) {
            return new Response(422, ['ok' => false, 'error' => 'validation', 'message' => 'Some fields need attention.', 'fields' => $errors]);
        }

        $ipHash = $this->hash('ip', $ip);
        $retryAfter = $this->limiter->hit('ip:' . $ipHash, (int) $this->config['rate_limit_max'], (int) $this->config['rate_limit_window']);
        if ($retryAfter !== null) {
            return new Response(429, [
                'ok' => false,
                'error' => 'rate_limited',
                'message' => 'Too many messages from this connection. Try again later.',
                'retry_after' => $retryAfter,
            ], ['Retry-After' => (string) $retryAfter]);
        }

        // Tokens are single-use: remember every token we have seen, whatever the verdict.
        if (!$this->claimToken($clean['token'])) {
            return $this->error(409, 'duplicate', 'This verification token was already used. Complete the check again.', ['reason' => 'token_reused']);
        }

        $verdict = $this->verifier->verify($clean['token'], $ip);
        if ($verdict->isSpentToken()) {
            return $this->error(409, 'duplicate', 'This verification token was already used. Complete the check again.', ['reason' => 'token_reused']);
        }
        if (!$verdict->success) {
            return $this->error(403, 'verification_failed', 'Verification failed. Complete the check again.');
        }

        $contentHash = hash('sha256', implode("\n", [
            mb_strtolower($clean['email']), $clean['name'], $clean['subject'], $clean['message'],
        ]));
        $explicitKey = isset($clean['idempotency_key']);
        $key = $clean['idempotency_key'] ?? 'c-' . substr($contentHash, 0, 40);

        $existing = $this->find('SELECT * FROM submissions WHERE idempotency_key = ?', [$key]);
        if ($existing !== null) {
            if (!hash_equals($existing['content_hash'], $contentHash)) {
                return $this->error(409, 'idempotency_conflict', 'This idempotency key belongs to a different message.');
            }
            if ($existing['status'] === 'delivered') {
                return $explicitKey
                    ? new Response(200, ['ok' => true, 'status' => 'already_delivered', 'idempotency_key' => $key, 'message' => 'This message was already delivered. Nothing was sent again.'])
                    : $this->error(409, 'duplicate', 'This message was already sent.', ['reason' => 'content_duplicate']);
            }
            if ($existing['status'] === 'sending') {
                return $this->error(409, 'in_progress', 'This message is being delivered right now.');
            }

            return $this->deliver($key, $clean);
        }

        $twin = $this->find(
            'SELECT idempotency_key FROM submissions WHERE content_hash = ? AND created_at > ? LIMIT 1',
            [$contentHash, $this->clock->now() - (int) $this->config['duplicate_window']],
        );
        if ($twin !== null) {
            return $this->error(409, 'duplicate', 'This message was already sent.', ['reason' => 'content_duplicate']);
        }

        $now = $this->clock->now();
        $this->pdo->prepare(
            'INSERT INTO submissions (idempotency_key, content_hash, status, payload, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
        )->execute([$key, $contentHash, 'pending', json_encode($clean, JSON_UNESCAPED_UNICODE), $now, $now]);

        return $this->deliver($key, $clean);
    }

    /** One delivery attempt. The pending -> sending claim stops two requests sending the same message. */
    private function deliver(string $key, array $clean): Response
    {
        $claim = $this->pdo->prepare("UPDATE submissions SET status = 'sending', attempts = attempts + 1, updated_at = ? WHERE idempotency_key = ? AND status = 'pending'");
        $claim->execute([$this->clock->now(), $key]);
        if ($claim->rowCount() !== 1) {
            return $this->error(409, 'in_progress', 'This message is being delivered right now.');
        }

        $id = 'msg-' . substr(hash('sha256', $key), 0, 24);
        $subject = $clean['subject'] !== '' ? $clean['subject'] : 'New contact form message';
        $message = new Message(
            $id,
            (string) $this->config['mail_to'],
            (string) $this->config['mail_from'],
            $clean['email'],
            '[Contact] ' . $subject,
            "From: {$clean['name']} <{$clean['email']}>\n\n{$clean['message']}\n",
        );

        try {
            $this->transport->send($message);
        } catch (DeliveryFailed) {
            $this->pdo->prepare("UPDATE submissions SET status = 'pending', updated_at = ? WHERE idempotency_key = ?")
                ->execute([$this->clock->now(), $key]);

            return $this->error(502, 'delivery_failed', 'Your message is saved but could not be delivered. Retry to send it once.', [
                'status' => 'pending',
                'idempotency_key' => $key,
                'retryable' => true,
            ]);
        }

        $this->pdo->prepare("UPDATE submissions SET status = 'delivered', delivered_at = ?, updated_at = ? WHERE idempotency_key = ?")
            ->execute([$this->clock->now(), $this->clock->now(), $key]);

        return new Response(200, ['ok' => true, 'status' => 'delivered', 'id' => $id, 'idempotency_key' => $key, 'message' => 'Message sent.']);
    }

    private function claimToken(string $token): bool
    {
        $now = $this->clock->now();
        $this->pdo->prepare('DELETE FROM used_tokens WHERE expires_at <= ?')->execute([$now]);
        $insert = $this->pdo->prepare('INSERT OR IGNORE INTO used_tokens (token_hash, expires_at) VALUES (?, ?)');
        $insert->execute([$this->hash('token', $token), $now + (int) $this->config['token_ttl']]);

        return $insert->rowCount() === 1;
    }

    private function hash(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $purpose . "\0" . $value, (string) $this->config['ip_hash_key']);
    }

    /** @return array<string,mixed>|null */
    private function find(string $sql, array $params): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    private function error(int $status, string $code, string $message, array $extra = []): Response
    {
        return new Response($status, ['ok' => false, 'error' => $code, 'message' => $message] + $extra);
    }
}
