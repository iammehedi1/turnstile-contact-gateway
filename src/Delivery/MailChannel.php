<?php

declare(strict_types=1);

namespace ContactGateway\Delivery;

final class MailChannel implements Channel
{
    public function __construct(
        private readonly Transport $transport,
        private readonly string $to,
        private readonly string $from,
    ) {
    }

    public function deliver(Submission $submission, string $deliveryId, int $now): ?int
    {
        $subject = $submission->subject !== '' ? $submission->subject : 'New contact form message';
        $this->transport->send(new Message(
            $deliveryId,
            $this->to,
            $this->from,
            $submission->email,
            '[Contact] ' . $subject,
            "From: {$submission->name} <{$submission->email}>\nSubmission: {$submission->id}\n\n{$submission->message}\n",
        ), $now);

        return null;
    }
}
