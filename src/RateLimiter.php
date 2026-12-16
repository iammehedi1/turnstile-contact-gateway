<?php

declare(strict_types=1);

namespace ContactGateway;

use PDO;

/**
 * Sliding-window log limiter. Each accepted hit is a timestamped row; a bucket is over
 * its limit when it already holds `max` hits newer than now - window. Unlike a fixed
 * window there is no boundary burst (2x max across a window edge).
 *
 * Several rules (per IP, per email) are checked and recorded in one transaction:
 * either every bucket records the hit or none does, so a request blocked by the email
 * rule does not also eat IP quota.
 */
final class RateLimiter
{
    public function __construct(private readonly PDO $pdo, private readonly Clock $clock)
    {
    }

    /**
     * @param list<array{bucket:string, max:int, window:int}> $rules
     * @return array{rule:string, retry_after:int}|null null when allowed (and recorded)
     */
    public function hit(array $rules): ?array
    {
        $now = $this->clock->now();
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $blocked = null;
            foreach ($rules as $rule) {
                // Trim this bucket's expired hits on the way past, so the table stays small without cron.
                $this->pdo->prepare('DELETE FROM rate_hits WHERE bucket = ? AND at <= ?')->execute([$rule['bucket'], $now - $rule['window']]);
                $stmt = $this->pdo->prepare('SELECT at FROM rate_hits WHERE bucket = ? AND at > ? ORDER BY at ASC');
                $stmt->execute([$rule['bucket'], $now - $rule['window']]);
                /** @var list<int|string> $hits */
                $hits = $stmt->fetchAll(PDO::FETCH_COLUMN);
                if (count($hits) >= $rule['max']) {
                    // The request is allowed again once enough old hits have slid out of the window.
                    $retry = (int) $hits[count($hits) - $rule['max']] + $rule['window'] - $now;
                    if ($blocked === null || $retry > $blocked['retry_after']) {
                        $prefix = strstr($rule['bucket'], ':', true);
                        $blocked = ['rule' => $prefix === false ? $rule['bucket'] : $prefix, 'retry_after' => max(1, $retry)];
                    }
                }
            }
            if ($blocked === null) {
                $insert = $this->pdo->prepare('INSERT INTO rate_hits (bucket, at) VALUES (?, ?)');
                foreach ($rules as $rule) {
                    $insert->execute([$rule['bucket'], $now]);
                }
            }
            $this->pdo->exec('COMMIT');

            return $blocked;
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Drops every bucket's hits older than the longest window (gc command). */
    public function purge(int $longestWindow): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM rate_hits WHERE at <= ?');
        $stmt->execute([$this->clock->now() - $longestWindow]);

        return $stmt->rowCount();
    }
}
