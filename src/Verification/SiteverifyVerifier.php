<?php

declare(strict_types=1);

namespace ContactGateway\Verification;

/**
 * Real Cloudflare Turnstile siteverify client.
 *
 * The HTTP call is a replaceable callable so tests can check the request and
 * response handling without touching the network.
 */
final class SiteverifyVerifier implements Verifier
{
    public const ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** @var callable(string, array<string,string>): ?string */
    private $post;

    public function __construct(
        private readonly string $secret,
        private readonly ?string $expectedHostname = null,
        ?callable $post = null,
        private readonly int $timeoutSeconds = 5,
    ) {
        $this->post = $post ?? $this->streamPost(...);
    }

    public function verify(string $token, ?string $remoteIp = null, ?string $idempotencyKey = null): VerificationResult
    {
        $fields = ['secret' => $this->secret, 'response' => $token];
        if ($remoteIp !== null && $remoteIp !== '') {
            $fields['remoteip'] = $remoteIp;
        }
        if ($idempotencyKey !== null) {
            $fields['idempotency_key'] = $idempotencyKey;
        }

        $raw = ($this->post)(self::ENDPOINT, $fields);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !array_key_exists('success', $data)) {
            // Fail closed: an unreachable or malformed verifier never lets a message through.
            return new VerificationResult(false, ['verifier-unavailable']);
        }

        $codes = array_values(array_filter((array) ($data['error-codes'] ?? []), 'is_string'));
        $hostname = isset($data['hostname']) && is_string($data['hostname']) ? $data['hostname'] : null;
        if ($data['success'] === true && $this->expectedHostname !== null && $hostname !== $this->expectedHostname) {
            return new VerificationResult(false, ['hostname-mismatch'], $hostname);
        }

        return new VerificationResult($data['success'] === true, $codes, $hostname);
    }

    /** @param array<string,string> $fields */
    private function streamPost(string $url, array $fields): ?string
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($fields),
            'timeout' => $this->timeoutSeconds,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $context);

        return $body === false ? null : $body;
    }
}
