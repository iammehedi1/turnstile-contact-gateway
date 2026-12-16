<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Http\HttpResult;
use ContactGateway\Queue\Backoff;
use ContactGateway\Security\FormStamp;
use ContactGateway\Security\TargetPolicy;
use ContactGateway\Tests\Support\ScriptedTransport;
use ContactGateway\Tests\Support\TestApp;
use ContactGateway\Verification\VerificationResult;
use ContactGateway\Verification\Verifier;
use PHPUnit\Framework\TestCase;

/**
 * Runs tests/conformance/scenarios.json through the real PHP pipeline and compares the
 * outcome of every step with tests/conformance/expected.json. The browser simulator
 * (web/sim/gateway.js) is checked against the same golden file by sim.test.mjs, so the
 * Pages demo cannot drift from the server's behaviour unnoticed.
 *
 * Regenerate after an intended behaviour change: UPDATE_GOLDEN=1 vendor/bin/phpunit --filter Conformance
 */
final class ConformanceTest extends TestCase
{
    private const DIR = __DIR__ . '/../conformance';

    public function testPhpMatchesTheGoldenFile(): void
    {
        /** @var array{defaults: array<string,mixed>, scenarios: list<array{name:string, config?: array<string,mixed>, steps: list<array<string,mixed>>}>, addresses: list<string>, backoff: array{jobs: list<int>, attempts: list<int>}} $input */
        $input = json_decode((string) file_get_contents(self::DIR . '/scenarios.json'), true, 512, JSON_THROW_ON_ERROR);

        $actual = ['scenarios' => [], 'addresses' => [], 'backoff' => []];
        foreach ($input['scenarios'] as $scenario) {
            $actual['scenarios'][$scenario['name']] = $this->runScenario(($scenario['config'] ?? []) + $input['defaults'], $scenario['steps']);
        }
        foreach ($input['addresses'] as $ip) {
            $actual['addresses'][$ip] = TargetPolicy::isPublic($ip);
        }
        $backoff = new Backoff(30, 21600);
        foreach ($input['backoff']['jobs'] as $job) {
            foreach ($input['backoff']['attempts'] as $attempt) {
                $actual['backoff']["$job:$attempt"] = $backoff->delay($job, $attempt);
            }
        }

        $json = json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (getenv('UPDATE_GOLDEN') === '1') {
            file_put_contents(self::DIR . '/expected.json', $json);
        }
        self::assertJsonStringEqualsJsonFile(self::DIR . '/expected.json', $json);
    }

    /**
     * @param array<string,mixed> $config
     * @param list<array<string,mixed>> $steps
     * @return list<array<string,mixed>>
     */
    private function runScenario(array $config, array $steps): array
    {
        $verifier = new class () implements Verifier {
            public string $next = 'pass';

            public function verify(string $token, ?string $remoteIp = null, ?string $idempotencyKey = null): VerificationResult
            {
                [$verdict, $this->next] = [$this->next, 'pass'];

                return match ($verdict) {
                    'fail' => new VerificationResult(false, ['invalid-input-response']),
                    'spent' => new VerificationResult(false, ['timeout-or-duplicate']),
                    'unavailable' => new VerificationResult(false, ['verifier-unavailable']),
                    default => new VerificationResult(true, [], 'example.com'),
                };
            }
        };
        $mail = new ScriptedTransport();
        $t = new TestApp($config, $verifier, $mail);
        $out = [];
        try {
            foreach ($steps as $step) {
                $out[] = match (true) {
                    isset($step['advance']) => $this->advance($t, (int) $step['advance']),
                    isset($step['submit']) => $this->submit($t, $verifier, (array) $step['submit']),
                    isset($step['worker']) => $this->worker($t, $mail, (array) $step['worker']),
                    isset($step['crash']) => ['claimed' => count($t->app->queue->claim($t->clock->now(), 10, $t->app->config->leaseSeconds, $t->app->config->maxAttempts))],
                    isset($step['replay_dead']) => ['requeued' => $t->app->queue->replay(null, $t->clock->now())],
                    default => throw new \LogicException('unknown step ' . json_encode($step)),
                };
            }
        } finally {
            $t->cleanup();
        }

        return $out;
    }

    /** @return array<string,int> */
    private function advance(TestApp $t, int $seconds): array
    {
        $t->clock->advance($seconds);

        return ['now' => $t->clock->now() - 1_800_000_000];
    }

    /**
     * @param object{next:string} $verifier
     * @param array<string,mixed> $s
     * @return array<string,mixed>
     */
    private function submit(TestApp $t, object $verifier, array $s): array
    {
        $now = $t->clock->now();
        $age = array_key_exists('stamp_age', $s) ? $s['stamp_age'] : 10;
        $stamp = match (true) {
            $age === null => '',
            $age === 'forged' => 'v1.' . ($now - 60) . '.' . str_repeat('A', 43),
            default => FormStamp::issue(TestApp::STAMP_KEY, $now - (int) $age),
        };
        $verifier->next = is_string($s['verdict'] ?? null) ? $s['verdict'] : 'pass';
        $payload = ['form_stamp' => $stamp] + array_diff_key($s, array_flip(['stamp_age', 'verdict', 'ip'])) + [
            'name' => 'Ada Example',
            'email' => 'ada@example.com',
            'subject' => 'Project enquiry',
            'message' => 'Hello, I would like to talk about a project.',
        ];
        $r = $t->app->gateway->submit($payload, is_string($s['ip'] ?? null) ? $s['ip'] : TestApp::IP, strlen((string) json_encode($payload)));

        return array_filter([
            'status' => $r->status,
            'code' => $r->body['error'] ?? $r->body['status'] ?? null,
            'trace' => $r->traceString(),
            'retry_after' => $r->body['retry_after'] ?? null,
            'limit' => $r->body['limit'] ?? null,
            'fields' => isset($r->body['fields']) && is_array($r->body['fields']) ? array_keys($r->body['fields']) : null,
            'replayed' => $r->headers['Idempotent-Replayed'] ?? null,
        ], static fn ($v): bool => $v !== null);
    }

    /**
     * @param array<string,mixed> $answers channel => list of answers
     * @return array<string,mixed>
     */
    private function worker(TestApp $t, ScriptedTransport $mail, array $answers): array
    {
        $mail->script = isset($answers['mail']) && is_array($answers['mail']) ? array_values(array_map('strval', $answers['mail'])) : ['ok'];
        $http = [];
        foreach (isset($answers['crm']) && is_array($answers['crm']) ? $answers['crm'] : [200] as $a) {
            $http[] = match (true) {
                $a === 'blocked' => new HttpResult(0, 'blocked by target policy: resolves to non-public address 10.0.0.5', policyBlocked: true),
                $a === 0 => new HttpResult(0, 'connection timed out'),
                is_array($a) => new HttpResult((int) $a[0], null, (int) $a[1]),
                default => new HttpResult((int) $a),
            };
        }
        $t->http->answer(...$http);
        $tally = $t->app->worker->runOnce(20);
        $now = $t->clock->now();
        $jobs = [];
        foreach ($t->app->pdo->query('SELECT id, channel, status, attempts, next_attempt_at, last_error FROM jobs ORDER BY id')->fetchAll() as $j) {
            $jobs[] = [
                (int) $j['id'],
                $j['channel'],
                $j['status'],
                (int) $j['attempts'],
                $j['status'] === 'queued' ? (int) $j['next_attempt_at'] - $now : null,
                $j['last_error'],
            ];
        }

        return ['tally' => $tally, 'jobs' => $jobs];
    }
}
