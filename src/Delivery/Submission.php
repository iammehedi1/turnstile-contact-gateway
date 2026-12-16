<?php

declare(strict_types=1);

namespace ContactGateway\Delivery;

/** What a channel delivers: the accepted, validated submission. */
final class Submission
{
    public function __construct(
        public readonly string $id,
        public readonly int $createdAt,
        public readonly string $name,
        public readonly string $email,
        public readonly string $subject,
        public readonly string $message,
    ) {
    }

    /** @param array<string,mixed> $fields */
    public static function fromStored(string $id, int $createdAt, array $fields): self
    {
        $get = static fn (string $k): string => is_string($fields[$k] ?? null) ? $fields[$k] : '';

        return new self($id, $createdAt, $get('name'), $get('email'), $get('subject'), $get('message'));
    }
}
