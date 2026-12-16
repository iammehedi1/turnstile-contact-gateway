<?php

declare(strict_types=1);

namespace ContactGateway\Delivery;

/** Local mail sink: writes each message as an .eml file. Never sends real email. */
final class FileTransport implements Transport
{
    public function __construct(private readonly string $directory)
    {
    }

    public function send(Message $message, int $now): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new DeliveryFailed('Mail sink directory is not writable.');
        }
        $path = $this->directory . '/' . $message->id . '.eml';
        if (is_file($path)) {
            return; // already delivered by an earlier attempt whose bookkeeping was lost: at-least-once, not twice
        }
        // Write to a temp name and rename, so a crash never leaves a half-written .eml behind.
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $message->toRfc822($now)) === false || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new DeliveryFailed('Mail sink refused the message.');
        }
    }
}
