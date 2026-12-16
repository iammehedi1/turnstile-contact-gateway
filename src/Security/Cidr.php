<?php

declare(strict_types=1);

namespace ContactGateway\Security;

/** Binary-safe CIDR matching for IPv4 and IPv6 (no string or float tricks). */
final class Cidr
{
    /** True when $ip is inside $cidr ("203.0.113.0/24", "2001:db8::/32", or a bare address). */
    public static function contains(string $cidr, string $ip): bool
    {
        $parts = explode('/', $cidr, 2);
        $net = @inet_pton($parts[0]);
        $bits = $parts[1] ?? null;
        $addr = @inet_pton($ip);
        if ($net === false || $addr === false || strlen($net) !== strlen($addr)) {
            return false;
        }
        if ($bits !== null && !ctype_digit($bits)) {
            return false;
        }
        $bits = $bits === null ? strlen($net) * 8 : (int) $bits;
        if ($bits < 0 || $bits > strlen($net) * 8) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (strncmp($addr, $net, $bytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($addr[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }

    /** @param list<string> $cidrs */
    public static function any(array $cidrs, string $ip): bool
    {
        foreach ($cidrs as $cidr) {
            if (self::contains($cidr, $ip)) {
                return true;
            }
        }

        return false;
    }
}
