<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Queue\Backoff;
use PHPUnit\Framework\TestCase;

final class BackoffTest extends TestCase
{
    public function testCeilingDoublesUntilTheCap(): void
    {
        $b = new Backoff(30, 3600);

        self::assertSame([30, 60, 120, 240, 480, 960, 1920, 3600, 3600], array_map($b->ceiling(...), range(1, 9)));
        self::assertSame(3600, $b->ceiling(PHP_INT_MAX), 'no overflow on absurd attempt numbers');
        self::assertSame(30, $b->ceiling(0));
    }

    /** Property check over 20 000 (job, attempt) pairs: always in [ceiling/2, ceiling]. */
    public function testDelayStaysInsideTheEqualJitterBand(): void
    {
        $b = new Backoff(30, 21600);
        $seen = [];
        for ($job = 1; $job <= 1000; $job++) {
            for ($attempt = 1; $attempt <= 20; $attempt++) {
                $ceiling = $b->ceiling($attempt);
                $delay = $b->delay($job, $attempt);
                self::assertGreaterThanOrEqual($ceiling - intdiv($ceiling, 2), $delay);
                self::assertLessThanOrEqual($ceiling, $delay);
                $seen[$attempt][$delay] = true;
            }
        }
        // Jitter actually spreads jobs that failed at the same moment.
        self::assertGreaterThan(14, count($seen[1]));
        self::assertGreaterThan(900, count($seen[12]));
    }

    public function testDelayIsDeterministic(): void
    {
        self::assertSame((new Backoff())->delay(42, 3), (new Backoff())->delay(42, 3));
    }
}
