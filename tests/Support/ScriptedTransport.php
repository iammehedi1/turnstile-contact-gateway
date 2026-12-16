<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Support;

use ContactGateway\Delivery\DeliveryFailed;
use ContactGateway\Delivery\Message;
use ContactGateway\Delivery\Transport;

/** Mail transport that succeeds or fails per call from a script ("ok"/"fail"); the last answer repeats. */
final class ScriptedTransport implements Transport
{
    /** @var list<string> */
    public array $script = ['ok'];
    /** @var list<Message> */
    public array $sent = [];

    public function send(Message $message, int $now): void
    {
        $answer = count($this->script) > 1 ? array_shift($this->script) : $this->script[0];
        if ($answer !== 'ok') {
            throw new DeliveryFailed('Simulated downstream failure.');
        }
        $this->sent[] = $message;
    }
}
