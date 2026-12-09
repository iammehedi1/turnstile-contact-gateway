<?php

declare(strict_types=1);

namespace ContactGateway\Verification;

/** Server-side Turnstile token check. */
interface Verifier
{
    public function verify(string $token, ?string $remoteIp = null, ?string $idempotencyKey = null): VerificationResult;
}
