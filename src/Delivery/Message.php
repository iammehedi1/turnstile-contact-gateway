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
        // Defence in depth: validation already rejects CR/LF in single-line fields, but a
        // header value with a line break would let a visitor add Bcc: lines. Refuse it here too.
        foreach ([$id, $to, $from, $replyTo, $subject] as $value) {
            if (preg_match('/[\r\n\0]/', $value) === 1) {
                throw new \InvalidArgumentException('Header values must be a single line.');
            }
        }
    }

    /** RFC 5322 text. Non-ASCII header text is RFC 2047 encoded; the body is normalised to CRLF. */
    public function toRfc822(int $timestamp): string
    {
        $body = (string) preg_replace("/\r\n|\r|\n/", "\r\n", $this->body);

        return implode("\r\n", [
            'Message-ID: <' . $this->id . '@contact-gateway.invalid>',
            'Date: ' . gmdate('D, d M Y H:i:s +0000', $timestamp),
            'From: ' . $this->from,
            'To: ' . $this->to,
            'Reply-To: ' . $this->replyTo,
            'Subject: ' . self::encode($this->subject),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'Auto-Submitted: auto-generated',
            '',
            $body,
        ]) . "\r\n";
    }

    private static function encode(string $value): string
    {
        return preg_match('/[^\x20-\x7E]/', $value) === 1
            ? mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n", 9)
            : $value;
    }
}
