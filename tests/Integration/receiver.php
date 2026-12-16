<?php

// Test webhook receiver for CurlHttpClientTest, run as: php -S 127.0.0.1:10911 receiver.php
// Verifies Standard Webhooks signatures with the shared test secret and logs every hit.
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use ContactGateway\Security\Signature;

$log = getenv('RECEIVER_LOG');
$log = is_string($log) && $log !== '' ? $log : sys_get_temp_dir() . '/tcg-receiver.log';
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = (string) file_get_contents('php://input');
$h = static fn (string $n): string => (string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $n))] ?? '');
$valid = Signature::verify('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', $h('webhook-id'), $h('webhook-timestamp'), $h('webhook-signature'), $body, time(), 300);
file_put_contents($log, json_encode(['path' => $path, 'valid' => $valid, 'id' => $h('webhook-id'), 'ua' => $h('user-agent'), 'body' => $body]) . "\n", FILE_APPEND);

switch ($path) {
    case '/ok':
        http_response_code($valid ? 200 : 401);
        break;
    case '/fail':
        http_response_code(503);
        header('Retry-After: 120');
        break;
    case '/date':
        http_response_code(429);
        header('Retry-After: ' . gmdate('D, d M Y H:i:s', time() + 600) . ' GMT');
        break;
    case '/redirect':
        http_response_code(302);
        header('Location: http://127.0.0.1:10911/ok');
        break;
    case '/slow':
        sleep(3);
        break;
    case '/big':
        echo str_repeat('x', 1_000_000);
        break;
    default:
        http_response_code(404);
}
