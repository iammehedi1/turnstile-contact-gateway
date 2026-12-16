<?php

declare(strict_types=1);

namespace ContactGateway\Http;

final class Request
{
    /** @var array<string,string> lower-case header names */
    public readonly array $headers;

    /** @param array<string,string> $headers */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        array $headers,
        public readonly string $body,
        public readonly string $remoteAddr,
    ) {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** Builds a Request from PHP's superglobals, reading at most $maxBody + 1 bytes of the body. */
    public static function fromGlobals(int $maxBody): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($value) && str_starts_with((string) $key, 'HTTP_')) {
                $headers[str_replace('_', '-', substr((string) $key, 5))] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        $method = is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
        // Never buffer an oversized body whole: one byte past the limit is enough to answer 413.
        $body = $method === 'POST' ? (string) file_get_contents('php://input', false, null, 0, max(0, $maxBody) + 1) : '';

        $path = parse_url($uri, PHP_URL_PATH);

        return new self($method, is_string($path) && $path !== '' ? $path : '/', $headers, $body, is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '');
    }
}
