<?php

declare(strict_types=1);

namespace ContactGateway\Queue;

use ContactGateway\Clock;
use ContactGateway\Delivery\Channel;
use ContactGateway\Delivery\DeliveryFailed;
use ContactGateway\Delivery\Submission;
use PDO;

/** Claims due jobs, makes one attempt each, and records the outcome. */
final class Worker
{
    /** @param array<string,Channel> $channels by configured name */
    public function __construct(
        private readonly PDO $pdo,
        private readonly Queue $queue,
        private readonly array $channels,
        private readonly Clock $clock,
        private readonly Backoff $backoff,
        private readonly int $maxAttempts = 8,
        private readonly int $leaseSeconds = 120,
    ) {
    }

    /** @return array{delivered:int, retry:int, dead:int} */
    public function runOnce(int $limit = 20, ?string $submissionId = null): array
    {
        $tally = ['delivered' => 0, 'retry' => 0, 'dead' => 0];
        foreach ($this->queue->claim($this->clock->now(), $limit, $this->leaseSeconds, $this->maxAttempts, $submissionId) as $job) {
            $tally[$this->attempt($job)]++;
        }

        return $tally;
    }

    /** @return 'delivered'|'retry'|'dead' */
    private function attempt(Job $job): string
    {
        $started = $this->clock->now();
        $t0 = hrtime(true);
        $httpStatus = null;
        try {
            $channel = $this->channels[$job->channel] ?? throw new DeliveryFailed("channel '{$job->channel}' is no longer configured", permanent: true);
            $httpStatus = $channel->deliver($this->submission($job->submissionId), $job->deliveryId(), $started);
            $this->queue->delivered($job, $this->clock->now());
            $this->queue->logAttempt($job, $started, self::ms($t0), 'delivered', $httpStatus, null);

            return 'delivered';
        } catch (DeliveryFailed $e) {
            $error = substr($e->getMessage(), 0, 500);
            if ($e->permanent || $job->attempts >= $this->maxAttempts) {
                $reason = $e->permanent ? $error : "$error (gave up after {$job->attempts} attempts)";
                $this->queue->dead($job, $this->clock->now(), $reason);
                $this->queue->logAttempt($job, $started, self::ms($t0), 'dead', $e->httpStatus, $error);

                return 'dead';
            }
            $delay = $this->backoff->delay($job->id, $job->attempts);
            if ($e->retryAfter !== null) {
                // Honour the receiver's Retry-After, but never beyond our own cap.
                $delay = max($delay, min($e->retryAfter, $this->backoff->cap()));
            }
            $this->queue->retry($job, $this->clock->now(), $this->clock->now() + $delay, $error);
            $this->queue->logAttempt($job, $started, self::ms($t0), 'retry', $e->httpStatus, $error);

            return 'retry';
        }
    }

    private function submission(string $id): Submission
    {
        $stmt = $this->pdo->prepare('SELECT payload, created_at FROM submissions WHERE id = ?');
        $stmt->execute([$id]);
        /** @var array{payload:string, created_at:int|string}|false $row */
        $row = $stmt->fetch();
        if ($row === false) {
            throw new DeliveryFailed("submission $id no longer exists", permanent: true);
        }
        $fields = json_decode($row['payload'], true);
        /** @var array<string,mixed> $fields */
        $fields = is_array($fields) ? $fields : [];

        return Submission::fromStored($id, (int) $row['created_at'], $fields);
    }

    private static function ms(int|float $t0): int
    {
        return (int) round((hrtime(true) - $t0) / 1e6);
    }
}
