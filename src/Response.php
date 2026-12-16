<?php

declare(strict_types=1);

namespace ContactGateway;

final class Response
{
    /**
     * @param array<string,mixed> $body
     * @param array<string,string> $headers
     * @param list<array{0:string, 1:string}> $trace pipeline stages; logged, never sent to the client
     */
    public function __construct(
        public readonly int $status,
        public readonly array $body,
        public readonly array $headers = [],
        public readonly array $trace = [],
    ) {
    }

    /** @param array<string,string> $headers */
    public function withHeaders(array $headers): self
    {
        return new self($this->status, $this->body, $headers + $this->headers, $this->trace);
    }

    /** Compact form for logs and test vectors: "size:pass honeypot:pass ... enqueue:2 jobs". */
    public function traceString(): string
    {
        return implode(' ', array_map(static fn (array $s): string => $s[0] . ':' . $s[1], $this->trace));
    }
}
