<?php

declare(strict_types=1);

namespace ContactGateway\Queue;

use PDO;

/**
 * SQLite-backed delivery queue. One job per (submission, channel).
 *
 * States: queued -> delivering -> delivered
 *                        |-> queued (retry, next_attempt_at in the future)
 *                        |-> dead   (permanent failure or attempts exhausted)
 * A claim sets locked_until; a worker that dies mid-send loses its lease and the job is
 * claimed again after it expires. Delivery is therefore at-least-once, and every channel
 * carries a stable delivery id so receivers can drop the rare duplicate.
 */
final class Queue
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Claims up to $limit due jobs for this worker in one write transaction.
     *
     * @return list<Job>
     */
    public function claim(int $now, int $limit, int $leaseSeconds, int $maxAttempts, ?string $submissionId = null): array
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $sql = "SELECT id, submission_id, channel, attempts, status FROM jobs
                    WHERE ((status = 'queued' AND next_attempt_at <= :now) OR (status = 'delivering' AND locked_until < :now))"
                . ($submissionId !== null ? ' AND submission_id = :sid' : '')
                . ' ORDER BY next_attempt_at, id LIMIT :limit';
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':now', $now, PDO::PARAM_INT);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            if ($submissionId !== null) {
                $stmt->bindValue(':sid', $submissionId);
            }
            $stmt->execute();
            $jobs = [];
            $lease = $this->pdo->prepare("UPDATE jobs SET status = 'delivering', attempts = attempts + 1, locked_until = ?, updated_at = ? WHERE id = ?");
            /** @var array{id:int|string, submission_id:string, channel:string, attempts:int|string, status:string} $row */
            foreach ($stmt->fetchAll() as $row) {
                if ($row['status'] === 'delivering' && (int) $row['attempts'] >= $maxAttempts) {
                    // The lease ran out on the final attempt (worker killed, fatal error): stop the loop here.
                    $this->pdo->prepare("UPDATE jobs SET status = 'dead', locked_until = NULL, last_error = ?, updated_at = ? WHERE id = ?")
                        ->execute(['worker lost the lease on the final attempt', $now, $row['id']]);
                    continue;
                }
                $lease->execute([$now + $leaseSeconds, $now, $row['id']]);
                $jobs[] = new Job((int) $row['id'], $row['submission_id'], $row['channel'], (int) $row['attempts'] + 1);
            }
            $this->pdo->exec('COMMIT');

            return $jobs;
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    public function delivered(Job $job, int $now): void
    {
        $this->pdo->prepare("UPDATE jobs SET status = 'delivered', locked_until = NULL, last_error = NULL, delivered_at = ?, updated_at = ? WHERE id = ? AND status = 'delivering' AND attempts = ?")
            ->execute([$now, $now, $job->id, $job->attempts]);
    }

    public function retry(Job $job, int $now, int $nextAttemptAt, string $error): void
    {
        $this->pdo->prepare("UPDATE jobs SET status = 'queued', locked_until = NULL, next_attempt_at = ?, last_error = ?, updated_at = ? WHERE id = ? AND status = 'delivering' AND attempts = ?")
            ->execute([$nextAttemptAt, $error, $now, $job->id, $job->attempts]);
    }

    public function dead(Job $job, int $now, string $error): void
    {
        $this->pdo->prepare("UPDATE jobs SET status = 'dead', locked_until = NULL, last_error = ?, updated_at = ? WHERE id = ? AND status = 'delivering' AND attempts = ?")
            ->execute([$error, $now, $job->id, $job->attempts]);
    }

    public function logAttempt(Job $job, int $startedAt, int $durationMs, string $outcome, ?int $httpStatus, ?string $error): void
    {
        $this->pdo->prepare('INSERT OR REPLACE INTO attempts (job_id, attempt, started_at, duration_ms, outcome, http_status, error) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$job->id, $job->attempts, $startedAt, $durationMs, $outcome, $httpStatus, $error]);
    }

    /** Puts dead jobs back in the queue with a fresh attempt budget. @return int jobs requeued */
    public function replay(?int $jobId, int $now): int
    {
        $stmt = $jobId === null
            ? $this->pdo->prepare("UPDATE jobs SET status = 'queued', attempts = 0, next_attempt_at = ?, updated_at = ? WHERE status = 'dead'")
            : $this->pdo->prepare("UPDATE jobs SET status = 'queued', attempts = 0, next_attempt_at = ?, updated_at = ? WHERE status = 'dead' AND id = ?");
        $stmt->execute($jobId === null ? [$now, $now] : [$now, $now, $jobId]);

        return $stmt->rowCount();
    }

    /** @return array{queued:int, retrying:int, delivering:int, delivered:int, dead:int, oldest_due_age:int} */
    public function stats(int $now): array
    {
        $counts = ['queued' => 0, 'retrying' => 0, 'delivering' => 0, 'delivered' => 0, 'dead' => 0];
        $rows = $this->pdo->query("SELECT CASE WHEN status = 'queued' AND attempts > 0 THEN 'retrying' ELSE status END AS s, COUNT(*) AS n FROM jobs GROUP BY s");
        /** @var array{s:string, n:int|string} $row */
        foreach ($rows === false ? [] : $rows as $row) {
            if (isset($counts[$row['s']])) {
                $counts[$row['s']] = (int) $row['n'];
            }
        }
        $stmt = $this->pdo->prepare("SELECT MIN(next_attempt_at) FROM jobs WHERE status = 'queued' AND next_attempt_at <= ?");
        $stmt->execute([$now]);
        $oldest = $stmt->fetchColumn();

        return [
            'queued' => $counts['queued'],
            'retrying' => $counts['retrying'],
            'delivering' => $counts['delivering'],
            'delivered' => $counts['delivered'],
            'dead' => $counts['dead'],
            'oldest_due_age' => is_numeric($oldest) ? $now - (int) $oldest : 0,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function list(string $status, int $limit = 50): array
    {
        $stmt = $this->pdo->prepare('SELECT id, submission_id, channel, status, attempts, next_attempt_at, last_error, updated_at FROM jobs WHERE status = ? ORDER BY updated_at DESC LIMIT ?');
        $stmt->bindValue(1, $status);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string,mixed>> */
        return $stmt->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function attempts(int $jobId): array
    {
        $stmt = $this->pdo->prepare('SELECT attempt, started_at, duration_ms, outcome, http_status, error FROM attempts WHERE job_id = ? ORDER BY attempt');
        $stmt->execute([$jobId]);

        /** @var list<array<string,mixed>> */
        return $stmt->fetchAll();
    }
}
