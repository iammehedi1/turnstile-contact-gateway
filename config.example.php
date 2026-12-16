<?php

// Copy to config.php (gitignored) and change the values. Everything here is a placeholder or a
// documented Cloudflare test key, so this file is safe to commit and runs as-is locally.
// Unknown keys are rejected at startup, so a typo fails loudly instead of silently using a default.
return [
    // HMAC key for IPs, emails and tokens before they touch the database. Use 32+ random bytes:
    //   php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
    'hash_key' => 'replace-with-a-long-random-string',
    'database' => __DIR__ . '/var/gateway.sqlite',

    // Turnstile. 'fixture' mirrors Cloudflare's documented test secrets offline;
    // 'siteverify' calls https://challenges.cloudflare.com/turnstile/v0/siteverify.
    'verifier' => 'fixture',
    'turnstile_secret' => '1x0000000000000000000000000000000AA', // test secret: always passes
    'expected_hostname' => null,                                  // e.g. 'www.example.com' in production

    // Spam friction before Turnstile is even called.
    'honeypot_field' => 'website',
    'require_form_stamp' => true,
    'form_stamp_key' => 'replace-with-another-long-random-string',
    'min_fill_seconds' => 3,
    'max_form_age' => 7200,

    // Sliding-window rate limits.
    'ip_limit' => 5, 'ip_window' => 600,          // 5 per 10 minutes per client IP
    'email_limit' => 3, 'email_window' => 3600,   // 3 per hour per mailbox (+tags share one)
    'token_ttl' => 86400,
    'duplicate_window' => 86400,
    'max_body_bytes' => 16384,

    // Browser origins allowed to POST cross-site (empty = no Origin check, fine for same-origin dev).
    'allowed_origins' => [],
    // Behind nginx/HAProxy/Cloudflare: CIDRs of your proxies, and the header they set
    // ('X-Forwarded-For', or 'CF-Connecting-IP' behind Cloudflare). Empty = use the socket address.
    'trusted_proxies' => [],
    'client_ip_header' => 'X-Forwarded-For',
    // Shared secret for signed server-to-server posts (the WordPress plugin). Empty disables them.
    'inbound_secret' => '',
    'signature_tolerance' => 300,
    // Bearer token that adds queue depth to GET /api/health. Empty = liveness only.
    'ops_token' => '',

    // Deliveries: one queued job per channel per submission.
    'channels' => [
        ['type' => 'mail', 'name' => 'mail'],
        // ['type' => 'webhook', 'name' => 'crm', 'url' => 'https://hooks.example.com/contact',
        //  'format' => 'json', 'secret' => 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'],
        // ['type' => 'webhook', 'name' => 'slack', 'format' => 'slack',
        //  'url' => 'https://hooks.slack.com/services/your/webhook/path'],
    ],
    'mail_transport' => 'file',                 // 'file' (local .eml sink), 'sendmail', or 'failing'
    'mail_sink' => __DIR__ . '/var/mail-sink',
    'sendmail_path' => '/usr/sbin/sendmail',
    'mail_to' => 'inbox@example.com',
    'mail_from' => 'Contact Gateway <gateway@example.com>',

    // Queue: attempt n waits between half and all of min(cap, base * 2^(n-1)) seconds.
    'max_attempts' => 8,
    'backoff_base' => 30,
    'backoff_cap' => 21600,
    'lease_seconds' => 120,
    'inline_delivery' => true,                  // first attempt right after the 202 (fastcgi_finish_request)
    'retention_days' => 30,
    'allow_private_targets' => false,           // true only for local tests against 127.0.0.1 receivers
];
