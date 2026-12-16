<?php

// Front controller for /api/*. Point nginx/Apache/OpenLiteSpeed (PHP-FPM or LSAPI) here.
declare(strict_types=1);

use ContactGateway\App;
use ContactGateway\Http\Request;
use ContactGateway\Response;

$root = dirname(__DIR__);
require "$root/vendor/autoload.php";

$started = hrtime(true);
$app = null;
try {
    $app = new App(App::configFromEnvironment($root));
    $response = $app->kernel->handle(Request::fromGlobals($app->config->maxBodyBytes));
} catch (Throwable $e) {
    error_log('contact-gateway: ' . $e::class . ': ' . $e->getMessage());
    $response = new Response(500, ['ok' => false, 'error' => 'server_error', 'message' => 'Something went wrong. Please try again later.'], ['Cache-Control' => 'no-store']);
}

http_response_code($response->status);
header('Content-Type: application/json; charset=UTF-8');
foreach ($response->headers as $name => $value) {
    header("$name: $value");
}
if ($response->status !== 204) {
    echo json_encode($response->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// One JSON line per request, no personal data: the trace says which stage decided.
error_log((string) json_encode([
    'event' => 'contact-gateway',
    'status' => $response->status,
    'error' => $response->body['error'] ?? null,
    'trace' => $response->traceString(),
    'ms' => round((hrtime(true) - $started) / 1e6, 1),
], JSON_UNESCAPED_SLASHES));

// Inline first attempt: the visitor already has the 202; deliver now instead of waiting for cron.
$submissionId = $response->body['submission_id'] ?? null;
if ($app !== null && $app->config->inlineDelivery && $response->status === 202 && is_string($submissionId) && !isset($response->headers['Idempotent-Replayed'])) {
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request(); // PHP-FPM: close the connection, keep running
    }
    try {
        $app->worker->runOnce(10, $submissionId);
    } catch (Throwable $e) {
        error_log('contact-gateway inline delivery: ' . $e->getMessage()); // the queued job stays for the worker
    }
}
