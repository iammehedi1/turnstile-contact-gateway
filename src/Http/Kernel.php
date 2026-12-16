<?php

declare(strict_types=1);

namespace ContactGateway\Http;

use ContactGateway\Clock;
use ContactGateway\Config;
use ContactGateway\Database;
use ContactGateway\Gateway;
use ContactGateway\Queue\Queue;
use ContactGateway\Response;
use ContactGateway\Security\Cidr;
use ContactGateway\Security\FormStamp;
use ContactGateway\Security\Signature;

/**
 * HTTP edge: routing, CORS, body parsing, and server-to-server signature checks.
 * Pure function of Request -> Response, so every route is unit-tested without a server.
 *
 *   POST    /api/contact      browser (CORS allow-list) or signed by the WordPress plugin
 *   GET     /api/form-stamp   signed "form rendered at" stamp for the minimum fill time
 *   GET     /api/health       liveness; queue depth too with "Authorization: Bearer <ops_token>"
 *   OPTIONS /api/*            CORS preflight
 */
final class Kernel
{
    public function __construct(
        private readonly Gateway $gateway,
        private readonly Queue $queue,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    public function handle(Request $request): Response
    {
        $origin = $request->header('origin');
        $cors = $this->corsHeaders($origin);
        // Vary: Origin always, so a cache in front never serves one origin's CORS answer to another.
        $base = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff', 'Vary' => 'Origin'] + $cors;

        if (!str_starts_with($request->path, '/api/')) {
            return self::error(404, 'not_found', 'No such endpoint.')->withHeaders($base);
        }
        if ($request->method === 'OPTIONS') {
            return new Response(204, [], $base + ($cors === [] ? [] : [
                'Access-Control-Allow-Methods' => 'GET, POST',
                'Access-Control-Allow-Headers' => 'Content-Type, Idempotency-Key',
                'Access-Control-Max-Age' => '600',
            ]));
        }

        $routes = ['/api/contact' => 'POST', '/api/form-stamp' => 'GET', '/api/health' => 'GET'];
        if (!isset($routes[$request->path])) {
            return self::error(404, 'not_found', 'No such endpoint.')->withHeaders($base);
        }
        if ($request->method !== $routes[$request->path]) {
            return self::error(405, 'method_not_allowed', 'Use ' . $routes[$request->path] . '.')->withHeaders($base + ['Allow' => $routes[$request->path]]);
        }

        $response = match ($request->path) {
            '/api/contact' => $this->contact($request, $origin, $cors !== []),
            '/api/form-stamp' => $this->formStamp(),
            default => $this->health($request),
        };

        return $response->withHeaders($base);
    }

    private function contact(Request $request, ?string $origin, bool $originAllowed): Response
    {
        // Browsers always send Origin on a cross-site POST. With an allow-list configured, a
        // foreign page cannot make visitors' browsers submit here (CSRF-style abuse).
        if ($origin !== null && $this->config->allowedOrigins !== [] && !$originAllowed) {
            return self::error(403, 'origin_not_allowed', 'This origin may not post to the gateway.');
        }

        $signed = false;
        $ip = $this->clientIp($request);
        // Request::fromGlobals() reads at most maxBody+1 bytes, so an oversized signed body is
        // already truncated and could never pass signature verification. Size wins first: 413.
        if (strlen($request->body) > $this->config->maxBodyBytes) {
            return $this->gateway->submit([], $ip, strlen($request->body));
        }
        $signature = $request->header('webhook-signature');
        if ($signature !== null || $request->header('webhook-id') !== null) {
            if ($this->config->inboundSecret === '' || !Signature::verify(
                $this->config->inboundSecret,
                $request->header('webhook-id') ?? '',
                $request->header('webhook-timestamp') ?? '',
                $signature ?? '',
                $request->body,
                $this->clock->now(),
                $this->config->signatureTolerance,
            )) {
                return self::error(401, 'bad_signature', 'The request signature is missing, stale or wrong.');
            }
            if (!$this->gateway->claimOnce('sig', (string) $request->header('webhook-id'), 2 * $this->config->signatureTolerance + 1)) {
                return self::error(401, 'bad_signature', 'This signed request was already received.');
            }
            $signed = true;
        }

        $type = strtolower(trim(explode(';', $request->header('content-type') ?? '')[0]));
        if ($type === 'application/json') {
            $decoded = json_decode($request->body, false, 4);
            if (!$decoded instanceof \stdClass) {
                return self::error(400, 'bad_json', 'Send a JSON object.');
            }
            $input = (array) $decoded;
        } elseif ($type === 'application/x-www-form-urlencoded') {
            $input = [];
            parse_str($request->body, $input);
            if (isset($input['cf-turnstile-response']) && !isset($input['token'])) {
                $input['token'] = $input['cf-turnstile-response'];
            }
        } else {
            return self::error(415, 'unsupported_media_type', 'Send application/json or application/x-www-form-urlencoded.');
        }

        // Only a request signed with the shared secret may say which visitor it is relaying.
        if ($signed && is_string($input['client_ip'] ?? null) && filter_var($input['client_ip'], FILTER_VALIDATE_IP) !== false) {
            $ip = $input['client_ip'];
        }

        return $this->gateway->submit($input, $ip, strlen($request->body), $request->header('idempotency-key'), $signed);
    }

    private function formStamp(): Response
    {
        if (!$this->config->requireFormStamp) {
            return new Response(200, ['ok' => true, 'stamp' => null, 'min_fill_seconds' => 0]);
        }

        return new Response(200, [
            'ok' => true,
            'stamp' => FormStamp::issue($this->config->formStampKey, $this->clock->now()),
            'min_fill_seconds' => $this->config->minFillSeconds,
            'max_age' => $this->config->maxFormAge,
        ]);
    }

    private function health(Request $request): Response
    {
        $body = ['ok' => true, 'schema' => Database::SCHEMA_VERSION];
        $auth = $request->header('authorization') ?? '';
        if ($this->config->opsToken !== '' && hash_equals('Bearer ' . $this->config->opsToken, $auth)) {
            $body['queue'] = $this->queue->stats($this->clock->now());
        }

        return new Response(200, $body);
    }

    /**
     * The visitor's IP behind a load balancer, nginx, or Cloudflare. The header is believed only
     * when the socket peer is a trusted proxy, and X-Forwarded-For is read right to left: the
     * first hop that is not one of our proxies is the client. Anything to its left was written
     * by the client and is ignored, so "X-Forwarded-For: 1.1.1.1" cannot dodge the rate limit.
     */
    public function clientIp(Request $request): string
    {
        $ip = $request->remoteAddr;
        $trusted = $this->config->trustedProxies;
        $header = $request->header($this->config->clientIpHeader);
        if ($trusted === [] || $header === null || !Cidr::any($trusted, $ip)) {
            return $ip;
        }
        foreach (array_reverse(explode(',', $header)) as $hop) {
            $hop = trim($hop);
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                return $ip; // malformed chain: fall back to the last address we could trust
            }
            if (!Cidr::any($trusted, $hop)) {
                return $hop;
            }
            $ip = $hop;
        }

        return $ip;
    }

    /** @return array<string,string> */
    private function corsHeaders(?string $origin): array
    {
        if ($origin === null || !in_array($origin, $this->config->allowedOrigins, true)) {
            return [];
        }

        return ['Access-Control-Allow-Origin' => $origin];
    }

    private static function error(int $status, string $code, string $message): Response
    {
        return new Response($status, ['ok' => false, 'error' => $code, 'message' => $message]);
    }
}
