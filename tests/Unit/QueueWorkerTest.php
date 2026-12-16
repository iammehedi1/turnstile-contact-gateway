<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Delivery\FailingTransport;
use ContactGateway\Http\HttpResult;
use ContactGateway\Queue\Backoff;
use ContactGateway\Security\Signature;
use ContactGateway\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueueWorkerTest extends TestCase
{
    private const SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    /** @var list<TestApp> */
    private array $apps = [];

    protected function tearDown(): void
    {
        foreach ($this->apps as $app) {
            $app->cleanup();
        }
    }

    /** @param array<string,mixed> $config */
    private function webhookApp(array $config = [], string $format = 'json'): TestApp
    {
        return $this->apps[] = new TestApp($config + ['channels' => [
            ['type' => 'webhook', 'name' => 'crm', 'url' => 'https://hooks.example.com/contact', 'format' => $format, 'secret' => self::SECRET],
        ]]);
    }

    /** @return array<string,mixed> */
    private function lastJob(TestApp $t): array
    {
        $row = $t->app->pdo->query('SELECT * FROM jobs ORDER BY id DESC LIMIT 1')->fetch();
        self::assertIsArray($row);

        /** @var array<string,mixed> $row */
        return $row;
    }

    public function testSignedWebhookFollowsStandardWebhooks(): void
    {
        $t = $this->webhookApp();
        $sub = $t->submit($t->payload());
        $t->app->worker->runOnce();

        $req = $t->http->requests[0];
        self::assertSame('https://hooks.example.com/contact', $req['url']);
        self::assertMatchesRegularExpression('/^msg_[0-9a-f]{24}$/', $req['headers']['webhook-id']);
        self::assertSame((string) $t->clock->now(), $req['headers']['webhook-timestamp']);
        self::assertTrue(Signature::verify(self::SECRET, $req['headers']['webhook-id'], $req['headers']['webhook-timestamp'], $req['headers']['webhook-signature'], $req['body'], $t->clock->now(), 300));

        $body = json_decode($req['body'], true);
        self::assertIsArray($body);
        self::assertSame('contact.submitted', $body['type']);
        self::assertSame($sub->body['submission_id'], $body['data']['submission_id']);
        self::assertSame('ada@example.com', $body['data']['email']);
        self::assertSame('delivered', $t->jobStatus('crm'));
    }

    public function testRetryKeepsTheSameWebhookIdAndFollowsTheBackoff(): void
    {
        $t = $this->webhookApp();
        $t->http->then(new HttpResult(500), new HttpResult(200));
        $t->submit($t->payload());

        self::assertSame(['delivered' => 0, 'retry' => 1, 'dead' => 0], $t->app->worker->runOnce());
        $job = $this->lastJob($t);
        $delay = (new Backoff(30, 21600))->delay((int) $job['id'], 1);
        self::assertSame($t->clock->now() + $delay, (int) $job['next_attempt_at']);
        self::assertSame('HTTP 500', $job['last_error']);

        $t->clock->advance($delay - 1);
        self::assertSame(['delivered' => 0, 'retry' => 0, 'dead' => 0], $t->app->worker->runOnce(), 'not due yet');
        $t->clock->advance(1);
        self::assertSame(['delivered' => 1, 'retry' => 0, 'dead' => 0], $t->app->worker->runOnce());

        self::assertSame($t->http->requests[0]['headers']['webhook-id'], $t->http->requests[1]['headers']['webhook-id'], 'receivers dedupe on webhook-id');
        self::assertNotSame($t->http->requests[0]['headers']['webhook-signature'], $t->http->requests[1]['headers']['webhook-signature'], 'fresh timestamp, fresh signature');
        $log = $t->app->queue->attempts((int) $job['id']);
        self::assertSame(['retry', 'delivered'], array_column($log, 'outcome'));
        self::assertSame([500, 200], array_map('intval', array_column($log, 'http_status')));
    }

    public function testRetryAfterIsHonouredButCapped(): void
    {
        $t = $this->webhookApp(['backoff_cap' => 3600]);
        $t->http->then(new HttpResult(429, null, 1800), new HttpResult(503, null, 999999), new HttpResult(200));
        $t->submit($t->payload());

        $t->app->worker->runOnce();
        self::assertSame($t->clock->now() + 1800, (int) $this->lastJob($t)['next_attempt_at']);
        $t->clock->advance(1800);
        $t->app->worker->runOnce();
        self::assertSame($t->clock->now() + 3600, (int) $this->lastJob($t)['next_attempt_at'], 'a hostile Retry-After cannot park the job for days');
    }

    /** @return iterable<string, array{HttpResult, string}> */
    public static function outcomes(): iterable
    {
        yield '408 timeout' => [new HttpResult(408), 'queued'];
        yield '425 too early' => [new HttpResult(425), 'queued'];
        yield '429 rate limited' => [new HttpResult(429), 'queued'];
        yield '500' => [new HttpResult(500), 'queued'];
        yield '502' => [new HttpResult(502), 'queued'];
        yield 'connect timeout' => [new HttpResult(0, 'Operation timed out'), 'queued'];
        yield 'DNS failure' => [new HttpResult(0, 'DNS: host does not resolve'), 'queued'];
        yield '400 bad request' => [new HttpResult(400), 'dead'];
        yield '401 wrong secret' => [new HttpResult(401), 'dead'];
        yield '404 gone path' => [new HttpResult(404), 'dead'];
        yield '410 gone' => [new HttpResult(410), 'dead'];
        yield '301 redirect' => [new HttpResult(301), 'dead'];
        yield 'SSRF policy' => [new HttpResult(0, 'blocked by target policy: resolves to non-public address 10.0.0.5', policyBlocked: true), 'dead'];
    }

    #[DataProvider('outcomes')]
    public function testFailureClassification(HttpResult $answer, string $state): void
    {
        $t = $this->webhookApp();
        $t->http->then($answer);
        $t->submit($t->payload());
        $t->app->worker->runOnce();

        self::assertSame($state, $t->jobStatus('crm'));
    }

    public function testAttemptsRunOutIntoTheDeadLetterQueue(): void
    {
        $t = $this->webhookApp(['max_attempts' => 3]);
        $t->http->then(new HttpResult(503));
        $t->submit($t->payload());

        for ($i = 0; $i < 3; $i++) {
            $t->app->worker->runOnce();
            $t->clock->advance(21600);
        }

        $job = $this->lastJob($t);
        self::assertSame('dead', $job['status']);
        self::assertSame(3, (int) $job['attempts']);
        self::assertSame('HTTP 503 (gave up after 3 attempts)', $job['last_error']);
        self::assertCount(3, $t->http->requests);
        self::assertSame(['delivered' => 0, 'retry' => 0, 'dead' => 0], $t->app->worker->runOnce(), 'dead jobs are never picked up again');
    }

    public function testDeadJobsCanBeReplayed(): void
    {
        $t = $this->webhookApp();
        $t->http->then(new HttpResult(410), new HttpResult(200));
        $t->submit($t->payload());
        $t->app->worker->runOnce();
        self::assertSame('dead', $t->jobStatus('crm'));

        self::assertSame(1, $t->app->queue->replay(null, $t->clock->now()));
        $t->app->worker->runOnce();
        self::assertSame('delivered', $t->jobStatus('crm'));
    }

    public function testChannelsFailIndependently(): void
    {
        $t = $this->apps[] = new TestApp(['channels' => [
            ['type' => 'mail', 'name' => 'mail'],
            ['type' => 'webhook', 'name' => 'crm', 'url' => 'https://hooks.example.com/contact', 'secret' => self::SECRET],
        ]]);
        $t->http->then(new HttpResult(500));
        $t->submit($t->payload());

        self::assertSame(['delivered' => 1, 'retry' => 1, 'dead' => 0], $t->app->worker->runOnce());
        self::assertSame('delivered', $t->jobStatus('mail'));
        self::assertSame('queued', $t->jobStatus('crm'));
        self::assertCount(1, $t->sinkFiles());
    }

    public function testAWorkerThatDiesMidSendLosesItsLeaseAndTheJobIsRedelivered(): void
    {
        $t = $this->apps[] = new TestApp(['lease_seconds' => 60]);
        $t->submit($t->payload());

        // A worker claims the job and is killed before recording anything.
        $claimed = $t->app->queue->claim($t->clock->now(), 10, 60, 8);
        self::assertCount(1, $claimed);
        self::assertSame('delivering', $t->jobStatus());
        self::assertSame(['delivered' => 0, 'retry' => 0, 'dead' => 0], $t->app->worker->runOnce(), 'leased jobs are skipped');

        $t->clock->advance(61);
        self::assertSame(['delivered' => 1, 'retry' => 0, 'dead' => 0], $t->app->worker->runOnce());
        self::assertSame(2, (int) $this->lastJob($t)['attempts']);
    }

    public function testFileSinkDoesNotWriteTwiceWhenBookkeepingWasLost(): void
    {
        $t = $this->apps[] = new TestApp(['lease_seconds' => 60]);
        $t->submit($t->payload());
        $t->app->worker->runOnce();
        $t->app->pdo->exec("UPDATE jobs SET status = 'queued'"); // as if the delivered update never committed

        $t->app->worker->runOnce();
        self::assertCount(1, $t->sinkFiles());
    }

    public function testLosingTheLeaseOnTheFinalAttemptDeadLetters(): void
    {
        $t = $this->apps[] = new TestApp(['max_attempts' => 1, 'lease_seconds' => 60]);
        $t->submit($t->payload());
        $t->app->queue->claim($t->clock->now(), 10, 60, 1);
        $t->clock->advance(61);

        $t->app->worker->runOnce();
        self::assertSame('dead', $t->jobStatus());
        self::assertSame('worker lost the lease on the final attempt', $this->lastJob($t)['last_error']);
    }

    public function testAStaleWorkerCannotOverwriteAnotherWorkersOutcome(): void
    {
        $t = $this->apps[] = new TestApp(['lease_seconds' => 60]);
        $t->submit($t->payload());
        $queue = $t->app->queue;

        $first = $queue->claim($t->clock->now(), 10, 60, 8);
        self::assertCount(1, $first);
        $t->clock->advance(61);
        $second = $queue->claim($t->clock->now(), 10, 60, 8);
        self::assertCount(1, $second);

        $queue->delivered($second[0], $t->clock->now());
        $queue->retry($first[0], $t->clock->now(), $t->clock->now() + 30, 'stale worker error');
        $queue->dead($first[0], $t->clock->now(), 'stale worker dead');

        self::assertSame('delivered', $t->jobStatus());
        $job = $this->lastJob($t);
        self::assertNull($job['last_error']);
        self::assertSame(2, (int) $job['attempts']);
    }

    public function testRemovedChannelIsDeadLetteredNotRetried(): void
    {
        $t = $this->webhookApp();
        $t->submit($t->payload());
        $t->app->pdo->exec("UPDATE jobs SET channel = 'removed'");

        $t->app->worker->runOnce();
        self::assertSame('dead', $t->jobStatus('removed'));
        self::assertStringContainsString('no longer configured', (string) $this->lastJob($t)['last_error']);
    }

    public function testMailOutageRetriesThroughTheQueue(): void
    {
        $failing = new FailingTransport();
        $t = $this->apps[] = new TestApp([], null, $failing);
        $t->submit($t->payload());

        self::assertSame(['delivered' => 0, 'retry' => 1, 'dead' => 0], $t->app->worker->runOnce());
        self::assertSame(1, $failing->attempts);
        self::assertSame('queued', $t->jobStatus());
    }

    public function testInlineRunOnlyTouchesItsOwnSubmission(): void
    {
        $t = $this->apps[] = new TestApp();
        $t->submit($t->payload(['message' => 'First queued message here.']));
        $second = $t->submit($t->payload(['message' => 'Second queued message here.']));

        $t->app->worker->runOnce(10, (string) $second->body['submission_id']);
        self::assertSame(1, $t->count('jobs', "status = 'delivered'"));
        self::assertSame(1, $t->count('jobs', "status = 'queued'"));
    }

    public function testSlackFormatEscapesMentionsAndLinks(): void
    {
        $t = $this->webhookApp(format: 'slack');
        $t->submit($t->payload(['name' => '<!channel> Mallory', 'message' => "Click <https://evil.example|reset> & win\nsecond line"]));
        $t->app->worker->runOnce();

        $body = json_decode($t->http->requests[0]['body'], true);
        self::assertIsArray($body);
        $text = $body['blocks'][0]['text']['text'];
        self::assertStringContainsString('&lt;!channel&gt; Mallory', $text);
        self::assertStringContainsString('&lt;https://evil.example|reset&gt; &amp; win', $text);
        self::assertStringContainsString("\n>second line", $text);
        self::assertStringNotContainsString('<!channel>', $t->http->requests[0]['body']);
    }

    public function testQueueStatsSplitRetryingFromFreshlyQueued(): void
    {
        $t = $this->webhookApp();
        $t->http->then(new HttpResult(500));
        $t->submit($t->payload(['message' => 'One that will be retried.']));
        $t->app->worker->runOnce();
        $t->submit($t->payload(['message' => 'One that is simply queued.']));
        $t->clock->advance(5);

        $stats = $t->app->queue->stats($t->clock->now());
        self::assertSame(1, $stats['queued']);
        self::assertSame(1, $stats['retrying']);
        self::assertSame(5, $stats['oldest_due_age']);
    }
}
