<?php

declare(strict_types=1);

namespace ContactGateway;

use PDO;

/**
 * SQLite connection plus forward-only schema migrations tracked in PRAGMA user_version.
 * WAL mode lets the web workers and the queue worker read while one of them writes.
 */
final class Database
{
    public const SCHEMA_VERSION = 2;

    public static function connect(string $path): PDO
    {
        if ($path !== ':memory:' && !is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        self::migrate($pdo);

        return $pdo;
    }

    public static function version(PDO $pdo): int
    {
        $stmt = $pdo->query('PRAGMA user_version');

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $version = self::version($pdo);
            if ($version > self::SCHEMA_VERSION) {
                throw new \RuntimeException("Database schema version $version is newer than this code supports (" . self::SCHEMA_VERSION . ').');
            }
            if ($version < 1) {
                self::v1($pdo);
            }
            if ($version < 2) {
                self::v2($pdo);
            }
            if ($version < self::SCHEMA_VERSION) {
                $pdo->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** v0.1.0 schema, kept so an old database upgrades through the same path as a new one. */
    private static function v1(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS rate_hits (bucket TEXT NOT NULL, expires_at INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS used_tokens (token_hash TEXT PRIMARY KEY, expires_at INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS submissions (
                idempotency_key TEXT PRIMARY KEY,
                content_hash TEXT NOT NULL,
                status TEXT NOT NULL CHECK (status IN ('pending', 'sending', 'delivered')),
                attempts INTEGER NOT NULL DEFAULT 0,
                payload TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL,
                delivered_at INTEGER
            );
            SQL);
    }

    /**
     * v0.2.0: sliding-window rate log, submissions separated from per-channel delivery jobs,
     * and an attempt log. v0.1 rows carry over: delivered stays delivered, pending/sending
     * become a queued mail job so the new worker sends them.
     */
    private static function v2(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            DROP TABLE rate_hits;
            CREATE TABLE rate_hits (bucket TEXT NOT NULL, at INTEGER NOT NULL);
            CREATE INDEX rate_hits_bucket_at ON rate_hits (bucket, at);

            ALTER TABLE submissions RENAME TO submissions_v1;
            CREATE TABLE submissions (
                id TEXT PRIMARY KEY,
                idempotency_key TEXT NOT NULL UNIQUE,
                content_hash TEXT NOT NULL,
                payload TEXT NOT NULL,
                response TEXT NOT NULL,
                created_at INTEGER NOT NULL
            );
            CREATE INDEX submissions_content ON submissions (content_hash, created_at);

            CREATE TABLE jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                submission_id TEXT NOT NULL REFERENCES submissions (id) ON DELETE CASCADE,
                channel TEXT NOT NULL,
                status TEXT NOT NULL CHECK (status IN ('queued', 'delivering', 'delivered', 'dead')),
                attempts INTEGER NOT NULL DEFAULT 0,
                next_attempt_at INTEGER NOT NULL,
                locked_until INTEGER,
                last_error TEXT,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL,
                delivered_at INTEGER,
                UNIQUE (submission_id, channel)
            );
            CREATE INDEX jobs_due ON jobs (status, next_attempt_at);

            CREATE TABLE attempts (
                job_id INTEGER NOT NULL REFERENCES jobs (id) ON DELETE CASCADE,
                attempt INTEGER NOT NULL,
                started_at INTEGER NOT NULL,
                duration_ms INTEGER NOT NULL,
                outcome TEXT NOT NULL CHECK (outcome IN ('delivered', 'retry', 'dead')),
                http_status INTEGER,
                error TEXT,
                PRIMARY KEY (job_id, attempt)
            );

            INSERT INTO submissions (id, idempotency_key, content_hash, payload, response, created_at)
                SELECT 'sub_' || lower(hex(randomblob(12))), idempotency_key, content_hash, payload,
                       '{"ok":true,"status":"accepted","migrated":true}', created_at
                FROM submissions_v1;
            INSERT INTO jobs (submission_id, channel, status, attempts, next_attempt_at, created_at, updated_at, delivered_at)
                SELECT s.id, 'mail',
                       CASE v.status WHEN 'delivered' THEN 'delivered' ELSE 'queued' END,
                       v.attempts, v.updated_at, v.created_at, v.updated_at, v.delivered_at
                FROM submissions_v1 v JOIN submissions s ON s.idempotency_key = v.idempotency_key;
            DROP TABLE submissions_v1;
            SQL);
    }
}
