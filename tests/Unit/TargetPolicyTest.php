<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Security\TargetPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TargetPolicyTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function addresses(): iterable
    {
        yield 'public v4' => ['93.184.215.14', true];
        yield 'public v6' => ['2606:4700:4700::1111', true];
        yield 'loopback' => ['127.0.0.1', false];
        yield 'loopback high' => ['127.255.255.254', false];
        yield 'rfc1918 10/8' => ['10.1.2.3', false];
        yield 'rfc1918 172.16/12' => ['172.31.255.255', false];
        yield 'just outside 172.16/12' => ['172.32.0.1', true];
        yield 'rfc1918 192.168/16' => ['192.168.1.1', false];
        yield 'cloud metadata' => ['169.254.169.254', false];
        yield 'CGNAT 100.64/10' => ['100.100.100.200', false];
        yield 'just outside CGNAT' => ['100.128.0.1', true];
        yield 'this network' => ['0.0.0.0', false];
        yield 'TEST-NET-1' => ['192.0.2.1', false];
        yield 'benchmarking' => ['198.18.0.1', false];
        yield 'multicast' => ['239.1.1.1', false];
        yield 'broadcast' => ['255.255.255.255', false];
        yield 'v6 loopback' => ['::1', false];
        yield 'v6 unspecified' => ['::', false];
        yield 'v4-compatible v6' => ['::127.0.0.1', false];
        yield 'v4-mapped loopback' => ['::ffff:127.0.0.1', false];
        yield 'v4-mapped metadata' => ['::ffff:169.254.169.254', false];
        yield 'v4-mapped public' => ['::ffff:93.184.215.14', true];
        yield 'NAT64 to private' => ['64:ff9b::10.0.0.1', false];
        yield 'NAT64 to public' => ['64:ff9b::93.184.215.14', true];
        yield 'ULA' => ['fd12:3456:789a::1', false];
        yield 'link-local v6' => ['fe80::1', false];
        yield 'documentation v6' => ['2001:db8::1', false];
        yield 'teredo' => ['2001:0:4136:e378::1', false];
        yield '6to4' => ['2002:c0a8:101::1', false];
        yield 'v6 multicast' => ['ff02::1', false];
        yield 'not an ip' => ['localhost', false];
    }

    #[DataProvider('addresses')]
    public function testIsPublic(string $ip, bool $public): void
    {
        self::assertSame($public, TargetPolicy::isPublic($ip));
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function urls(): iterable
    {
        yield 'public https' => ['https://hooks.example.com/in', true, ''];
        yield 'plain http' => ['http://hooks.example.com/in', false, 'scheme must be https'];
        yield 'gopher' => ['gopher://hooks.example.com/', false, 'scheme must be https'];
        yield 'file' => ['file:///etc/passwd', false, 'not an absolute URL'];
        yield 'userinfo' => ['https://user:pw@hooks.example.com/', false, 'credentials in URL'];
        yield 'host resolving to metadata' => ['https://rebind.example.com/', false, 'non-public address 169.254.169.254'];
        yield 'one bad answer among good ones' => ['https://mixed.example.com/', false, 'non-public address 10.0.0.7'];
        yield 'literal private ip' => ['https://10.0.0.1/hook', false, 'non-public'];
        yield 'bracketed v6 loopback' => ['https://[::1]/hook', false, 'non-public'];
        yield 'decimal-encoded loopback' => ['https://2130706433/', false, 'non-public address 127.0.0.1'];
        yield 'unresolvable' => ['https://nxdomain.example.com/', false, 'host does not resolve'];
        yield 'relative' => ['/just/a/path', false, 'not an absolute URL'];
    }

    #[DataProvider('urls')]
    public function testUrlChecks(string $url, bool $ok, string $reason): void
    {
        // Fake DNS, including the decimal form that getaddrinfo() would turn into 127.0.0.1.
        $dns = [
            'hooks.example.com' => ['93.184.215.14'],
            'rebind.example.com' => ['169.254.169.254'],
            'mixed.example.com' => ['93.184.215.14', '10.0.0.7'],
            '2130706433' => ['127.0.0.1'],
        ];
        $verdict = (new TargetPolicy(false, static fn (string $h): array => $dns[$h] ?? []))->check($url);

        self::assertSame($ok, $verdict['ok']);
        if (!$verdict['ok']) {
            self::assertStringContainsString($reason, $verdict['reason']);
        } else {
            self::assertSame(443, $verdict['port']);
            self::assertSame(['93.184.215.14'], $verdict['ips']);
        }
    }

    public function testPrivateTargetsOnlyWhenExplicitlyAllowed(): void
    {
        $verdict = (new TargetPolicy(true, static fn (): array => []))->check('http://127.0.0.1:10911/hook');

        self::assertTrue($verdict['ok']);
        self::assertSame(10911, $verdict['port']);
    }
}
