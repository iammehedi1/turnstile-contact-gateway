<?php

// JSON API: POST /api/contact with a JSON object or form-encoded body.
declare(strict_types=1);

use ContactGateway\Factory;

$root = dirname(__DIR__);
require "$root/vendor/autoload.php";

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function send_json(int $status, array $body, array $headers = []): void
{
    http_response_code($status);
    foreach ($headers as $name => $value) {
        header("$name: $value");
    }
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    send_json(405, ['ok' => false, 'error' => 'method_not_allowed', 'message' => 'Use POST.'], ['Allow' => 'POST']);
    return;
}

$config = require (getenv('CONTACT_GATEWAY_CONFIG') ?: (is_file("$root/config.php") ? "$root/config.php" : "$root/config.example.php"));
$limit = (int) ($config['max_body_bytes'] ?? 16384);

// Read at most one byte past the limit so an oversized body is never buffered whole.
$body = (string) file_get_contents('php://input', false, null, 0, $limit + 1);
$type = strtolower($_SERVER['CONTENT_TYPE'] ?? '');

if (str_starts_with($type, 'application/json')) {
    $input = strlen($body) > $limit ? [] : json_decode($body, true, 4);
    if (!is_array($input)) {
        send_json(400, ['ok' => false, 'error' => 'bad_json', 'message' => 'Send a JSON object.']);
        return;
    }
} else {
    parse_str($body, $input);
    if (isset($input['cf-turnstile-response']) && !isset($input['token'])) {
        $input['token'] = $input['cf-turnstile-response'];
    }
}

try {
    $response = Factory::fromConfig($config)->submit($input, $_SERVER['REMOTE_ADDR'] ?? '', strlen($body));
    send_json($response->status, $response->body, $response->headers);
} catch (Throwable $e) {
    error_log('contact-gateway: ' . $e::class . ': ' . $e->getMessage());
    send_json(500, ['ok' => false, 'error' => 'server_error', 'message' => 'Something went wrong. Please try again later.']);
}
