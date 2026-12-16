<?php

declare(strict_types=1);

namespace ContactGateway\Delivery;

/** A failed attempt. Permanent failures go straight to the dead-letter queue; others are retried. */
final class DeliveryFailed extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $permanent = false,
        public readonly ?int $retryAfter = null,
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct($message);
    }
}
