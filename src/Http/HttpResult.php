<?php

declare(strict_types=1);

namespace ContactGateway\Http;

final class HttpResult
{
    /** @param int $status 0 when no HTTP response arrived (DNS, connect, TLS, timeout, policy) */
    public function __construct(
        public readonly int $status,
        public readonly ?string $error = null,
        public readonly ?int $retryAfter = null,
        public readonly bool $policyBlocked = false,
    ) {
    }

    /** Retry-After as seconds; HTTP-dates are converted, anything unparsable is ignored. */
    public static function parseRetryAfter(?string $value, int $now): ?int
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^\d{1,9}$/D', $value) === 1) {
            return (int) $value;
        }
        // Only the IMF-fixdate form; strtotime() would also accept "-5" or "tomorrow".
        $at = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));
        if ($at === false) {
            return null;
        }
        // createFromFormat() normalises out-of-range dates and mismatched weekdays; reject instead of guessing.
        if ($at->format('D, d M Y H:i:s \G\M\T') !== $value) {
            return null;
        }

        return max(0, $at->getTimestamp() - $now);
    }
}
