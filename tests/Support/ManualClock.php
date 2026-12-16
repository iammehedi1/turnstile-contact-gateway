<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Support;

use ContactGateway\Clock;

final class ManualClock implements Clock
{
    public function __construct(private int $now = 1_800_000_000)
    {
    }

    public function now(): int
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }
}
