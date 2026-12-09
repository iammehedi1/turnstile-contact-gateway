<?php

declare(strict_types=1);

namespace ContactGateway\Delivery;

/** Hands a finished message to the downstream mail system. Throws DeliveryFailed on failure. */
interface Transport
{
    public function send(Message $message): void;
}
