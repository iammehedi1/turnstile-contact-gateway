<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Delivery\Message;
use ContactGateway\Http\HttpResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessageTest extends TestCase
{
    /** @return iterable<string, array{array<int,string>}> */
    public static function injections(): iterable
    {
        yield 'CRLF in reply-to' => [[3 => "ada@example.com\r\nBcc: list@example.com"]];
        yield 'LF in subject' => [[4 => "Hi\nBcc: list@example.com"]];
        yield 'NUL in from' => [[2 => "Gateway\0<x@example.com>"]];
    }

    /** @param array<int,string> $override */
    #[DataProvider('injections')]
    public function testHeaderInjectionIsRefusedEvenIfValidationWasBypassed(array $override): void
    {
        $args = $override + ['id', 'to@example.com', 'from@example.com', 'ada@example.com', 'Subject', 'Body'];
        ksort($args);

        $this->expectException(\InvalidArgumentException::class);
        new Message(...array_values($args));
    }

    public function testNonAsciiSubjectIsEncodedAndBodyLinesAreCrlf(): void
    {
        $mail = (new Message('msg_1', 'to@example.com', 'from@example.com', 'ada@example.com', '[Contact] Grüße aus Köln', "one\ntwo\rthree"))->toRfc822(0);

        self::assertMatchesRegularExpression('/^Subject: \[Contact\] =\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?=/m', $mail);
        self::assertStringContainsString("one\r\ntwo\r\nthree\r\n", $mail);
        self::assertStringContainsString("Auto-Submitted: auto-generated\r\n", $mail);
        self::assertStringNotContainsString("\n\n", str_replace("\r\n", '', $mail));
    }

    /** @return iterable<string, array{?string, ?int}> */
    public static function retryAfter(): iterable
    {
        yield 'seconds' => ['120', 120];
        yield 'padded' => [' 30 ', 30];
        yield 'http date' => ['Thu, 01 Jan 1970 00:10:00 GMT', 600];
        yield 'date in the past' => ['Thu, 01 Jan 1970 00:00:00 GMT', 0];
        yield 'wrong weekday' => ['Mon, 01 Jan 1970 00:10:00 GMT', null];
        yield 'invalid calendar date' => ['Thu, 32 Jan 1970 00:10:00 GMT', null];
        yield 'garbage' => ['soon', null];
        yield 'negative' => ['-5', null];
        yield 'relative words' => ['tomorrow', null];
        yield 'empty' => ['', null];
        yield 'missing' => [null, null];
    }

    #[DataProvider('retryAfter')]
    public function testRetryAfterParsing(?string $value, ?int $seconds): void
    {
        self::assertSame($seconds, HttpResult::parseRetryAfter($value, 0));
    }
}
