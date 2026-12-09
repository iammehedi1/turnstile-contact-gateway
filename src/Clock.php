<?php

declare(strict_types=1);

namespace ContactGateway;

/** Unix-seconds clock, injectable so tests can move time forward. */
interface Clock
{
    public function now(): int;
}
