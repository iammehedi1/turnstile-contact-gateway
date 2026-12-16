<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Security\FormStamp;
use ContactGateway\Tests\Support\TestApp;
use ContactGateway\Verification\FixtureVerifier;
use ContactGateway\Verification\VerificationResult;
use ContactGateway\Verification\Verifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GatewayTest extends TestCase
{
    /** @var list<TestApp> */
    private array $apps = [];

    protected function tearDown(): void
    {
        foreach ($this->apps as $app) {
            $app->cleanup();
        }
    }

    /** @param array<string,mixed> $config */
    private function app(array $config = [], ?Verifier $verifier = null): TestApp
    {
        return $this->apps[] = new TestApp($config, $verifier);
    }

    public function testValidSubmissionIsAcceptedAndQueuedThenDelivered(): void
    {
        $t = $this->app();
        $r = $t->submit($t->payload());

        self::assertSame(202, $r->status);
        self::assertSame('accepted', $r->body['status']);
        self::assertMatchesRegularExpression('/^sub_[0-9a-f]{24}$/', (string) $r->body['submission_id']);
        self::assertSame([['channel' => 'mail', 'status' => 'queued']], $r->body['deliveries']);
        self::assertSame('size:pass honeypot:pass stamp:pass validate:pass rate_limit:pass idempotency:pass token:pass siteverify:pass duplicate:pass enqueue:1 jobs', $r->traceString());
        self::assertCount(0, $t->sinkFiles(), 'the API only queues; the worker delivers');

        self::assertSame(['delivered' => 1, 'retry' => 0, 'dead' => 0], $t->app->worker->runOnce());
        self::assertCount(1, $t->sinkFiles());
        $mail = (string) file_get_contents($t->sinkFiles()[0]);
        self::assertStringContainsString('Reply-To: ada@example.com', $mail);
        self::assertStringContainsString('Subject: [Contact] Project enquiry', $mail);
        self::assertStringContainsString('Hello, I would like to talk about a project.', $mail);
    }

    public function testStoredPayloadNeverContainsTheToken(): void
    {
        $t = $this->app();
        $t->submit($t->payload(['token' => 'secret-looking-token']));

        $payload = (string) $t->app->pdo->query('SELECT payload FROM submissions')->fetchColumn();
        self::assertStringNotContainsString('secret-looking-token', $payload);
        self::assertStringNotContainsString('form_stamp', $payload);
    }

    public function testHoneypotGetsAFakeSuccessAndNothingHappens(): void
    {
        $verifier = new FixtureVerifier();
        $t = $this->app(verifier: $verifier);
        $r = $t->submit($t->payload(['website' => 'http://spam.example']));

        self::assertSame(202, $r->status);
        self::assertSame('accepted', $r->body['status']);
        self::assertSame(array_keys($t->submit($t->payload())->body), array_keys($r->body), 'same shape as a real success');
        self::assertSame('size:pass honeypot:trap', $r->traceString());
        self::assertCount(1, $verifier->calls, 'only the real submission reached siteverify');
        self::assertSame(1, $t->count('submissions'));
    }

    /** @return iterable<string, array{0: callable(int): string, 1: int, 2: string}> */
    public static function stamps(): iterable
    {
        yield 'missing' => [static fn (int $now): string => '', 400, 'form_invalid'];
        yield 'forged signature' => [static fn (int $now): string => 'v1.' . ($now - 60) . '.' . str_repeat('A', 43), 400, 'form_invalid'];
        yield 'other key' => [static fn (int $now): string => FormStamp::issue('a-different-key-0123456789', $now - 60), 400, 'form_invalid'];
        yield 'submitted at once' => [static fn (int $now): string => FormStamp::issue(TestApp::STAMP_KEY, $now), 400, 'form_too_fast'];
        yield 'one second short' => [static fn (int $now): string => FormStamp::issue(TestApp::STAMP_KEY, $now - 2), 400, 'form_too_fast'];
        yield 'exactly the minimum' => [static fn (int $now): string => FormStamp::issue(TestApp::STAMP_KEY, $now - 3), 202, ''];
        yield 'two hours old' => [static fn (int $now): string => FormStamp::issue(TestApp::STAMP_KEY, $now - 7200), 202, ''];
        yield 'expired' => [static fn (int $now): string => FormStamp::issue(TestApp::STAMP_KEY, $now - 7201), 400, 'form_expired'];
        yield 'far future' => [static fn (int $now): string => FormStamp::issue(TestApp::STAMP_KEY, $now + 600), 400, 'form_invalid'];
        yield 'trailing newline' => [static fn (int $now): string => FormStamp::issue(TestApp::STAMP_KEY, $now - 60) . "\n", 400, 'form_invalid'];
    }

    /** @param callable(int): string $stamp */
    #[DataProvider('stamps')]
    public function testFormStampEnforcesMinimumFillTimeAndMaximumAge(callable $stamp, int $status, string $error): void
    {
        $t = $this->app();
        $r = $t->submit($t->payload(['form_stamp' => $stamp($t->clock->now())]));

        self::assertSame($status, $r->status);
        if ($error !== '') {
            self::assertSame($error, $r->body['error']);
            self::assertSame(0, $t->count('rate_hits'), 'stamp failures do not spend rate-limit quota');
        }
    }

    public function testTooFastTellsTheClientHowLongToWait(): void
    {
        $t = $this->app();
        $r = $t->submit($t->payload(['form_stamp' => FormStamp::issue(TestApp::STAMP_KEY, $t->clock->now() - 1)]));

        self::assertSame(2, $r->body['retry_after']);
        self::assertSame('2', $r->headers['Retry-After']);
    }

    public function testStampCanBeSwitchedOff(): void
    {
        $t = $this->app(['require_form_stamp' => false]);

        self::assertSame(202, $t->submit($t->payload(['form_stamp' => '']))->status);
    }

    public function testValidationFailureCostsNoQuotaAndNoToken(): void
    {
        $verifier = new FixtureVerifier();
        $t = $this->app(verifier: $verifier);
        $r = $t->submit($t->payload(['email' => 'nope', 'message' => 'hi']));

        self::assertSame(422, $r->status);
        self::assertArrayHasKey('email', $r->body['fields']);
        self::assertArrayHasKey('message', $r->body['fields']);
        self::assertSame(0, $t->count('rate_hits'));
        self::assertSame(0, $t->count('used_tokens'));
        self::assertSame([], $verifier->calls);
    }

    public function testRejectedTokenStoresNothing(): void
    {
        $t = $this->app(verifier: new FixtureVerifier(FixtureVerifier::FAIL_SECRET));
        $r = $t->submit($t->payload());

        self::assertSame(403, $r->status);
        self::assertSame('verification_failed', $r->body['error']);
        self::assertStringEndsWith('siteverify:invalid-input-response', $r->traceString());
        self::assertSame(0, $t->count('submissions'));
        self::assertSame(0, $t->count('jobs'));
    }

    public function testUnreachableVerifierIs503WithRetryAfter(): void
    {
        $down = new class () implements Verifier {
            public function verify(string $token, ?string $remoteIp = null, ?string $idempotencyKey = null): VerificationResult
            {
                return new VerificationResult(false, ['verifier-unavailable']);
            }
        };
        $t = $this->app(verifier: $down);
        $r = $t->submit($t->payload());

        self::assertSame(503, $r->status);
        self::assertSame('verification_unavailable', $r->body['error']);
        self::assertSame('30', $r->headers['Retry-After']);
        self::assertSame(0, $t->count('submissions'));
    }

    public function testSpentTokenFromCloudflareIsTokenReused(): void
    {
        $t = $this->app(verifier: new FixtureVerifier(FixtureVerifier::SPENT_SECRET));

        self::assertSame('token_reused', $t->submit($t->payload())->body['error']);
    }

    public function testReusedTokenIsRefusedWithoutAskingCloudflareAndSurvivesRestart(): void
    {
        $verifier = new FixtureVerifier();
        $t = $this->app(verifier: $verifier);
        self::assertSame(202, $t->submit($t->payload(['token' => 'same']))->status);

        $again = $t->submit($t->payload(['token' => 'same', 'message' => 'A different message body here.']));
        self::assertSame(409, $again->status);
        self::assertSame('token_reused', $again->body['error']);
        self::assertCount(1, $verifier->calls);

        // Fresh App on the same database file: protection lives in SQLite, not memory.
        $restarted = $this->apps[] = new TestApp(dir: $t->dir);
        self::assertSame('token_reused', $restarted->submit($restarted->payload(['token' => 'same', 'message' => 'After a restart, same token.']))->body['error']);
    }

    public function testIdenticalContentIsADuplicateUntilTheWindowPasses(): void
    {
        $t = $this->app(['duplicate_window' => 3600, 'email_limit' => 10]);
        self::assertSame(202, $t->submit($t->payload())->status);

        $dup = $t->submit($t->payload(['email' => 'ADA@example.com']));
        self::assertSame(409, $dup->status);
        self::assertSame('content_duplicate', $dup->body['error'], 'email case does not make it new');

        $t->clock->advance(3601);
        self::assertSame(202, $t->submit($t->payload())->status);
    }

    public function testIpLimitIsASlidingWindowNotAFixedOne(): void
    {
        $t = $this->app(['ip_limit' => 2, 'ip_window' => 60, 'email_limit' => 100]);
        $send = fn (int $n) => $t->submit($t->payload(['message' => "Message number $n for the limiter."]));

        self::assertSame(202, $send(1)->status);            // t=0
        $t->clock->advance(10);
        self::assertSame(202, $send(2)->status);            // t=10
        $blocked = $send(3);
        self::assertSame(429, $blocked->status);
        self::assertSame('ip', $blocked->body['limit']);
        self::assertSame(50, $blocked->body['retry_after']); // hit at t=0 leaves at t=60

        self::assertSame(202, $t->submit($t->payload(['message' => 'Another visitor entirely.']), '198.51.100.7')->status);

        $t->clock->advance(50);                             // t=60
        self::assertSame(202, $send(4)->status);
        $t->clock->advance(5);                              // t=65: hits at 10 and 60 are both inside
        $edge = $send(5);
        self::assertSame(429, $edge->status, 'a fixed window that reset at t=60 would allow this');
        self::assertSame(5, $edge->body['retry_after']);
    }

    public function testEmailLimitSpansIpsAndPlusTags(): void
    {
        $t = $this->app(['email_limit' => 2, 'email_window' => 3600, 'ip_limit' => 100]);

        self::assertSame(202, $t->submit($t->payload(['email' => 'ada@example.com', 'message' => 'First from this mailbox.']), '192.0.2.1')->status);
        self::assertSame(202, $t->submit($t->payload(['email' => 'Ada+work@Example.com', 'message' => 'Second from this mailbox.']), '192.0.2.2')->status);
        $r = $t->submit($t->payload(['email' => 'ada+other@example.com', 'message' => 'Third from this mailbox.']), '192.0.2.3');

        self::assertSame(429, $r->status);
        self::assertSame('email', $r->body['limit']);
        self::assertSame(202, $t->submit($t->payload(['email' => 'grace@example.com', 'message' => 'Different mailbox.']), '192.0.2.3')->status);
    }

    public function testABlockedRuleDoesNotSpendTheOtherRulesQuota(): void
    {
        $t = $this->app(['email_limit' => 1, 'ip_limit' => 2]);
        $t->submit($t->payload(['message' => 'First message, uses both.']));
        self::assertSame(429, $t->submit($t->payload(['message' => 'Blocked by the email rule.']))->status);

        // The IP has used 1 of 2: the blocked request above recorded nothing.
        self::assertSame(202, $t->submit($t->payload(['email' => 'grace@example.com', 'message' => 'Other mailbox, same IP.']))->status);
    }

    public function testOnlyHmacHashesAreStored(): void
    {
        $t = $this->app();
        $t->submit($t->payload(['token' => 'token-visible-value']));

        $dump = json_encode([
            $t->app->pdo->query('SELECT * FROM rate_hits')->fetchAll(),
            $t->app->pdo->query('SELECT * FROM used_tokens')->fetchAll(),
        ]);
        self::assertStringNotContainsString(TestApp::IP, (string) $dump);
        self::assertStringNotContainsString('ada@example.com', (string) $dump);
        self::assertStringNotContainsString('token-visible-value', (string) $dump);
    }

    public function testIdempotentRetryReplaysTheStoredResponseWithoutSideEffects(): void
    {
        $verifier = new FixtureVerifier();
        $t = $this->app(verifier: $verifier);
        $payload = $t->payload(['idempotency_key' => 'client-key-0123456789']);
        $first = $t->submit($payload);

        // Network dropped the 202; the browser retries the very same request, same token included.
        $retry = $t->submit($payload);

        self::assertSame(202, $retry->status);
        self::assertSame($first->body, $retry->body);
        self::assertSame('true', $retry->headers['Idempotent-Replayed']);
        self::assertStringEndsWith('idempotency:replay', $retry->traceString());
        self::assertCount(1, $verifier->calls, 'a replay does not spend or re-check the token');
        self::assertSame(1, $t->count('jobs'));
    }

    public function testIdempotencyKeyForDifferentContentIs422(): void
    {
        $t = $this->app();
        $t->submit($t->payload(['idempotency_key' => 'client-key-0123456789']));
        $r = $t->submit($t->payload(['idempotency_key' => 'client-key-0123456789', 'message' => 'Changed body, same key.']));

        self::assertSame(422, $r->status);
        self::assertSame('idempotency_key_reused', $r->body['error']);
    }

    public function testIdempotencyKeyHeaderWinsAndMayBeQuoted(): void
    {
        $t = $this->app();
        $r = $t->submit($t->payload(['idempotency_key' => 'body-key-0123456789']), key: '"8e03978e-40d5-43e8-bc93-6894a57f9324"');

        self::assertSame('8e03978e-40d5-43e8-bc93-6894a57f9324', $r->body['idempotency_key']);
    }

    public function testOversizedPayloadIsRejectedBeforeAnythingElse(): void
    {
        $verifier = new FixtureVerifier();
        $t = $this->app(verifier: $verifier);
        $r = $t->app->gateway->submit($t->payload(), TestApp::IP, 16385);

        self::assertSame(413, $r->status);
        self::assertSame('size:payload_too_large', $r->traceString());
        self::assertSame(0, $t->count('rate_hits'));
    }

    public function testEveryChannelGetsItsOwnJob(): void
    {
        $t = $this->app(['channels' => [
            ['type' => 'mail', 'name' => 'mail'],
            ['type' => 'webhook', 'name' => 'crm', 'url' => 'https://hooks.example.com/in', 'secret' => 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'],
            ['type' => 'webhook', 'name' => 'slack', 'url' => 'https://hooks.slack.com/services/T0/B0/X', 'format' => 'slack'],
        ]]);
        $r = $t->submit($t->payload());

        self::assertSame(['mail', 'crm', 'slack'], array_column($r->body['deliveries'], 'channel'));
        self::assertSame(3, $t->count('jobs', "status = 'queued'"));
    }

    /** @return iterable<string, array{string, string}> */
    public static function mailboxes(): iterable
    {
        yield 'lower-cased' => ['Ada@Example.COM', 'ada@example.com'];
        yield 'plus tag dropped' => ['ada+news@example.com', 'ada@example.com'];
        yield 'leading plus kept' => ['+ada@example.com', '+ada@example.com'];
        yield 'no at sign' => ['ada', 'ada'];
    }

    #[DataProvider('mailboxes')]
    public function testEmailBucket(string $in, string $out): void
    {
        self::assertSame($out, \ContactGateway\Gateway::emailBucket($in));
    }
}
