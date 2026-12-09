<?php

declare(strict_types=1);

namespace ContactGateway\Verification;

/**
 * Offline stand-in that mirrors Cloudflare's documented Turnstile test secret keys.
 *
 * The outcome depends on the secret, exactly like the real test keys:
 *   1x0000000000000000000000000000000AA  always passes
 *   2x0000000000000000000000000000000AA  always fails
 *   3x0000000000000000000000000000000AA  yields "token already spent"
 * Test sitekeys issue the dummy token XXXX.DUMMY.TOKEN.XXXX; any non-empty token is accepted here.
 */
final class FixtureVerifier implements Verifier
{
    public const PASS_SECRET = '1x0000000000000000000000000000000AA';
    public const FAIL_SECRET = '2x0000000000000000000000000000000AA';
    public const SPENT_SECRET = '3x0000000000000000000000000000000AA';
    public const DUMMY_TOKEN = 'XXXX.DUMMY.TOKEN.XXXX';

    /** @var list<array{token:string, remoteip:?string}> */
    public array $calls = [];

    public function __construct(private readonly string $secret = self::PASS_SECRET)
    {
    }

    public function verify(string $token, ?string $remoteIp = null, ?string $idempotencyKey = null): VerificationResult
    {
        $this->calls[] = ['token' => $token, 'remoteip' => $remoteIp];
        if ($token === '') {
            return new VerificationResult(false, ['missing-input-response']);
        }

        return match ($this->secret) {
            self::PASS_SECRET => new VerificationResult(true, [], 'example.com'),
            self::FAIL_SECRET => new VerificationResult(false, ['invalid-input-response']),
            self::SPENT_SECRET => new VerificationResult(false, ['timeout-or-duplicate']),
            default => new VerificationResult(false, ['invalid-input-secret']),
        };
    }
}
