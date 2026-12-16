<?php

declare(strict_types=1);

namespace ContactGateway\Security;

/**
 * Standard Webhooks signing (https://www.standardwebhooks.com/):
 *   webhook-id:        stable per message, so receivers can deduplicate retries
 *   webhook-timestamp: unix seconds, checked against a tolerance to stop replays
 *   webhook-signature: "v1,<base64(HMAC-SHA256(secret, id.timestamp.body))>", space-separated list
 * Secrets in the "whsec_<base64>" form are base64-decoded first, as the spec says.
 *
 * Used both ways: the gateway signs outbound webhooks, and verifies inbound requests
 * from the WordPress plugin with the same code.
 */
final class Signature
{
    public static function sign(string $secret, string $id, int $timestamp, string $body): string
    {
        return 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, self::key($secret), true));
    }

    /** @return array{webhook-id:string, webhook-timestamp:string, webhook-signature:string} */
    public static function headers(string $secret, string $id, int $timestamp, string $body): array
    {
        return [
            'webhook-id' => $id,
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => self::sign($secret, $id, $timestamp, $body),
        ];
    }

    /**
     * Checks the header values in constant time. Any one matching v1 signature passes,
     * which allows secret rotation (the sender signs with old and new key during the switch).
     */
    public static function verify(string $secret, string $id, string $timestamp, string $signatures, string $body, int $now, int $tolerance): bool
    {
        if ($id === '' || strlen($id) > 256 || preg_match('/^\d{1,12}$/D', $timestamp) !== 1) {
            return false;
        }
        if (abs($now - (int) $timestamp) > $tolerance) {
            return false;
        }
        $expected = self::sign($secret, $id, (int) $timestamp, $body);
        $ok = false;
        foreach (explode(' ', $signatures) as $candidate) {
            // No early exit: every candidate is compared, so timing does not reveal which one matched.
            $ok = hash_equals($expected, $candidate) || $ok;
        }

        return $ok;
    }

    private static function key(string $secret): string
    {
        if (str_starts_with($secret, 'whsec_')) {
            $decoded = base64_decode(substr($secret, 6), true);
            if ($decoded === false || $decoded === '') {
                throw new \InvalidArgumentException('whsec_ secret is not valid base64.');
            }

            return $decoded;
        }

        return $secret;
    }
}
