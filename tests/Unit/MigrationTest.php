<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Database;
use ContactGateway\Tests\Support\TestApp;
use PDO;
use PHPUnit\Framework\TestCase;

/** A v0.1.0 database (no user_version, old tables) upgrades in place and keeps its messages. */
final class MigrationTest extends TestCase
{
    public function testNewerSchemaVersionIsRefusedInsteadOfDowngraded(): void
    {
        $dir = sys_get_temp_dir() . '/tcg-mig-newer-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $db = $dir . '/gateway.sqlite';
        $old = new PDO('sqlite:' . $db);
        $old->exec('PRAGMA user_version = 3');
        $old->exec('CREATE TABLE future (id INTEGER PRIMARY KEY)');
        unset($old);

        try {
            try {
                Database::connect($db);
                self::fail('a newer schema must not be opened by older code');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('newer than this code supports', $e->getMessage());
            }
            $check = new PDO('sqlite:' . $db);
            self::assertSame(3, Database::version($check));
            unset($check);
        } finally {
            $files = glob($dir . '/*');
            if ($files !== false) {
                array_map('unlink', $files);
            }
            @rmdir($dir);
        }
    }

    public function testV01DatabaseUpgradesAndPendingMessagesGetDelivered(): void
    {
        $dir = sys_get_temp_dir() . '/tcg-mig-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $old = new PDO('sqlite:' . $dir . '/gateway.sqlite');
        // Exact v0.1.0 DDL and two rows: one delivered, one left pending by an outage.
        $old->exec(<<<'SQL'
            CREATE TABLE rate_hits (bucket TEXT NOT NULL, expires_at INTEGER NOT NULL);
            CREATE INDEX rate_hits_bucket ON rate_hits (bucket, expires_at);
            CREATE TABLE used_tokens (token_hash TEXT PRIMARY KEY, expires_at INTEGER NOT NULL);
            CREATE TABLE submissions (idempotency_key TEXT PRIMARY KEY, content_hash TEXT NOT NULL,
                status TEXT NOT NULL CHECK (status IN ('pending', 'sending', 'delivered')), attempts INTEGER NOT NULL DEFAULT 0,
                payload TEXT NOT NULL, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, delivered_at INTEGER);
            INSERT INTO rate_hits VALUES ('ip:abc', 1799999999);
            INSERT INTO used_tokens VALUES ('hash-1', 1900000000);
            INSERT INTO submissions VALUES ('key-delivered-000001', 'h1', 'delivered', 1, '{"name":"Ada","email":"ada@example.com","subject":"","message":"Old delivered message."}', 1799990000, 1799990000, 1799990000);
            INSERT INTO submissions VALUES ('key-pending-00000001', 'h1', 'pending', 1, '{"name":"Grace","email":"grace@example.org","subject":"Hi","message":"Old pending message body."}', 1799995000, 1799995000, NULL);
            SQL);
        unset($old);

        $t = new TestApp(dir: $dir);
        try {
            self::assertSame(Database::SCHEMA_VERSION, Database::version($t->app->pdo));
            self::assertSame(2, $t->count('submissions'), 'both rows survive, even with the same content hash');
            self::assertSame(1, $t->count('used_tokens'), 'token reuse protection carries over');
            self::assertSame(0, $t->count('rate_hits'), 'old fixed-window hits are dropped');
            self::assertSame(1, $t->count('jobs', "status = 'delivered'"));
            self::assertSame(1, $t->count('jobs', "status = 'queued'"));

            self::assertSame(['delivered' => 1, 'retry' => 0, 'dead' => 0], $t->app->worker->runOnce());
            self::assertStringContainsString('Old pending message body.', (string) file_get_contents($t->sinkFiles()[0]));

            Database::migrate($t->app->pdo); // idempotent
            self::assertSame(2, $t->count('submissions'));
        } finally {
            $t->cleanup();
        }
    }
}
