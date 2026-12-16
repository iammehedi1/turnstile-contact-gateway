<?php

declare(strict_types=1);

namespace ContactGateway\Delivery;

/** Simulates a downstream outage: every send fails (retryable). Counts attempts for tests. */
final class FailingTransport implements Transport
{
    public int $attempts = 0;

    public function send(Message $message, int $now): void
    {
        $this->attempts++;
        throw new DeliveryFailed('Simulated downstream failure.');
    }
}
