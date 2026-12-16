<?php

declare(strict_types=1);

namespace ContactGateway\Delivery;

interface Channel
{
    /**
     * One delivery attempt. Returns the HTTP status for the attempt log (null when not HTTP).
     * $deliveryId is stable across retries of this job so the receiver can deduplicate.
     *
     * @throws DeliveryFailed
     */
    public function deliver(Submission $submission, string $deliveryId, int $now): ?int;
}
