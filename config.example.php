<?php

// Copy to config.php (gitignored) and change the values. Every value here is a placeholder
// or a documented Cloudflare test key, so this file is safe to commit and to run as-is locally.
return [
    // HMAC key for hashing IPs and tokens before they touch the database. Use 32+ random bytes.
    'ip_hash_key' => 'replace-with-a-long-random-string',

    'database' => __DIR__ . '/var/gateway.sqlite',

    // 'fixture' uses Cloudflare's documented test secret behaviour offline.
    // 'siteverify' calls the real Cloudflare endpoint with the secret below.
    'verifier' => 'fixture',
    'turnstile_secret' => '1x0000000000000000000000000000000AA', // test key: always passes
    'turnstile_sitekey' => '1x00000000000000000000AA',            // test key: always passes, visible
    'expected_hostname' => null,

    // 'file' writes .eml files into the local mail sink. 'failing' simulates an outage.
    'transport' => 'file',
    'mail_sink' => __DIR__ . '/var/mail-sink',
    'mail_to' => 'inbox@example.com',
    'mail_from' => 'Contact Gateway <gateway@example.com>',

    'max_body_bytes' => 16384,
    'rate_limit_max' => 5,       // submissions per IP hash...
    'rate_limit_window' => 600,  // ...per this many seconds
    'token_ttl' => 86400,        // how long a used token hash is remembered
    'duplicate_window' => 86400, // identical content is refused within this window
];
