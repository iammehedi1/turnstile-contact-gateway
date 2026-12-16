<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private const BASE = ['hash_key' => 'k-0123456789abcdef', 'database' => ':memory:', 'form_stamp_key' => 's-0123456789abcdef'];

    public function testTheCommittedExampleIsValid(): void
    {
        /** @var array<string,mixed> $raw */
        $raw = require dirname(__DIR__, 2) . '/config.example.php';

        self::assertSame(['mail'], Config::fromArray($raw)->channelNames());
    }

    /** @return iterable<string, array{array<string,mixed>, string}> */
    public static function invalid(): iterable
    {
        yield 'typo in a key' => [['rate_limt_max' => 5], 'Unknown config keys: rate_limt_max'];
        yield 'short hash key' => [['hash_key' => 'short'], 'hash_key'];
        yield 'short stamp key' => [['form_stamp_key' => 'short'], 'form_stamp_key'];
        yield 'short inbound secret' => [['inbound_secret' => 'short'], 'inbound_secret'];
        yield 'whsec inbound secret' => [['inbound_secret' => 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'], 'plain shared string'];
        yield 'unknown verifier' => [['verifier' => 'none'], 'verifier'];
        yield 'unknown transport' => [['mail_transport' => 'smtp'], 'mail_transport'];
        yield 'cap below base' => [['backoff_base' => 60, 'backoff_cap' => 30], 'Queue settings'];
        yield 'wrong type' => [['ip_limit' => 'five'], 'wrong type'];
        yield 'duplicate channel' => [['channels' => [['type' => 'mail', 'name' => 'a'], ['type' => 'mail', 'name' => 'a']]], 'used twice'];
        yield 'bad channel name' => [['channels' => [['type' => 'mail', 'name' => 'Bad Name']]], 'must match'];
        yield 'channel name with trailing newline' => [['channels' => [['type' => 'mail', 'name' => "mail\n"]]], 'must match'];
        yield 'webhook without url' => [['channels' => [['type' => 'webhook', 'name' => 'w', 'secret' => str_repeat('s', 24)]]], 'needs a url'];
        yield 'json webhook without secret' => [['channels' => [['type' => 'webhook', 'name' => 'w', 'url' => 'https://example.com']]], 'needs a secret'];
        yield 'malformed whsec secret' => [['channels' => [['type' => 'webhook', 'name' => 'w', 'url' => 'https://example.com', 'secret' => 'whsec_!!!not-base64-at-all!!!']]], 'not valid base64'];
        yield 'unknown channel type' => [['channels' => [['type' => 'sms', 'name' => 'w']]], 'not supported'];
        yield 'mail_from header injection' => [['mail_from' => "Gateway <gateway@example.com>\r\nBcc: list@example.com"], 'single-line'];
        yield 'mail_to header injection' => [['mail_to' => "inbox@example.com\r\nBcc: list@example.com"], 'single-line'];
    }

    /** @param array<string,mixed> $override */
    #[DataProvider('invalid')]
    public function testInvalidConfigFailsAtStartup(array $override, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Config::fromArray($override + self::BASE);
    }

    public function testSlackWebhookNeedsNoSecret(): void
    {
        $c = Config::fromArray(['channels' => [['type' => 'webhook', 'name' => 'slack', 'url' => 'https://hooks.slack.com/x', 'format' => 'slack']]] + self::BASE);

        self::assertSame(['slack'], $c->channelNames());
    }
}
