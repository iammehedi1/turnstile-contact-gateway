<?php

declare(strict_types=1);

namespace ContactGateway\Delivery;

/**
 * Pipes the message to a sendmail-compatible binary (Postfix, Exim, msmtp, OpenSMTPD).
 * argv is passed as an array, so no shell parses it; -i stops a lone "." ending the body;
 * -t reads recipients from the (already validated, single-line) headers.
 */
final class SendmailTransport implements Transport
{
    public function __construct(private readonly string $binary = '/usr/sbin/sendmail', private readonly int $timeout = 20)
    {
    }

    public function send(Message $message, int $now): void
    {
        if (!is_executable($this->binary)) {
            throw new DeliveryFailed("sendmail binary {$this->binary} is not executable.", permanent: true);
        }
        $process = proc_open([$this->binary, '-t', '-i'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new DeliveryFailed('Could not start sendmail.');
        }
        fwrite($pipes[0], $message->toRfc822($now));
        fclose($pipes[0]);
        $deadline = microtime(true) + $this->timeout;
        stream_set_blocking($pipes[2], false);
        $stderr = '';
        $status = proc_get_status($process);
        while ($status['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                proc_close($process);
                throw new DeliveryFailed('sendmail timed out.');
            }
            $stderr .= (string) stream_get_contents($pipes[2]);
            usleep(20_000);
            $status = proc_get_status($process);
        }
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        if ($status['exitcode'] !== 0) {
            // sysexits.h: usage, data, unknown user/host and config errors will not fix themselves.
            // Everything else (75 EX_TEMPFAIL, 69 EX_UNAVAILABLE, crashes) is retried.
            throw new DeliveryFailed(
                'sendmail exited ' . $status['exitcode'] . ': ' . substr(trim($stderr), 0, 200),
                permanent: in_array($status['exitcode'], [64, 65, 67, 68, 78], true),
            );
        }
    }
}
