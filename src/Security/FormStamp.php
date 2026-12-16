<?php

declare(strict_types=1);

namespace ContactGateway\Security;

/**
 * Signed "form rendered at" stamp: v1.<issued_at>.<base64url(HMAC-SHA256(key, "v1.<issued_at>"))>.
 *
 * The client cannot forge an older issue time, so "submitted N seconds after the form
 * appeared" is a fact the server can trust. Bots that post immediately fail the minimum;
 * a stamp scraped once and replayed for hours fails the maximum age.
 */
final class FormStamp
{
    public const OK = 'ok';
    public const INVALID = 'form_invalid';
    public const TOO_FAST = 'form_too_fast';
    public const EXPIRED = 'form_expired';
    /** The WordPress plugin mints stamps on another host; tolerate that much clock difference. */
    public const MAX_SKEW = 30;

    public static function issue(string $key, int $now): string
    {
        $payload = 'v1.' . $now;

        return $payload . '.' . self::b64url(hash_hmac('sha256', $payload, $key, true));
    }

    /** @return array{0: string, 1: int} [verdict, seconds until the stamp becomes valid] */
    public static function check(string $stamp, string $key, int $now, int $minSeconds, int $maxAge): array
    {
        if (preg_match('/^v1\.(\d{1,12})\.([A-Za-z0-9_-]{43})$/D', $stamp, $m) !== 1) {
            return [self::INVALID, 0];
        }
        $expected = self::b64url(hash_hmac('sha256', 'v1.' . $m[1], $key, true));
        if (!hash_equals($expected, $m[2])) {
            return [self::INVALID, 0];
        }
        $age = $now - (int) $m[1];
        if ($age < -self::MAX_SKEW) {
            return [self::INVALID, 0]; // issued well in the future: forged, or a badly skewed clock
        }
        if ($age < $minSeconds) {
            return [self::TOO_FAST, $minSeconds - $age];
        }
        if ($age > $maxAge) {
            return [self::EXPIRED, 0];
        }

        return [self::OK, 0];
    }

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
