<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Support;

use ContactGateway\App;
use ContactGateway\Config;
use ContactGateway\Delivery\Transport;
use ContactGateway\Http\Kernel;
use ContactGateway\Http\Request;
use ContactGateway\Response;
use ContactGateway\Security\FormStamp;
use ContactGateway\Verification\Verifier;

/** A fully wired App on a temporary SQLite file, a manual clock and a fake HTTP client. */
final class TestApp
{
    public const IP = '192.0.2.10';
    public const STAMP_KEY = 'stamp-key-not-secret-0123456789';
    public const INBOUND_SECRET = 'inbound-secret-not-real-0123456789';

    public readonly App $app;
    public readonly ManualClock $clock;
    public readonly FakeHttpClient $http;
    public readonly string $dir;
    private int $tokens = 0;

    /** @param array<string,mixed> $config */
    public function __construct(array $config = [], ?Verifier $verifier = null, ?Transport $transport = null, ?string $dir = null)
    {
        $this->dir = $dir ?? sys_get_temp_dir() . '/tcg-' . bin2hex(random_bytes(6));
        @mkdir($this->dir, 0700, true);
        $this->clock = new ManualClock();
        $this->http = new FakeHttpClient();
        $this->app = new App(Config::fromArray($config + [
            'hash_key' => 'test-key-not-secret-0123456789',
            'database' => $this->dir . '/gateway.sqlite',
            'form_stamp_key' => self::STAMP_KEY,
            'inbound_secret' => self::INBOUND_SECRET,
            'mail_sink' => $this->dir . '/sink',
        ]), $this->clock, $this->http, $verifier, $transport);
    }

    /**
     * A valid payload with a fresh token and a stamp issued 10 s ago.
     *
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    public function payload(array $override = []): array
    {
        return $override + [
            'name' => 'Ada Example',
            'email' => 'ada@example.com',
            'subject' => 'Project enquiry',
            'message' => 'Hello, I would like to talk about a project.',
            'token' => 'token-' . (++$this->tokens),
            'form_stamp' => FormStamp::issue(self::STAMP_KEY, $this->clock->now() - 10),
        ];
    }

    /** @param array<string,mixed> $payload */
    public function submit(array $payload, string $ip = self::IP, ?string $key = null): Response
    {
        return $this->app->gateway->submit($payload, $ip, strlen((string) json_encode($payload)), $key);
    }

    /** @param array<string,string> $headers */
    public function http(string $method, string $path, string $body = '', array $headers = []): Response
    {
        return $this->kernel()->handle(new Request($method, $path, $headers, $body, self::IP));
    }

    public function kernel(): Kernel
    {
        return $this->app->kernel;
    }

    /** @return list<string> */
    public function sinkFiles(): array
    {
        $files = glob($this->dir . '/sink/*.eml');

        return $files === false ? [] : $files;
    }

    public function count(string $table, string $where = '1'): int
    {
        return (int) $this->app->pdo->query("SELECT COUNT(*) FROM $table WHERE $where")->fetchColumn();
    }

    public function jobStatus(string $channel = 'mail'): string
    {
        $stmt = $this->app->pdo->prepare('SELECT status FROM jobs WHERE channel = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$channel]);

        return (string) $stmt->fetchColumn();
    }

    public function cleanup(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }
}
