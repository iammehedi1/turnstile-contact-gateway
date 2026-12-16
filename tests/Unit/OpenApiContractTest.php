<?php

declare(strict_types=1);

namespace ContactGateway\Tests\Unit;

use ContactGateway\Response;
use ContactGateway\Security\Signature;
use ContactGateway\Tests\Support\TestApp;
use ContactGateway\Verification\FixtureVerifier;
use ContactGateway\Verification\VerificationResult;
use ContactGateway\Verification\Verifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * openapi.yaml and the code must agree, in both directions:
 *  - every response the kernel produces in the scenarios below has a documented status,
 *    its "error" code is in that status's documented enum, and required properties are present;
 *  - every documented error code for POST /api/contact is produced by at least one scenario.
 */
final class OpenApiContractTest extends TestCase
{
    /** @var array<string,mixed> */
    private static array $spec;

    public static function setUpBeforeClass(): void
    {
        /** @var array<string,mixed> $spec */
        $spec = Yaml::parseFile(dirname(__DIR__, 2) . '/openapi.yaml');
        self::$spec = $spec;
    }

    public function testSpecAndKernelAgree(): void
    {
        $seen = [];
        foreach ($this->scenarios() as $name => [$method, $path, $response]) {
            $op = self::$spec['paths'][$path][strtolower($method)] ?? null;
            self::assertIsArray($op, "$name: $method $path is not documented");
            $documented = $op['responses'][(string) $response->status] ?? null;
            self::assertIsArray($documented, "$name: status {$response->status} is not documented for $method $path");
            $schema = $this->schemaOf($documented);
            if ($schema === null) {
                continue;
            }
            [$required, $enum] = $this->flatten($schema);
            foreach ($required as $property) {
                self::assertArrayHasKey($property, $response->body, "$name: required property '$property' missing");
            }
            if (isset($response->body['error'])) {
                self::assertContains($response->body['error'], $enum, "$name: error '{$response->body['error']}' not in the documented enum for {$response->status}");
                $seen[$response->body['error']] = true;
            }
        }

        // Reverse direction: no documented error code for the contact endpoint is dead documentation.
        $documentedErrors = [];
        foreach (self::$spec['paths']['/api/contact']['post']['responses'] as $status => $res) {
            $schema = $this->schemaOf($res);
            // YAML parses status keys as integers. 500 is excluded: only a real crash produces it.
            if ($schema !== null && (string) $status !== '500') {
                $documentedErrors = [...$documentedErrors, ...$this->flatten($schema)[1]];
            }
        }
        self::assertSame([], array_values(array_diff($documentedErrors, array_keys($seen))), 'documented but never produced');
    }

