<?php

declare(strict_types=1);

namespace ContactGateway;

/** Ordered record of the pipeline stages a request passed and where it stopped. */
final class Trace
{
    /** @var list<array{0:string, 1:string}> */
    private array $stages = [];

    public function pass(string $stage): void
    {
        $this->stages[] = [$stage, 'pass'];
    }

    /** Ends the trace at $stage. The outcome defaults to the response's error code, or "pass". */
    public function stop(string $stage, Response $response, ?string $outcome = null): Response
    {
        $error = $response->body['error'] ?? null;
        $this->stages[] = [$stage, $outcome ?? (is_string($error) ? $error : 'pass')];

        return new Response($response->status, $response->body, $response->headers, $this->stages);
    }
}
