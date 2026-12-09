<?php

declare(strict_types=1);

namespace ContactGateway\Delivery;

final class Message
{
    public function __construct(
        public readonly string $id,
        public readonly string $to,
        public readonly string $from,
        public readonly string $replyTo,
        public readonly string $subject,
        public readonly string $body,
    ) {
    }

    /** RFC 5322-style text. Header values are single-line by validation. */
    public function toRfc822(int $timestamp): string
    {
        return implode("\r\n", [
            'Message-ID: <' . $this->id . '@contact-gateway.invalid>',
            'Date: ' . gmdate('D, d M Y H:i:s +0000', $timestamp),
            'From: ' . $this->from,
            'To: ' . $this->to,
            'Reply-To: ' . $this->replyTo,
            'Subject: ' . $this->subject,
            'Content-Type: text/plain; charset=UTF-8',
            '',
            $this->body,
        ]) . "\r\n";
    }
}
