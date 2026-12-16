<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Http\Request;
use ContactGateway\Security\FormStamp;
use ContactGateway\Security\Signature;
use ContactGateway\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KernelTest extends TestCase
{
    private TestApp $t;

    protected function setUp(): void
    {
        $this->t = new TestApp(['allowed_origins' => ['https://www.example.com'], 'ops_token' => 'ops-token-not-secret-0123', 'ip_limit' => 1]);
    }

    protected function tearDown(): void
    {
        $this->t->cleanup();
    }

    private function json(mixed $payload): string
    {
        return (string) json_encode($payload);
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function routes(): iterable
    {
        yield 'unknown api path' => ['GET', '/api/nope', 404, 'not_found'];
        yield 'outside api' => ['GET', '/wp-login.php', 404, 'not_found'];
        yield 'GET contact' => ['GET', '/api/contact', 405, 'method_not_allowed'];
        yield 'POST health' => ['POST', '/api/health', 405, 'method_not_allowed'];
        yield 'DELETE stamp' => ['DELETE', '/api/form-stamp', 405, 'method_not_allowed'];
    }

    #[DataProvider('routes')]
    public function testRouting(string $method, string $path, int $status, string $error): void
    {
        $r = $this->t->http($method, $path);

        self::assertSame($status, $r->status);
        self::assertSame($error, $r->body['error']);
        self::assertSame('no-store', $r->headers['Cache-Control']);
        if ($status === 405) {
            self::assertArrayHasKey('Allow', $r->headers);
        }
    }

    public function testPreflightForAnAllowedOrigin(): void
    {
        $r = $this->t->http('OPTIONS', '/api/contact', '', ['Origin' => 'https://www.example.com']);

        self::assertSame(204, $r->status);
        self::assertSame('https://www.example.com', $r->headers['Access-Control-Allow-Origin']);
        self::assertStringContainsString('Idempotency-Key', $r->headers['Access-Control-Allow-Headers']);
        self::assertSame('Origin', $r->headers['Vary']);
    }

    public function testPreflightForAForeignOriginGetsNoCorsHeaders(): void
    {
        $r = $this->t->http('OPTIONS', '/api/contact', '', ['Origin' => 'https://evil.example']);

        self::assertArrayNotHasKey('Access-Control-Allow-Origin', $r->headers);
        self::assertArrayNotHasKey('Access-Control-Allow-Methods', $r->headers);
    }

    public function testForeignOriginCannotPost(): void
    {
        $r = $this->t->http('POST', '/api/contact', $this->json($this->t->payload()), ['Origin' => 'https://evil.example', 'Content-Type' => 'application/json']);

        self::assertSame(403, $r->status);
        self::assertSame('origin_not_allowed', $r->body['error']);
        self::assertSame(0, $this->t->count('rate_hits'));
    }

    public function testAllowedOriginPostsAndGetsCorsHeaders(): void
    {
        $r = $this->t->http('POST', '/api/contact', $this->json($this->t->payload()), ['Origin' => 'https://www.example.com', 'Content-Type' => 'application/json; charset=utf-8']);

        self::assertSame(202, $r->status);
        self::assertSame('https://www.example.com', $r->headers['Access-Control-Allow-Origin']);
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function badBodies(): iterable
    {
        yield 'broken json' => ['application/json', '{not json', 400, 'bad_json'];
        yield 'json array' => ['application/json', '["a","b"]', 400, 'bad_json'];
        yield 'empty json array' => ['application/json', '[]', 400, 'bad_json'];
        yield 'json scalar' => ['application/json', '"text"', 400, 'bad_json'];
        yield 'too deep' => ['application/json', '{"a":{"b":{"c":{"d":{"e":1}}}}}', 400, 'bad_json'];
        yield 'text/plain' => ['text/plain', 'name=Ada', 415, 'unsupported_media_type'];
        yield 'no content type' => ['', '{}', 415, 'unsupported_media_type'];
    }

    #[DataProvider('badBodies')]
    public function testBodyParsing(string $type, string $body, int $status, string $error): void
    {
        $r = $this->t->http('POST', '/api/contact', $body, $type === '' ? [] : ['Content-Type' => $type]);

        self::assertSame($status, $r->status);
        self::assertSame($error, $r->body['error']);
    }

    public function testOversizedJsonIsNotDecodedAndAnswers413(): void
    {
        $body = $this->json($this->t->payload(['message' => str_repeat('a', 20000)]));
        $r = $this->t->http('POST', '/api/contact', $body, ['Content-Type' => 'application/json']);

        self::assertSame(413, $r->status);
    }

    public function testFormEncodedBodyWithTheTurnstileFieldName(): void
    {
        $payload = $this->t->payload();
        $payload['cf-turnstile-response'] = $payload['token'];
        unset($payload['token']);
        $r = $this->t->http('POST', '/api/contact', http_build_query($payload), ['Content-Type' => 'application/x-www-form-urlencoded']);

        self::assertSame(202, $r->status);
    }

    public function testIdempotencyKeyHeaderIsUsed(): void
    {
        $r = $this->t->http('POST', '/api/contact', $this->json($this->t->payload()), ['Content-Type' => 'application/json', 'Idempotency-Key' => 'hdr-key-0123456789abc']);

        self::assertSame('hdr-key-0123456789abc', $r->body['idempotency_key']);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{string, array<string,string>}
     */
    private function signed(array $payload, ?int $timestamp = null, string $secret = TestApp::INBOUND_SECRET, string $id = ''): array
    {
        $body = $this->json($payload);
        $id = $id !== '' ? $id : 'req_' . bin2hex(random_bytes(6));

        return [$body, ['Content-Type' => 'application/json'] + Signature::headers($secret, $id, $timestamp ?? $this->t->clock->now(), $body)];
    }

    /**
     * Stamp minted by the WordPress plugin with the shared secret.
     *
     * @param array<string,mixed> $o
     * @return array<string,mixed>
     */
    private function pluginPayload(array $o = []): array
    {
        return $this->t->payload($o + ['form_stamp' => FormStamp::issue(TestApp::INBOUND_SECRET, $this->t->clock->now() - 10)]);
    }

    public function testSignedRequestMayRelayTheVisitorIp(): void
    {
        // ip_limit is 1: two relayed visitors from one WordPress server must not share a bucket.
        [$b1, $h1] = $this->signed($this->pluginPayload(['client_ip' => '198.51.100.1', 'message' => 'Visitor one writes here.']));
        [$b2, $h2] = $this->signed($this->pluginPayload(['client_ip' => '198.51.100.2', 'message' => 'Visitor two writes here.']));

        self::assertSame(202, $this->t->http('POST', '/api/contact', $b1, $h1)->status);
        self::assertSame(202, $this->t->http('POST', '/api/contact', $b2, $h2)->status);
    }

    public function testUnsignedRequestCannotChooseItsIp(): void
    {
        $p1 = $this->json($this->t->payload(['client_ip' => '198.51.100.1', 'message' => 'Visitor one writes here.']));
        $p2 = $this->json($this->t->payload(['client_ip' => '198.51.100.2', 'message' => 'Visitor two writes here.']));
        $h = ['Content-Type' => 'application/json'];

        self::assertSame(202, $this->t->http('POST', '/api/contact', $p1, $h)->status);
        self::assertSame(429, $this->t->http('POST', '/api/contact', $p2, $h)->status, 'client_ip ignored: both count against the socket IP');
    }

    public function testPluginStampIsCheckedWithTheSharedSecret(): void
    {
        [$body, $headers] = $this->signed($this->t->payload()); // stamp made with the browser stamp key

        self::assertSame('form_invalid', $this->t->http('POST', '/api/contact', $body, $headers)->body['error']);
    }

    /** @return iterable<string, array{callable(KernelTest): array{string, array<string,string>}}> */
    public static function badSignatures(): iterable
    {
        yield 'wrong secret' => [static fn (KernelTest $k): array => $k->signedFor(secret: 'another-secret-entirely-0123456789')];
        yield 'stale timestamp' => [static fn (KernelTest $k): array => $k->signedFor(age: 301)];
        yield 'future timestamp' => [static fn (KernelTest $k): array => $k->signedFor(age: -301)];
        yield 'tampered body' => [static function (KernelTest $k): array {
            [$body, $h] = $k->signedFor();

            return [str_replace('Ada Example', 'Eve Example', $body), $h];
        }];
        yield 'id without signature' => [static fn (KernelTest $k): array => [$k->signedFor()[0], ['Content-Type' => 'application/json', 'webhook-id' => 'x', 'webhook-timestamp' => '1']]];
    }

    /** @return array{string, array<string,string>} */
    public function signedFor(string $secret = TestApp::INBOUND_SECRET, int $age = 0): array
    {
        return $this->signed($this->pluginPayload(), $this->t->clock->now() - $age, $secret);
    }

    /** @param callable(KernelTest): array{string, array<string,string>} $make */
    #[DataProvider('badSignatures')]
    public function testBadSignaturesAre401(callable $make): void
    {
        [$body, $headers] = $make($this);
        $r = $this->t->http('POST', '/api/contact', $body, $headers);

        self::assertSame(401, $r->status);
        self::assertSame('bad_signature', $r->body['error']);
        self::assertSame(0, $this->t->count('rate_hits'));
    }

    public function testASignedRequestCannotBeReplayed(): void
    {
        [$body, $headers] = $this->signed($this->pluginPayload(), id: 'req_fixed_0001');

        self::assertSame(202, $this->t->http('POST', '/api/contact', $body, $headers)->status);
        $again = $this->t->http('POST', '/api/contact', $body, $headers);
        self::assertSame(401, $again->status);
        self::assertStringContainsString('already received', (string) $again->body['message']);
    }

    public function testSignedRequestReplayIsRefusedAtTheToleranceBoundary(): void
    {
        [$body, $headers] = $this->signed($this->pluginPayload(), $this->t->clock->now() + 300, id: 'req_boundary_0001');

        self::assertSame(202, $this->t->http('POST', '/api/contact', $body, $headers)->status);
        $this->t->clock->advance(600);
        $again = $this->t->http('POST', '/api/contact', $body, $headers);
        self::assertSame(401, $again->status, 'the timestamp is still at the tolerance edge but webhook-id must stay claimed');
        self::assertStringContainsString('already received', (string) $again->body['message']);
    }

    public function testOversizedSignedRequestIs413EvenWhenTheBodyWasTruncatedForBuffering(): void
    {
        $body = $this->json($this->pluginPayload(['pad' => str_repeat('x', 20000)]));
        $headers = ['Content-Type' => 'application/json'] + Signature::headers(TestApp::INBOUND_SECRET, 'req_oversized_0001', $this->t->clock->now(), $body);
        $truncated = substr($body, 0, $this->t->app->config->maxBodyBytes + 1);
        $request = new Request('POST', '/api/contact', $headers, $truncated, TestApp::IP);

        $r = $this->t->kernel()->handle($request);
        self::assertSame(413, $r->status);
        self::assertSame('payload_too_large', $r->body['error']);
        self::assertSame('size:payload_too_large', $r->traceString());
    }

    public function testSignedRequestsAreRefusedWhenNoSecretIsConfigured(): void
    {
        $open = new TestApp(['inbound_secret' => '']);
        try {
            [$body, $headers] = $this->signed($this->pluginPayload());
            self::assertSame(401, $open->http('POST', '/api/contact', $body, $headers)->status);
        } finally {
            $open->cleanup();
        }
    }

    public function testFormStampEndpointIssuesAUsableStamp(): void
    {
        $r = $this->t->http('GET', '/api/form-stamp');

        self::assertSame(200, $r->status);
        self::assertSame(3, $r->body['min_fill_seconds']);
        self::assertSame(FormStamp::TOO_FAST, FormStamp::check((string) $r->body['stamp'], TestApp::STAMP_KEY, $this->t->clock->now(), 3, 7200)[0]);
    }

    public function testFormStampEndpointWhenStampsAreOff(): void
    {
        $off = new TestApp(['require_form_stamp' => false]);
        try {
            self::assertNull($off->http('GET', '/api/form-stamp')->body['stamp']);
        } finally {
            $off->cleanup();
        }
    }

    public function testHealthShowsQueueOnlyWithTheOpsToken(): void
    {
        self::assertSame(['ok' => true, 'schema' => 2], $this->t->http('GET', '/api/health')->body);
        self::assertArrayNotHasKey('queue', $this->t->http('GET', '/api/health', '', ['Authorization' => 'Bearer wrong'])->body);

        $r = $this->t->http('GET', '/api/health', '', ['Authorization' => 'Bearer ops-token-not-secret-0123']);
        self::assertSame(0, $r->body['queue']['dead']);
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function proxies(): iterable
    {
        yield 'direct visitor, header ignored' => ['198.51.100.9', '1.1.1.1', '198.51.100.9'];
        yield 'trusted proxy, single hop' => ['203.0.113.5', '198.51.100.9', '198.51.100.9'];
        yield 'spoofed left-most entry ignored' => ['203.0.113.5', '1.1.1.1, 198.51.100.9', '198.51.100.9'];
        yield 'two proxy hops' => ['203.0.113.5', '198.51.100.9, 203.0.113.7', '198.51.100.9'];
        yield 'garbage left of the client' => ['203.0.113.5', 'not-an-ip, 198.51.100.9', '198.51.100.9'];
        yield 'garbage at the end' => ['203.0.113.5', '198.51.100.9, nonsense', '203.0.113.5'];
        yield 'all hops trusted' => ['203.0.113.5', '203.0.113.6', '203.0.113.6'];
        yield 'trusted proxy, no header' => ['203.0.113.5', null, '203.0.113.5'];
        yield 'v6 client through proxy' => ['203.0.113.5', '2001:db8::42', '2001:db8::42'];
    }

    #[DataProvider('proxies')]
    public function testClientIpBehindTrustedProxies(string $peer, ?string $xff, string $client): void
    {
        $t = new TestApp(['trusted_proxies' => ['203.0.113.0/24']]);
        try {
            $request = new \ContactGateway\Http\Request('POST', '/api/contact', $xff === null ? [] : ['X-Forwarded-For' => $xff], '', $peer);
            self::assertSame($client, $t->kernel()->clientIp($request));
        } finally {
            $t->cleanup();
        }
    }
}
