<?php

declare(strict_types=1);

namespace ContactGateway\Tests;

use ContactGateway\Database;
use ContactGateway\Delivery\FailingTransport;
use ContactGateway\Delivery\FileTransport;
use ContactGateway\Delivery\Transport;
use ContactGateway\Gateway;
use ContactGateway\Verification\FixtureVerifier;
use PDO;
use PHPUnit\Framework\TestCase;

final class GatewayTest extends TestCase
{
    private const IP = '192.0.2.10';

    private string $dir;
    private PDO $pdo;
    private ManualClock $clock;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tcg-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $this->pdo = Database::connect($this->dir . '/gateway.sqlite');
        $this->clock = new ManualClock();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,*/}*', GLOB_BRACE) ?: [] as $path) {
            is_dir($path) ? null : unlink($path);
        }
        @rmdir($this->dir . '/sink');
        @rmdir($this->dir);
    }

    public function testValidSubmissionIsDeliveredToTheSink(): void
    {
        $response = $this->gateway()->submit($this->payload(), self::IP, 200);

        self::assertSame(200, $response->status);
        self::assertSame('delivered', $response->body['status']);
        self::assertCount(1, $this->sinkFiles());
        $mail = file_get_contents($this->sinkFiles()[0]);
        self::assertStringContainsString('Reply-To: ada@example.com', $mail);
        self::assertStringContainsString('Subject: [Contact] Project enquiry', $mail);
        self::assertStringContainsString('Hello, I would like to talk about a project.', $mail);
    }

    public function testInvalidTokenIsRejectedAndNothingIsSent(): void
    {
        $response = $this->gateway(verifier: new FixtureVerifier(FixtureVerifier::FAIL_SECRET))
            ->submit($this->payload(), self::IP, 200);

        self::assertSame(403, $response->status);
        self::assertSame('verification_failed', $response->body['error']);
        self::assertCount(0, $this->sinkFiles());
        self::assertSame(0, $this->rows('submissions'));
    }

    public function testMissingTokenFailsValidationBeforeVerification(): void
    {
        $verifier = new FixtureVerifier();
        $response = $this->gateway(verifier: $verifier)->submit($this->payload(['token' => '']), self::IP, 200);

        self::assertSame(422, $response->status);
        self::assertArrayHasKey('token', $response->body['fields']);
        self::assertSame([], $verifier->calls);
    }

    public function testReusedTokenIsRejectedWithoutCallingTheVerifierAgain(): void
    {
        $verifier = new FixtureVerifier();
        $gateway = $this->gateway(verifier: $verifier);

        self::assertSame(200, $gateway->submit($this->payload(), self::IP, 200)->status);
        $second = $gateway->submit($this->payload(['message' => 'A different message body here.']), self::IP, 200);

        self::assertSame(409, $second->status);
        self::assertSame('token_reused', $second->body['reason']);
        self::assertCount(1, $verifier->calls);
        self::assertCount(1, $this->sinkFiles());
    }

    public function testTokenReuseSurvivesARestart(): void
    {
        $this->gateway()->submit($this->payload(), self::IP, 200);

        // New PDO connection and gateway: duplicate protection lives in SQLite, not memory.
        $this->pdo = Database::connect($this->dir . '/gateway.sqlite');
        $again = $this->gateway()->submit($this->payload(['message' => 'Another message after restart.']), self::IP, 200);

        self::assertSame(409, $again->status);
        self::assertSame('token_reused', $again->body['reason']);
    }

    public function testSpentTokenFromTurnstileIsReportedAsDuplicate(): void
    {
        $response = $this->gateway(verifier: new FixtureVerifier(FixtureVerifier::SPENT_SECRET))
            ->submit($this->payload(), self::IP, 200);

        self::assertSame(409, $response->status);
        self::assertSame('token_reused', $response->body['reason']);
    }

    public function testIdenticalContentWithFreshTokenIsADuplicate(): void
    {
        $gateway = $this->gateway();
        $gateway->submit($this->payload(), self::IP, 200);
        $again = $gateway->submit($this->payload(['token' => 'fresh-token-2']), self::IP, 200);

        self::assertSame(409, $again->status);
        self::assertSame('content_duplicate', $again->body['reason']);
        self::assertCount(1, $this->sinkFiles());
    }

    public function testRateLimitBlocksThenExpires(): void
    {
        $gateway = $this->gateway(config: ['rate_limit_max' => 2, 'rate_limit_window' => 60]);

        self::assertSame(200, $gateway->submit($this->payload(['token' => 't1', 'message' => 'First message body.']), self::IP, 200)->status);
        $this->clock->advance(10);
        self::assertSame(200, $gateway->submit($this->payload(['token' => 't2', 'message' => 'Second message body.']), self::IP, 200)->status);

        $blocked = $gateway->submit($this->payload(['token' => 't3', 'message' => 'Third message body.']), self::IP, 200);
        self::assertSame(429, $blocked->status);
        self::assertSame(50, $blocked->body['retry_after']);
        self::assertSame('50', $blocked->headers['Retry-After']);

        // Another IP is unaffected.
        self::assertSame(200, $gateway->submit($this->payload(['token' => 't4', 'message' => 'Other visitor body.']), '198.51.100.7', 200)->status);

        $this->clock->advance(50); // first hit expires
        self::assertSame(200, $gateway->submit($this->payload(['token' => 't5', 'message' => 'Fourth message body.']), self::IP, 200)->status);
        self::assertCount(4, $this->sinkFiles());
    }

    public function testRateLimitStoresOnlyHashedIps(): void
    {
        $this->gateway()->submit($this->payload(), self::IP, 200);

        $dump = json_encode($this->pdo->query('SELECT * FROM rate_hits')->fetchAll());
        self::assertStringNotContainsString(self::IP, $dump);
        self::assertStringNotContainsString('token-1', json_encode($this->pdo->query('SELECT * FROM used_tokens')->fetchAll()));
    }

    public function testDownstreamFailureThenRetryDeliversExactlyOnce(): void
    {
        $key = 'retry-key-0123456789';
        $failing = new FailingTransport();

        $first = $this->gateway(transport: $failing)->submit($this->payload(['idempotency_key' => $key]), self::IP, 200);
        self::assertSame(502, $first->status);
        self::assertSame('pending', $first->body['status']);
        self::assertSame($key, $first->body['idempotency_key']);
        self::assertSame(1, $failing->attempts);
        self::assertSame('pending', $this->statusOf($key));
        self::assertCount(0, $this->sinkFiles());

        // Downstream recovers; client retries with the same key and a fresh Turnstile token.
        $healthy = $this->gateway();
        $retry = $healthy->submit($this->payload(['idempotency_key' => $key, 'token' => 'token-2']), self::IP, 200);
        self::assertSame(200, $retry->status);
        self::assertSame('delivered', $retry->body['status']);
        self::assertCount(1, $this->sinkFiles());

        // Retrying again after delivery is answered from storage: no second send.
        $replay = $healthy->submit($this->payload(['idempotency_key' => $key, 'token' => 'token-3']), self::IP, 200);
        self::assertSame(200, $replay->status);
        self::assertSame('already_delivered', $replay->body['status']);
        self::assertCount(1, $this->sinkFiles());
        self::assertSame(2, (int) $this->pdo->query("SELECT attempts FROM submissions")->fetchColumn());
    }

    public function testEachRetryWhileStillFailingIsOneAttempt(): void
    {
        $key = 'retry-key-abcdefghij';
        $failing = new FailingTransport();
        $gateway = $this->gateway(transport: $failing);

        $gateway->submit($this->payload(['idempotency_key' => $key]), self::IP, 200);
        $retry = $gateway->submit($this->payload(['idempotency_key' => $key, 'token' => 'token-2']), self::IP, 200);

        self::assertSame(502, $retry->status);
        self::assertSame(2, $failing->attempts);
        self::assertSame('pending', $this->statusOf($key));
    }

    public function testRetryWithSameKeyButDifferentContentIsRefused(): void
    {
        $key = 'retry-key-conflict01';
        $this->gateway(transport: new FailingTransport())->submit($this->payload(['idempotency_key' => $key]), self::IP, 200);
        $response = $this->gateway()->submit($this->payload(['idempotency_key' => $key, 'token' => 'token-2', 'message' => 'Changed body for same key.']), self::IP, 200);

        self::assertSame(409, $response->status);
        self::assertSame('idempotency_conflict', $response->body['error']);
        self::assertCount(0, $this->sinkFiles());
    }

    public function testMessageInFlightIsNotSentByASecondRequest(): void
    {
        $key = 'retry-key-inflight01';
        $this->gateway(transport: new FailingTransport())->submit($this->payload(['idempotency_key' => $key]), self::IP, 200);
        $this->pdo->exec("UPDATE submissions SET status = 'sending'");

        $response = $this->gateway()->submit($this->payload(['idempotency_key' => $key, 'token' => 'token-2']), self::IP, 200);

        self::assertSame(409, $response->status);
        self::assertSame('in_progress', $response->body['error']);
        self::assertCount(0, $this->sinkFiles());
    }

    public function testOversizedPayloadIsRejectedFirst(): void
    {
        $verifier = new FixtureVerifier();
        $response = $this->gateway(verifier: $verifier)->submit($this->payload(), self::IP, 16385);

        self::assertSame(413, $response->status);
        self::assertSame([], $verifier->calls);
        self::assertSame(0, $this->rows('rate_hits'));
    }

    public function testNoLiveEmailPathExists(): void
    {
        // The only transports are the file sink and the failing stub; nothing can reach a mail server.
        $source = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__) . '/src')) as $file) {
            if ($file->isFile()) {
                $source .= file_get_contents($file->getPathname());
            }
        }
        self::assertDoesNotMatchRegularExpression('/\bmail\s*\(|fsockopen|stream_socket_client|smtp/i', $source);
    }

    private function gateway(?FixtureVerifier $verifier = null, ?Transport $transport = null, array $config = []): Gateway
    {
        return new Gateway(
            $this->pdo,
            $verifier ?? new FixtureVerifier(),
            $transport ?? new FileTransport($this->dir . '/sink'),
            $this->clock,
            $config + ['ip_hash_key' => 'test-key-not-secret-0123456789'],
        );
    }

    private function payload(array $override = []): array
    {
        return $override + [
            'name' => 'Ada Example',
            'email' => 'ada@example.com',
            'subject' => 'Project enquiry',
            'message' => 'Hello, I would like to talk about a project.',
            'token' => 'token-1',
        ];
    }

    /** @return list<string> */
    private function sinkFiles(): array
    {
        return glob($this->dir . '/sink/*.eml') ?: [];
    }

    private function statusOf(string $key): string
    {
        $stmt = $this->pdo->prepare('SELECT status FROM submissions WHERE idempotency_key = ?');
        $stmt->execute([$key]);

        return (string) $stmt->fetchColumn();
    }

    private function rows(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    }
}
