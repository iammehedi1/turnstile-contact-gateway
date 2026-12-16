<?php

declare(strict_types=1);

namespace ContactGateway\Cli;

use ContactGateway\App;
use ContactGateway\Database;
use ContactGateway\Security\FormStamp;
use ContactGateway\Security\TargetPolicy;

/**
 * Operator CLI (bin/gateway). Exit codes: 0 ok, 1 failure or check failed, 2 usage error,
 * 3 dead-lettered jobs present (queue:stats --fail-on-dead, for monitoring checks).
 */
final class Console
{
    public const USAGE = <<<'TXT'
        Usage: bin/gateway <command> [options]

        Delivery
          worker [--once] [--batch=N] [--sleep=S]   Deliver due jobs. Loops until SIGTERM unless --once.
          queue:stats [--json] [--fail-on-dead]     Counts per state and the age of the oldest due job.
          dlq:list [--json] [--limit=N]             Dead-lettered jobs with their last error.
          dlq:show <job-id> [--json]                Every attempt of one job: time, outcome, HTTP status.
          dlq:replay <job-id>|--all                 Requeue dead jobs with a fresh attempt budget.

        Maintenance
          gc [--json]                               Purge expired rate hits and tokens, and delivered
                                                    submissions older than retention_days.
          config:check [--json]                     Validate config and run the SSRF policy on webhook URLs.
          stamp                                     Print a form stamp (for curl tests).

        Config comes from CONTACT_GATEWAY_CONFIG, else ./config.php, else config.example.php.
        Exit codes: 0 ok, 1 failure, 2 usage error, 3 dead-lettered jobs present (--fail-on-dead).
        TXT;

    /** @var resource */
    private $out;
    /** @var resource */
    private $err;
    private bool $stop = false;

    /**
     * @param resource|null $out
     * @param resource|null $err
     */
    public function __construct(private readonly App $app, $out = null, $err = null)
    {
        $this->out = $out ?? STDOUT;
        $this->err = $err ?? STDERR;
    }

    /** @param list<string> $argv arguments after the script name */
    public function run(array $argv): int
    {
        $command = $argv[0] ?? '--help';
        [$args, $opts] = self::parse(array_slice($argv, 1));
        $json = isset($opts['json']);

        return match ($command) {
            '--help', '-h', 'help' => $this->write(self::USAGE . "\n", 0),
            'worker' => $this->worker(isset($opts['once']), self::int($opts, 'batch', 20), self::int($opts, 'sleep', 5)),
            'queue:stats' => $this->stats($json, isset($opts['fail-on-dead'])),
            'dlq:list' => $this->dlqList($json, self::int($opts, 'limit', 50)),
            'dlq:show' => isset($args[0]) && ctype_digit($args[0]) ? $this->dlqShow((int) $args[0], $json) : $this->usage('dlq:show needs a numeric job id.'),
            'dlq:replay' => $this->dlqReplay($args[0] ?? null, isset($opts['all'])),
            'gc' => $this->gc($json),
            'config:check' => $this->configCheck($json),
            'stamp' => $this->write(FormStamp::issue($this->app->config->formStampKey, $this->app->clock->now()) . "\n", 0),
            default => $this->usage("Unknown command '$command'."),
        };
    }

    private function worker(bool $once, int $batch, int $sleep): int
    {
        if (!$once && function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            $handler = function (): void {
                $this->stop = true; // finish the current attempt, then exit cleanly (systemd stop, deploys)
            };
            pcntl_signal(SIGTERM, $handler);
            pcntl_signal(SIGINT, $handler);
        }
        do {
            $tally = $this->app->worker->runOnce($batch);
            if (array_sum($tally) > 0) {
                $this->write(sprintf("%s delivered=%d retry=%d dead=%d\n", gmdate('c', $this->app->clock->now()), $tally['delivered'], $tally['retry'], $tally['dead']), 0);
            }
            if (!$once && !$this->stop && array_sum($tally) < $batch) {
                sleep($sleep);
            }
        } while (!$once && !$this->stop);

        return 0;
    }

    private function stats(bool $json, bool $failOnDead): int
    {
        $stats = $this->app->queue->stats($this->app->clock->now());
        $code = $failOnDead && $stats['dead'] > 0 ? 3 : 0;
        if ($json) {
            return $this->write(self::json($stats), $code);
        }
        $lines = '';
        foreach ($stats as $state => $n) {
            $lines .= sprintf("%-15s %d\n", $state, $n);
        }

        return $this->write($lines, $code);
    }

    private function dlqList(bool $json, int $limit): int
    {
        $rows = $this->app->queue->list('dead', $limit);
        if ($json) {
            return $this->write(self::json($rows), 0);
        }
        if ($rows === []) {
            return $this->write("Dead-letter queue is empty.\n", 0);
        }
        $out = sprintf("%-6s %-28s %-10s %-8s %s\n", 'JOB', 'SUBMISSION', 'CHANNEL', 'ATTEMPTS', 'LAST ERROR');
        foreach ($rows as $r) {
            $out .= sprintf("%-6s %-28s %-10s %-8s %s\n", self::str($r['id']), self::str($r['submission_id']), self::str($r['channel']), self::str($r['attempts']), self::str($r['last_error']));
        }

        return $this->write($out, 0);
    }

