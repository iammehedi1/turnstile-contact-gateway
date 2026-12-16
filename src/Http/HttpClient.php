<?php

declare(strict_types=1);

namespace ContactGateway\Http;

/** Outbound HTTP for webhooks. Implementations must not follow redirects. */
interface HttpClient
{
    /** @param array<string,string> $headers */
    public function post(string $url, array $headers, string $body): HttpResult;
}
