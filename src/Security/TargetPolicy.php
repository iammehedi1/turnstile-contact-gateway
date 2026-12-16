<?php

declare(strict_types=1);

namespace ContactGateway\Security;

/**
 * SSRF guard for outbound webhooks. A URL is allowed only when:
 *   - the scheme is https (http only with allow_private_targets, for local tests),
 *   - it has no userinfo and a sane port,
 *   - EVERY address the host resolves to is public unicast.
 * The caller then connects to one of the checked addresses (curl CURLOPT_RESOLVE), so a
 * DNS answer that changes between check and connect (rebinding) cannot reach an internal host.
 */
final class TargetPolicy
{
    public const NO_RESOLVE = 'host does not resolve';

    /** @var callable(string): list<string> */
    private $resolver;

    /** @param (callable(string): list<string>)|null $resolver host -> IP list (tests inject one) */
    public function __construct(private readonly bool $allowPrivate = false, ?callable $resolver = null)
    {
        $this->resolver = $resolver ?? self::systemResolve(...);
    }

    /**
     * @return array{ok:true, host:string, port:int, ips:list<string>}|array{ok:false, reason:string}
     */
    public function check(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return ['ok' => false, 'reason' => 'not an absolute URL'];
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && !($scheme === 'http' && $this->allowPrivate)) {
            return ['ok' => false, 'reason' => 'scheme must be https'];
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'reason' => 'credentials in URL are not allowed'];
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port < 1) {
            return ['ok' => false, 'reason' => 'invalid port'];
        }
        $host = strtolower(trim($parts['host'], '[]'));
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver)($host);
        if ($ips === []) {
            return ['ok' => false, 'reason' => self::NO_RESOLVE];
        }
        foreach ($ips as $ip) {
            if (!$this->allowPrivate && !self::isPublic($ip)) {
                return ['ok' => false, 'reason' => "resolves to non-public address $ip"];
            }
        }

        return ['ok' => true, 'host' => $host, 'port' => $port, 'ips' => $ips];
    }

    /** Public unicast only: rejects private, loopback, link-local (cloud metadata), CGNAT, ULA, multicast, reserved and mapped forms. */
    public static function isPublic(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            // IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::/96) carry an IPv4 address: judge that.
            if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff") || str_starts_with($packed, "\x00\x64\xff\x9b" . str_repeat("\0", 8))) {
                return self::isPublic((string) inet_ntop(substr($packed, 12)));
            }

            return !Cidr::any(self::BLOCKED_V6, $ip);
        }

        return !Cidr::any(self::BLOCKED_V4, $ip);
    }

    /** @return list<string> */
    private static function systemResolve(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $records = is_array($records) ? $records : [];
        $ips = [];
        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip)) {
                $ips[] = $ip;
            }
        }

        return $ips;
    }

    /** IANA special-purpose IPv4 registry, plus 0/8 and multicast/broadcast. */
    private const BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    private const BLOCKED_V6 = [
        '::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32',
        '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];
}
