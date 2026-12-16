<?php

declare(strict_types=1);

namespace ContactGateway\Queue;

/**
 * Exponential backoff with deterministic "equal jitter":
 *   ceiling = min(cap, base * 2^(attempt-1))
 *   delay   = ceiling/2 + jitter, jitter in [0, ceiling/2] from FNV-1a(job id, attempt)
 *
 * Half the delay is guaranteed (no instant retry storms against a sick receiver); the other
 * half spreads jobs that failed together. Jitter is a hash, not random, so the schedule is
 * reproducible in tests, in the operator CLI, and in the browser simulation.
 */
final class Backoff
{
    public function __construct(private readonly int $base = 30, private readonly int $cap = 21600)
    {
    }

    public function delay(int $jobId, int $attempt): int
    {
        $ceiling = $this->ceiling($attempt);
        $half = intdiv($ceiling, 2);
        $hash = (int) hexdec(hash('fnv1a32', $jobId . ':' . $attempt));

        return $ceiling - $half + ($hash % ($half + 1));
    }

    public function cap(): int
    {
        return $this->cap;
    }

    public function ceiling(int $attempt): int
    {
        $exp = min(max($attempt - 1, 0), 30); // 2^30 already exceeds any sane cap

        return min($this->cap, $this->base * (2 ** $exp));
    }
}
