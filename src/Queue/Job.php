<?php

declare(strict_types=1);

namespace ContactGateway\Queue;

final class Job
{
    public function __construct(
        public readonly int $id,
        public readonly string $submissionId,
        public readonly string $channel,
        public readonly int $attempts,
    ) {
    }

    /** Stable across retries: the receiver's dedupe key and the .eml file name. */
    public function deliveryId(): string
    {
        return 'msg_' . substr(hash('sha256', $this->submissionId . '/' . $this->channel), 0, 24);
    }
}
