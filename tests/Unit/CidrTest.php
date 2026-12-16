<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Security\Cidr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CidrTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function cases(): iterable
    {
        yield 'inside /24' => ['203.0.113.0/24', '203.0.113.255', true];
        yield 'outside /24' => ['203.0.113.0/24', '203.0.114.0', false];
        yield 'odd prefix /10 inside' => ['100.64.0.0/10', '100.127.255.255', true];
        yield 'odd prefix /10 outside' => ['100.64.0.0/10', '100.128.0.0', false];
        yield '/0 matches all v4' => ['0.0.0.0/0', '198.51.100.1', true];
        yield 'bare address' => ['192.0.2.1', '192.0.2.1', true];
        yield 'bare address other' => ['192.0.2.1', '192.0.2.2', false];
        yield 'v6 /32' => ['2001:db8::/32', '2001:db8:ffff::1', true];
        yield 'v6 /7 ULA' => ['fc00::/7', 'fdff::1', true];
        yield 'family mismatch' => ['0.0.0.0/0', '::1', false];
        yield 'prefix too long' => ['192.0.2.0/33', '192.0.2.1', false];
        yield 'garbage network' => ['nope/8', '192.0.2.1', false];
        yield 'garbage ip' => ['192.0.2.0/24', 'nope', false];
    }

    #[DataProvider('cases')]
    public function testContains(string $cidr, string $ip, bool $inside): void
    {
        self::assertSame($inside, Cidr::contains($cidr, $ip));
    }
}
