<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Verification\SiteverifyVerifier;
use PHPUnit\Framework\TestCase;

/** Exercises the real client's request and response handling with a stubbed HTTP call. */
final class SiteverifyVerifierTest extends TestCase
{
    public function testSendsDocumentedFieldsAndAcceptsSuccess(): void
    {
        $seen = [];
        $verifier = new SiteverifyVerifier('test-secret', null, function (string $url, array $fields) use (&$seen) {
            $seen = [$url, $fields];
            return '{"success":true,"error-codes":[],"hostname":"example.com"}';
        });

        $result = $verifier->verify('token-abc', '192.0.2.1');

        self::assertTrue($result->success);
        self::assertSame(SiteverifyVerifier::ENDPOINT, $seen[0]);
        self::assertSame(['secret' => 'test-secret', 'response' => 'token-abc', 'remoteip' => '192.0.2.1'], $seen[1]);
    }

    public function testFailureCodesArePassedThrough(): void
    {
        $verifier = new SiteverifyVerifier('s', null, fn () => '{"success":false,"error-codes":["timeout-or-duplicate"]}');

        $result = $verifier->verify('t');

        self::assertFalse($result->success);
        self::assertTrue($result->isSpentToken());
    }

    public function testUnreachableOrMalformedVerifierFailsClosed(): void
    {
        self::assertFalse((new SiteverifyVerifier('s', null, fn () => null))->verify('t')->success);
        self::assertFalse((new SiteverifyVerifier('s', null, fn () => '<html>'))->verify('t')->success);
    }

    public function testHostnameMismatchFails(): void
    {
        $verifier = new SiteverifyVerifier('s', 'example.com', fn () => '{"success":true,"hostname":"attacker.invalid"}');

        self::assertSame(['hostname-mismatch'], $verifier->verify('t')->errorCodes);
    }
}
