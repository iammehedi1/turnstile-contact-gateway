<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Security\Signature;
use PHPUnit\Framework\TestCase;

final class SignatureTest extends TestCase
{
    // Published Standard Webhooks reference vector (standard-webhooks/standard-webhooks spec repo).
    private const SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
    private const ID = 'msg_p5jXN8AQM9LWM0D4loKWxJek';
    private const TS = 1614265330;
    private const BODY = '{"test": 2432232314}';
    private const SIG = 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=';

    public function testMatchesTheSpecReferenceVector(): void
    {
        self::assertSame(self::SIG, Signature::sign(self::SECRET, self::ID, self::TS, self::BODY));
        self::assertTrue(Signature::verify(self::SECRET, self::ID, (string) self::TS, self::SIG, self::BODY, self::TS, 300));
    }

    public function testAnyOfSeveralSignaturesPassesForKeyRotation(): void
    {
        $sigs = 'v1,AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= ' . self::SIG . ' v2,unknown';

        self::assertTrue(Signature::verify(self::SECRET, self::ID, (string) self::TS, $sigs, self::BODY, self::TS, 300));
    }

    public function testRejections(): void
    {
        $v = static fn (string $sig = self::SIG, string $body = self::BODY, int $now = self::TS, string $id = self::ID, string $ts = '1614265330'): bool
            => Signature::verify(self::SECRET, $id, $ts, $sig, $body, $now, 300);

        self::assertFalse($v(body: '{"test": 2432232315}'), 'tampered body');
        self::assertFalse($v(id: 'msg_other'), 'other id');
        self::assertFalse($v(now: self::TS + 301), 'too old');
        self::assertFalse($v(now: self::TS - 301), 'too far in the future');
        self::assertTrue($v(now: self::TS + 300), 'edge of tolerance');
        self::assertFalse($v(ts: '1614265330.0'), 'non-integer timestamp');
        self::assertFalse($v(ts: "1614265330\n"), 'trailing newline in timestamp');
        self::assertFalse($v(id: ''), 'empty id');
        self::assertFalse($v(id: str_repeat('x', 257)), 'oversized id');
        self::assertFalse($v(sig: ''), 'no signature');
        self::assertFalse($v(sig: strtolower(self::SIG)), 'case matters');
    }

    public function testPlainSecretsAreUsedAsIs(): void
    {
        $sig = Signature::sign('plain-shared-secret-0123456789', 'id', 1, 'body');

        self::assertSame('v1,' . base64_encode(hash_hmac('sha256', 'id.1.body', 'plain-shared-secret-0123456789', true)), $sig);
    }

    public function testBrokenWhsecSecretIsAnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Signature::sign('whsec_!!!not-base64!!!', 'id', 1, 'body');
    }
}
