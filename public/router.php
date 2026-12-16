<?php

// Router for PHP's built-in server (local development and CI only):
//   php -S 127.0.0.1:10900 -t public public/router.php
declare(strict_types=1);

$path = parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$path = is_string($path) ? $path : '/';

if (str_starts_with($path, '/api/')) {
    require __DIR__ . '/index.php';
    return true;
}

return false; // static files from public/ (index.html is the local test form)