    /** @return iterable<string, array{string, string, Response}> */
    private function scenarios(): iterable
    {
        $json = ['Content-Type' => 'application/json'];
        $t = new TestApp(['allowed_origins' => ['https://www.example.com'], 'ops_token' => 'ops-token-0123456789', 'email_limit' => 50]);
        try {
            $post = fn (array $p, array $h = []): Response => $t->http('POST', '/api/contact', (string) json_encode($p), $h + $json);
            yield 'accepted' => ['POST', '/api/contact', $post($t->payload(['idempotency_key' => 'contract-key-0123456789']))];
            yield 'replayed' => ['POST', '/api/contact', $post($t->payload(['idempotency_key' => 'contract-key-0123456789', 'token' => 'token-1']))];
            yield 'key reused' => ['POST', '/api/contact', $post($t->payload(['idempotency_key' => 'contract-key-0123456789', 'message' => 'A different message here.']))];
            yield 'honeypot' => ['POST', '/api/contact', $post($t->payload(['website' => 'x', 'message' => 'Honeypot message here.']))];
            yield 'bad json' => ['POST', '/api/contact', $t->http('POST', '/api/contact', '{', $json)];
            yield 'no stamp' => ['POST', '/api/contact', $post($t->payload(['form_stamp' => '']))];
            yield 'too fast' => ['POST', '/api/contact', $post($t->payload(['form_stamp' => \ContactGateway\Security\FormStamp::issue(TestApp::STAMP_KEY, $t->clock->now())]))];
            yield 'expired' => ['POST', '/api/contact', $post($t->payload(['form_stamp' => \ContactGateway\Security\FormStamp::issue(TestApp::STAMP_KEY, $t->clock->now() - 99999)]))];
            $body = (string) json_encode($t->payload());
            yield 'bad signature' => ['POST', '/api/contact', $t->http('POST', '/api/contact', $body, $json + Signature::headers('wrong-secret-0123456789abcdef', 'id1', $t->clock->now(), $body))];
            yield 'foreign origin' => ['POST', '/api/contact', $post($t->payload(), ['Origin' => 'https://evil.example'])];
            yield 'token reused' => ['POST', '/api/contact', $post($t->payload(['token' => 'token-1', 'message' => 'Token used a second time.']))];
            yield 'content duplicate' => ['POST', '/api/contact', $post($t->payload())];
            yield 'too large' => ['POST', '/api/contact', $post($t->payload(['message' => str_repeat('a', 17000)]))];
            yield 'wrong type' => ['POST', '/api/contact', $t->http('POST', '/api/contact', 'x', ['Content-Type' => 'text/plain'])];
            yield 'validation' => ['POST', '/api/contact', $post($t->payload(['email' => 'nope']))];
            yield 'preflight' => ['OPTIONS', '/api/contact', $t->http('OPTIONS', '/api/contact', '', ['Origin' => 'https://www.example.com'])];
            yield 'stamp' => ['GET', '/api/form-stamp', $t->http('GET', '/api/form-stamp')];
            yield 'health' => ['GET', '/api/health', $t->http('GET', '/api/health', '', ['Authorization' => 'Bearer ops-token-0123456789'])];
            $last = null;
            for ($i = 0; $i < 6; $i++) {
                $last = $post($t->payload(['message' => "Filling the IP window, message $i."]));
            }
            self::assertNotNull($last);
            yield 'rate limited' => ['POST', '/api/contact', $last];
        } finally {
            $t->cleanup();
        }

        foreach ([
            'verification failed' => new FixtureVerifier(FixtureVerifier::FAIL_SECRET),
            'verification unavailable' => new class () implements Verifier {
                public function verify(string $token, ?string $remoteIp = null, ?string $idempotencyKey = null): VerificationResult
                {
                    return new VerificationResult(false, ['verifier-unavailable']);
                }
            },
        ] as $name => $verifier) {
            $v = new TestApp([], $verifier);
            try {
                yield $name => ['POST', '/api/contact', $v->http('POST', '/api/contact', (string) json_encode($v->payload()), $json)];
            } finally {
                $v->cleanup();
            }
        }
    }

    /**
     * @param array<string,mixed> $response
     * @return array<string,mixed>|null
     */
    private function schemaOf(array $response): ?array
    {
        if (isset($response['$ref'])) {
            $response = $this->resolve((string) $response['$ref']);
        }
        $schema = $response['content']['application/json']['schema'] ?? null;

        return is_array($schema) ? $schema : null;
    }

    /** @return array<string,mixed> */
    private function resolve(string $ref): array
    {
        $node = self::$spec;
        foreach (explode('/', substr($ref, 2)) as $part) {
            $node = $node[$part];
        }

        return $node;
    }

    /**
     * Collects required properties and the enum of "error" across $ref / allOf.
     *
     * @param array<string,mixed> $schema
     * @return array{list<string>, list<string>}
     */
    private function flatten(array $schema): array
    {
        if (isset($schema['$ref'])) {
            $schema = $this->resolve((string) $schema['$ref']);
        }
        $required = array_values($schema['required'] ?? []);
        $enum = array_values($schema['properties']['error']['enum'] ?? []);
        foreach ($schema['allOf'] ?? [] as $part) {
            [$r, $e] = $this->flatten($part);
            $required = [...$required, ...$r];
            $enum = [...$enum, ...$e];
        }

        return [$required, $enum];
    }
}
