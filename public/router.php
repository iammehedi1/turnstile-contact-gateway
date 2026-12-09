<?php

// Router for PHP's built-in server (local development and CI only):
//   php -S 127.0.0.1:10900 -t web public/router.php
declare(strict_types=1);

$root = dirname(__DIR__);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/api/contact') {
    require __DIR__ . '/api.php';
    return true;
}

if ($path === '/' || $path === '/index.html') {
    // Same page as the Pages preview, switched to live mode against the local API.
    $config = require (getenv('CONTACT_GATEWAY_CONFIG') ?: (is_file("$root/config.php") ? "$root/config.php" : "$root/config.example.php"));
    $html = file_get_contents("$root/web/index.html");
    $html = str_replace('data-mode="simulated"', 'data-mode="live" data-sitekey="' . htmlspecialchars((string) $config['turnstile_sitekey']) . '"', $html);
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    return true;
}

return false; // let the built-in server serve static files from web/
