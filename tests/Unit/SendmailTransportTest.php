<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Delivery\DeliveryFailed;
use ContactGateway\Delivery\Message;
use ContactGateway\Delivery\SendmailTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;

/** Runs the real proc_open path against a stand-in sendmail script. */
#[RequiresOperatingSystem('Linux|Darwin')]
final class SendmailTransportTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tcg-sm-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', (array) glob($this->dir . '/*'));
        rmdir($this->dir);
    }

    private function fake(int $exit): string
    {
        $path = $this->dir . '/sendmail';
        file_put_contents($path, "#!/bin/sh\nprintf '%s\\n' \"\$*\" > {$this->dir}/argv\ncat > {$this->dir}/stdin\necho 'fake sendmail says no' >&2\nexit $exit\n");
        chmod($path, 0700);

        return $path;
    }

    private function message(): Message
    {
        return new Message('msg_1', 'inbox@example.com', 'gateway@example.com', 'ada@example.com', '[Contact] Hi', "Body line\n.\nafter a lone dot");
    }

    public function testPipesTheMessageWithSafeArguments(): void
    {
        (new SendmailTransport($this->fake(0)))->send($this->message(), 0);

        self::assertSame("-t -i\n", file_get_contents($this->dir . '/argv'));
        self::assertStringContainsString("To: inbox@example.com\r\n", (string) file_get_contents($this->dir . '/stdin'));
        self::assertStringContainsString("\r\n.\r\nafter a lone dot", (string) file_get_contents($this->dir . '/stdin'));
    }

    /** @return iterable<string, array{int, bool}> */
    public static function exits(): iterable
    {
        yield 'EX_TEMPFAIL 75 retries' => [75, false];
        yield 'EX_UNAVAILABLE 69 retries' => [69, false];
        yield 'generic 1 retries' => [1, false];
        yield 'EX_NOUSER 67 is permanent' => [67, true];
        yield 'EX_CONFIG 78 is permanent' => [78, true];
    }

    #[DataProvider('exits')]
    public function testExitCodesAreClassified(int $exit, bool $permanent): void
    {
        try {
            (new SendmailTransport($this->fake($exit)))->send($this->message(), 0);
            self::fail('expected DeliveryFailed');
        } catch (DeliveryFailed $e) {
            self::assertSame($permanent, $e->permanent);
            self::assertStringContainsString("exited $exit: fake sendmail says no", $e->getMessage());
        }
    }

    public function testMissingBinaryIsPermanent(): void
    {
        $this->expectExceptionObject(new DeliveryFailed('sendmail binary /nonexistent/sendmail is not executable.', permanent: true));
        (new SendmailTransport('/nonexistent/sendmail'))->send($this->message(), 0);
    }
}
