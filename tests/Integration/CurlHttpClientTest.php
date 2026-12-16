<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Integration;

use ContactGateway\App;
use ContactGateway\Config;
use ContactGateway\Http\CurlHttpClient;
use ContactGateway\Security\Signature;
use ContactGateway\Security\TargetPolicy;
use ContactGateway\Tests\Support\ManualClock;
use ContactGateway\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Real curl against a real local HTTP server (php -S on 127.0.0.1:10911): signatures verified
 * on the receiving side, Retry-After parsing, redirects not followed, timeouts, body cap, and
 * the SSRF policy refusing before any packet is sent.
 */
#[Group('integration')]
final class CurlHttpClientTest extends TestCase
{
    private const BASE = 'http://127.0.0.1:10911';
    private const SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    /** @var resource|null */
    private static $server = null;
    private static string $log;

    public static function setUpBeforeClass(): void
    {
        self::$log = sys_get_temp_dir() . '/tcg-receiver-' . bin2hex(random_bytes(4)) . '.log';
        $env = ['RECEIVER_LOG' => self::$log] + getenv();
        self::$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:10911', __DIR__ . '/receiver.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
        self::$server = is_resource(self::$server) ? self::$server : null;
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', 10911) !== false) {
                return;
            }
            usleep(100_000);
        }
        self::fail('receiver did not start on 127.0.0.1:10911');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        @unlink(self::$log);
    }

    protected function setUp(): void
    {
        file_put_contents(self::$log, '');
    }

    /** @return list<array{path:string, valid:bool, id:string, ua:string, body:string}> */
    private static function hits(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents(self::$log)), static fn (string $l): bool => $l !== '');

        /** @var list<array{path:string, valid:bool, id:string, ua:string, body:string}> */
        return array_values(array_map(static fn (string $l): mixed => json_decode($l, true), $lines));
    }

    private function client(int $timeout = 5): CurlHttpClient
    {
        return new CurlHttpClient(new TargetPolicy(true), 2, $timeout);
    }

    public function testSignedPostIsVerifiedByTheReceiver(): void
    {
        $body = '{"hello":"world"}';
        $result = $this->client()->post(self::BASE . '/ok', ['Content-Type' => 'application/json'] + Signature::headers(self::SECRET, 'msg_1', time(), $body), $body);

        self::assertSame(200, $result->status);
        self::assertTrue(self::hits()[0]['valid']);
        self::assertStringStartsWith('turnstile-contact-gateway/', self::hits()[0]['ua']);
    }

    public function testRetryAfterSecondsAndHttpDate(): void
    {
        $fail = $this->client()->post(self::BASE . '/fail', [], '{}');
        self::assertSame(503, $fail->status);
        self::assertSame(120, $fail->retryAfter);

        $date = $this->client()->post(self::BASE . '/date', [], '{}');
        self::assertSame(429, $date->status);
        self::assertEqualsWithDelta(600, (int) $date->retryAfter, 3);
    }

    public function testRedirectIsNotFollowed(): void
    {
        $result = $this->client()->post(self::BASE . '/redirect', [], '{}');

        self::assertSame(302, $result->status);
        self::assertSame(['/redirect'], array_column(self::hits(), 'path'));
    }

    public function testTimeoutIsANetworkError(): void
    {
        $started = microtime(true);
        $result = $this->client(timeout: 1)->post(self::BASE . '/slow', [], '{}');

        self::assertSame(0, $result->status);
        self::assertNotNull($result->error);
        self::assertLessThan(2.5, microtime(true) - $started);
    }

    public function testLargeResponseBodyIsCappedButStatusKept(): void
    {
        self::assertSame(200, $this->client()->post(self::BASE . '/big', [], '{}')->status);
    }

    public function testPolicyRefusesLoopbackBeforeConnecting(): void
    {
        $result = (new CurlHttpClient(new TargetPolicy(false)))->post('https://127.0.0.1:10911/ok', [], '{}');

        self::assertSame(0, $result->status);
        self::assertTrue($result->policyBlocked);
        self::assertSame([], self::hits(), 'no request reached the receiver');
    }

    public function testHeaderWithLineBreakIsRefused(): void
    {
        $result = $this->client()->post(self::BASE . '/ok', ['X-Test' => "a\r\nX-Injected: 1"], '{}');

        self::assertSame('header contains a line break', $result->error);
        self::assertSame([], self::hits());
    }

    public function testEnvironmentProxyIsIgnoredSoThePinnedAddressIsUsed(): void
    {
        $keys = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'];
        $saved = [];
        foreach ($keys as $key) {
            $saved[$key] = getenv($key);
            putenv($key === 'no_proxy' || $key === 'NO_PROXY' ? $key : "$key=http://127.0.0.1:1");
        }
        try {
            $body = '{}';
            $headers = ['Content-Type' => 'application/json'] + Signature::headers(self::SECRET, 'msg_proxy', time(), $body);
            $result = $this->client()->post(self::BASE . '/ok', $headers, $body);
            self::assertSame(200, $result->status);
        } finally {
            foreach ($saved as $key => $value) {
                if ($value === false) {
                    putenv($key);
                } else {
                    putenv("$key=$value");
                }
            }
        }
    }

    public function testEndToEndSubmissionToSignedWebhook(): void
    {
        $dir = sys_get_temp_dir() . '/tcg-e2e-' . bin2hex(random_bytes(4));
        $clock = new ManualClock(time());
        $app = new App(Config::fromArray([
            'hash_key' => 'test-key-not-secret-0123456789',
            'database' => "$dir/gateway.sqlite",
            'form_stamp_key' => TestApp::STAMP_KEY,
            'allow_private_targets' => true,
            'channels' => [['type' => 'webhook', 'name' => 'crm', 'url' => self::BASE . '/ok', 'secret' => self::SECRET]],
        ]), $clock);
        $payload = (new TestApp(dir: $dir . '-x'))->payload(['form_stamp' => \ContactGateway\Security\FormStamp::issue(TestApp::STAMP_KEY, $clock->now() - 5)]);

        $accepted = $app->gateway->submit($payload, '192.0.2.10', 300);
        self::assertSame(202, $accepted->status);
        self::assertSame(['delivered' => 1, 'retry' => 0, 'dead' => 0], $app->worker->runOnce());

        $hit = self::hits()[0];
        self::assertTrue($hit['valid'], 'receiver verified the Standard Webhooks signature');
        self::assertStringContainsString((string) $accepted->body['submission_id'], $hit['body']);
        array_map('unlink', (array) glob("$dir/*"));
        @rmdir($dir);
        array_map('unlink', (array) glob("$dir-x/*"));
        @rmdir("$dir-x");
    }
}
