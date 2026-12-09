<?php

declare(strict_types=1);

namespace ContactGateway;

use PDO;

/** Fixed-size window per bucket; each hit carries its own expiry in SQLite. */
final class RateLimiter
{
    public function __construct(private readonly PDO $pdo, private readonly Clock $clock)
    {
    }

    /** Records a hit. Returns null when allowed, or seconds until the oldest hit expires. */
    public function hit(string $bucket, int $max, int $windowSeconds): ?int
    {
        $now = $this->clock->now();
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $this->pdo->prepare('DELETE FROM rate_hits WHERE expires_at <= ?')->execute([$now]);
            $stmt = $this->pdo->prepare('SELECT COUNT(*) AS n, MIN(expires_at) AS first FROM rate_hits WHERE bucket = ?');
            $stmt->execute([$bucket]);
            $row = $stmt->fetch();
            if ((int) $row['n'] >= $max) {
                $this->pdo->exec('COMMIT');

                return max(1, (int) $row['first'] - $now);
            }
            $this->pdo->prepare('INSERT INTO rate_hits (bucket, expires_at) VALUES (?, ?)')->execute([$bucket, $now + $windowSeconds]);
            $this->pdo->exec('COMMIT');

            return null;
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }
}