    private function dlqShow(int $id, bool $json): int
    {
        $rows = $this->app->queue->attempts($id);
        if ($rows === []) {
            return $this->write("No attempts recorded for job $id.\n", 1);
        }
        if ($json) {
            return $this->write(self::json($rows), 0);
        }
        $out = sprintf("%-8s %-20s %-10s %-6s %-6s %s\n", 'ATTEMPT', 'STARTED (UTC)', 'OUTCOME', 'HTTP', 'MS', 'ERROR');
        foreach ($rows as $r) {
            $out .= sprintf("%-8s %-20s %-10s %-6s %-6s %s\n", self::str($r['attempt']), gmdate('Y-m-d H:i:s', (int) self::str($r['started_at'])), self::str($r['outcome']), self::str($r['http_status'] ?? '-'), self::str($r['duration_ms']), self::str($r['error'] ?? ''));
        }

        return $this->write($out, 0);
    }

    private function dlqReplay(?string $id, bool $all): int
    {
        if (!$all && ($id === null || !ctype_digit($id))) {
            return $this->usage('dlq:replay needs a numeric job id or --all.');
        }
        $n = $this->app->queue->replay($all ? null : (int) $id, $this->app->clock->now());

        return $this->write("Requeued $n job(s).\n", $n > 0 || $all ? 0 : 1);
    }

    private function gc(bool $json): int
    {
        $now = $this->app->clock->now();
        $c = $this->app->config;
        $pdo = $this->app->pdo;
        $result = ['rate_hits' => 0, 'used_tokens' => 0, 'submissions' => 0];
        $stmt = $pdo->prepare('DELETE FROM rate_hits WHERE at <= ?');
        $stmt->execute([$now - max($c->ipWindow, $c->emailWindow)]);
        $result['rate_hits'] = $stmt->rowCount();
        $stmt = $pdo->prepare('DELETE FROM used_tokens WHERE expires_at <= ?');
        $stmt->execute([$now]);
        $result['used_tokens'] = $stmt->rowCount();
        // Personal data is kept only as long as needed: fully delivered submissions past retention go.
        // Anything with an undelivered or dead job stays until an operator deals with it.
        $stmt = $pdo->prepare("DELETE FROM submissions WHERE created_at <= ? AND NOT EXISTS (SELECT 1 FROM jobs WHERE jobs.submission_id = submissions.id AND jobs.status <> 'delivered')");
        $stmt->execute([$now - $c->retentionDays * 86400]);
        $result['submissions'] = $stmt->rowCount();

        return $json ? $this->write(self::json($result), 0) : $this->write(sprintf("Purged %d rate hits, %d tokens, %d submissions.\n", ...array_values($result)), 0);
    }

    private function configCheck(bool $json): int
    {
        $c = $this->app->config;
        $policy = new TargetPolicy($c->allowPrivateTargets);
        $checks = [['check' => 'schema', 'ok' => Database::version($this->app->pdo) === Database::SCHEMA_VERSION, 'detail' => 'version ' . Database::version($this->app->pdo)]];
        $checks[] = ['check' => 'verifier', 'ok' => true, 'detail' => $c->verifier . ($c->verifier === 'fixture' ? ' (offline test mode, not for production)' : '')];
        foreach ($c->channels as $channel) {
            if ($channel['type'] !== 'webhook') {
                $checks[] = ['check' => "channel {$channel['name']}", 'ok' => true, 'detail' => "mail via {$c->mailTransport}"];
                continue;
            }
            $verdict = $policy->check($channel['url'] ?? '');
            $checks[] = ['check' => "channel {$channel['name']}", 'ok' => $verdict['ok'], 'detail' => $verdict['ok'] ? 'resolves to ' . implode(', ', $verdict['ips']) : $verdict['reason']];
        }
        $ok = !in_array(false, array_column($checks, 'ok'), true);
        if ($json) {
            return $this->write(self::json(['ok' => $ok, 'checks' => $checks]), $ok ? 0 : 1);
        }
        $out = '';
        foreach ($checks as $check) {
            $out .= sprintf("%-4s %-18s %s\n", $check['ok'] ? 'ok' : 'FAIL', $check['check'], $check['detail']);
        }

        return $this->write($out, $ok ? 0 : 1);
    }

    private function usage(string $message): int
    {
        fwrite($this->err, $message . "\n\n" . self::USAGE . "\n");

        return 2;
    }

    private function write(string $text, int $code): int
    {
        fwrite($this->out, $text);

        return $code;
    }

    /**
     * @param list<string> $argv
     * @return array{0: list<string>, 1: array<string,string>}
     */
    private static function parse(array $argv): array
    {
        $args = [];
        $opts = [];
        foreach ($argv as $a) {
            if (preg_match('/^--([a-z-]+)(?:=(.*))?$/D', $a, $m) === 1) {
                $opts[$m[1]] = $m[2] ?? '';
            } else {
                $args[] = $a;
            }
        }

        return [$args, $opts];
    }

    /** @param array<string,string> $opts */
    private static function int(array $opts, string $name, int $default): int
    {
        return isset($opts[$name]) && ctype_digit($opts[$name]) && (int) $opts[$name] > 0 ? (int) $opts[$name] : $default;
    }

    private static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    private static function json(mixed $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }
}
