<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    private const VALID = [
        'name' => 'Ada Example',
        'email' => 'ada@example.com',
        'subject' => '',
        'message' => 'Hello there, this is long enough.',
        'token' => 'XXXX.DUMMY.TOKEN.XXXX',
    ];

    public function testValidInputPasses(): void
    {
        [$clean, $errors] = Validator::validate(self::VALID + ['idempotency_key' => 'abcdefghijklmnop']);

        self::assertSame([], $errors);
        self::assertSame('abcdefghijklmnop', $clean['idempotency_key']);
    }

    /** @return iterable<string, array{array<string,mixed>, string}> */
    public static function invalidInputs(): iterable
    {
        yield 'missing name' => [['name' => '  '], 'name'];
        yield 'long name' => [['name' => str_repeat('a', 101)], 'name'];
        yield 'header injection in name' => [['name' => "Ada\r\nBcc: x@example.com"], 'name'];
        yield 'bad email' => [['email' => 'not-an-email'], 'email'];
        yield 'long email' => [['email' => str_repeat('a', 250) . '@example.com'], 'email'];
        yield 'newline in subject' => [['subject' => "Hi\nthere"], 'subject'];
        yield 'short message' => [['message' => 'Hi'], 'message'];
        yield 'long message' => [['message' => str_repeat('a', 5001)], 'message'];
        yield 'array instead of text' => [['message' => ['x']], 'message'];
        yield 'long token' => [['token' => str_repeat('a', 2049)], 'token'];
        yield 'bad idempotency key' => [['idempotency_key' => 'short'], 'idempotency_key'];
        yield 'idempotency key with trailing newline' => [['idempotency_key' => "abcdefghijklmnop\n"], 'idempotency_key'];
    }

    /** @param array<string,mixed> $override */
    #[DataProvider('invalidInputs')]
    public function testInvalidInputIsReportedPerField(array $override, string $field): void
    {
        [, $errors] = Validator::validate($override + self::VALID);

        self::assertArrayHasKey($field, $errors);
    }

    public function testMultiLineMessageIsAllowed(): void
    {
        [, $errors] = Validator::validate(['message' => "Line one\r\nLine two is here."] + self::VALID);

        self::assertSame([], $errors);
    }
}
