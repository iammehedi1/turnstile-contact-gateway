<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Cli\Console;
use ContactGateway\Http\HttpResult;
use ContactGateway\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

final class ConsoleTest extends TestCase
{
    private TestApp $t;

    protected function setUp(): void
    {
        $this->t = new TestApp(['channels' => [
            ['type' => 'mail', 'name' => 'mail'],
            ['type' => 'webhook', 'name' => 'crm', 'url' => 'https://hooks.example.com/in', 'secret' => 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'],
        ], 'retention_days' => 1]);
    }

    protected function tearDown(): void
    {
        $this->t->cleanup();
    }

    /** @return array{int, string} */
    private function cli(string ...$argv): array
    {
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        $err = fopen('php://memory', 'w+');
        $code = (new Console($this->t->app, $out, $err))->run(array_values($argv));
        rewind($out);

        return [$code, (string) stream_get_contents($out)];
    }

    public function testWorkerOnceThenStatsAndDeadLetterTools(): void
    {
        $this->t->http->then(new HttpResult(410));
        $this->t->submit($this->t->payload());

        [$code, $out] = $this->cli('worker', '--once');
        self::assertSame(0, $code);
        self::assertStringContainsString('delivered=1 retry=0 dead=1', $out);

        [$code, $json] = $this->cli('queue:stats', '--json');
        self::assertSame(0, $code);
        self::assertSame(1, json_decode($json, true)['dead']);
        self::assertSame(3, $this->cli('queue:stats', '--fail-on-dead')[0], 'monitoring exit code');

        [, $list] = $this->cli('dlq:list');
        self::assertStringContainsString('crm', $list);
        self::assertStringContainsString('HTTP 410', $list);
        $jobId = (string) json_decode($this->cli('dlq:list', '--json')[1], true)[0]['id'];

        [$code, $show] = $this->cli('dlq:show', $jobId);
        self::assertSame(0, $code);
        self::assertMatchesRegularExpression('/^1\s+\S+ \S+\s+dead\s+410/m', $show);

        $this->t->http->answer(new HttpResult(200));
        self::assertSame([0, "Requeued 1 job(s).\n"], $this->cli('dlq:replay', $jobId));
        $this->cli('worker', '--once');
        self::assertSame("Dead-letter queue is empty.\n", $this->cli('dlq:list')[1]);
        self::assertSame(1, $this->cli('dlq:replay', $jobId)[0], 'nothing left to replay');
    }

    public function testUsageErrorsExitTwo(): void
    {
        self::assertSame(2, $this->cli('nope')[0]);
        self::assertSame(2, $this->cli('dlq:show')[0]);
        self::assertSame(2, $this->cli('dlq:replay', 'abc')[0]);
        self::assertSame(1, $this->cli('dlq:show', '999')[0]);
        [$code, $help] = $this->cli('--help');
        self::assertSame(0, $code);
        self::assertStringContainsString('dlq:replay', $help);
    }

    public function testAnArgumentWithATrailingNewlineIsNotParsedAsAnOption(): void
    {
        [$code, $out] = $this->cli('queue:stats', "--json\n");

        self::assertSame(0, $code);
        self::assertStringStartsWith('queued', $out);
    }

    public function testGcKeepsUndeliveredSubmissionsAndDropsOldDeliveredOnes(): void
    {
        $this->t->http->then(new HttpResult(410));
        $this->t->submit($this->t->payload(['message' => 'Webhook dead-lettered on this one.']));
        $this->cli('worker', '--once');
        $this->t->http->answer(new HttpResult(200));
        $this->t->clock->advance(60);
        $this->t->submit($this->t->payload(['message' => 'This one is fully delivered.']));
        $this->t->app->worker->runOnce(10, null);
        $this->t->clock->advance(2 * 86400);

        [$code, $json] = $this->cli('gc', '--json');
        self::assertSame(0, $code);
        $result = json_decode($json, true);
        self::assertSame(1, $result['submissions']);
        self::assertSame(1, $this->t->count('submissions'), 'the one with a dead-lettered webhook stays for the operator');
        self::assertSame(2, $this->t->count('jobs'), 'its jobs stay; the purged submission took its jobs with it');
    }

    public function testConfigCheckFlagsUnsafeWebhookTargets(): void
    {
        $bad = new TestApp(['channels' => [['type' => 'webhook', 'name' => 'internal', 'url' => 'https://10.0.0.5/hook', 'secret' => 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw']]]);
        try {
            $out = fopen('php://memory', 'w+');
            self::assertIsResource($out);
            self::assertSame(1, (new Console($bad->app, $out))->run(['config:check']));
            rewind($out);
            self::assertStringContainsString('FAIL channel internal', (string) stream_get_contents($out));
        } finally {
            $bad->cleanup();
        }
    }

    public function testStampCommandPrintsAStamp(): void
    {
        self::assertMatchesRegularExpression('/^v1\.\d+\.[A-Za-z0-9_-]{43}\n$/', $this->cli('stamp')[1]);
    }
}
