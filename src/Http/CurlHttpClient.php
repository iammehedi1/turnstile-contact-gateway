<?php

declare(strict_types=1);

namespace ContactGateway\Http;

use ContactGateway\Security\TargetPolicy;

/**
 * curl client hardened for user-configured targets: SSRF policy check, the connection
 * pinned to the checked IPs, no redirects, HTTP(S) only, short timeouts, and the
 * response body capped and discarded (only the status matters).
 */
final class CurlHttpClient implements HttpClient
{
    private const MAX_RESPONSE_BYTES = 65536;

    public function __construct(
        private readonly TargetPolicy $policy,
        private readonly int $connectTimeout = 3,
        private readonly int $timeout = 10,
        /** @var non-empty-string */
        private readonly string $userAgent = 'turnstile-contact-gateway/0.2',
    ) {
    }

    public function post(string $url, array $headers, string $body): HttpResult
    {
        $target = $this->policy->check($url);
        if (!$target['ok']) {
            // DNS failure is often transient; every other policy verdict is a configuration error.
            return $target['reason'] === TargetPolicy::NO_RESOLVE
                ? new HttpResult(0, 'DNS: ' . $target['reason'])
                : new HttpResult(0, 'blocked by target policy: ' . $target['reason'], policyBlocked: true);
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            if (preg_match('/[\r\n]/', $name . $value) === 1) {
                return new HttpResult(0, 'header contains a line break');
            }
            $lines[] = "$name: $value";
        }
        $retryAfter = null;
        $received = 0;
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_FOLLOWLOCATION => false,
            // Never route through an environment proxy: it would re-resolve the host and defeat the pinned address.
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_NOSIGNAL => true,
            // Connect only to the addresses the policy approved (defeats DNS rebinding).
            CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . implode(',', array_map(
                static fn (string $ip): string => str_contains($ip, ':') ? "[$ip]" : $ip,
                $target['ips'],
            ))],
            CURLOPT_HEADERFUNCTION => static function ($h, string $line) use (&$retryAfter): int {
                if (stripos($line, 'retry-after:') === 0) {
                    $retryAfter = HttpResult::parseRetryAfter(substr($line, 12), time());
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($h, string $chunk) use (&$received): int {
                $received += strlen($chunk);

                // Returning a short count aborts the transfer once the cap is passed.
                return $received > self::MAX_RESPONSE_BYTES ? 0 : strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = $ok === false ? curl_error($handle) : null;
        if ($error !== null && $status > 0 && $received > self::MAX_RESPONSE_BYTES) {
            $error = null; // we aborted a large body ourselves; the status line already arrived
        }

        return new HttpResult($error === null ? $status : 0, $error, $retryAfter);
    }
}
