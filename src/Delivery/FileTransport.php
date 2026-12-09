<?php

declare(strict_types=1);

namespace ContactGateway\Delivery;

/** Local mail sink: writes each message as an .eml file. Never sends real email. */
final class FileTransport implements Transport
{
    public function __construct(private readonly string $directory)
    {
    }

    public function send(Message $message): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new DeliveryFailed('Mail sink directory is not writable.');
        }
        $path = $this->directory . '/' . $message->id . '.eml';
        // 'x' mode refuses to overwrite, so the same message can never land twice.
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new DeliveryFailed('Mail sink refused the message.');
        }
        fwrite($handle, $message->toRfc822(time()));
        fclose($handle);
    }
}
