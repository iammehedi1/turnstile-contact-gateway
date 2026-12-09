<?php

declare(strict_types=1);

namespace ContactGateway\Verification;

final class VerificationResult
{
    /** @param list<string> $errorCodes */
    public function __construct(
        public readonly bool $success,
        public readonly array $errorCodes = [],
        public readonly ?string $hostname = null,
    ) {
    }

    /** Cloudflare reports a reused or expired token as "timeout-or-duplicate". */
    public function isSpentToken(): bool
    {
        return in_array('timeout-or-duplicate', $this->errorCodes, true);
    }
}
