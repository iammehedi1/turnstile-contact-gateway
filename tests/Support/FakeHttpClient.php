<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Support;

use ContactGateway\Http\HttpClient;
use ContactGateway\Http\HttpResult;

/** Scripted HTTP: answers from a queue (last answer repeats) and records every request. */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{url:string, headers:array<string,string>, body:string}> */
    public array $requests = [];

    /** @param list<HttpResult> $answers */
    public function __construct(private array $answers = [])
    {
    }

    /** Replaces the scripted answers. */
    public function answer(HttpResult ...$answers): self
    {
        $this->answers = array_values($answers);

        return $this;
    }

    /** Appends to the scripted answers. */
    public function then(HttpResult ...$answers): self
    {
        $this->answers = array_values([...$this->answers, ...$answers]);

        return $this;
    }

    public function post(string $url, array $headers, string $body): HttpResult
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];

        return count($this->answers) > 1 ? array_shift($this->answers) : ($this->answers[0] ?? new HttpResult(200));
    }
}
