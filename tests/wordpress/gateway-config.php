<?php

// Gateway config for the WordPress CI job. Test values only.
$c = require dirname(__DIR__, 2) . '/config.example.php';
$c['database'] = '/tmp/gw/gateway.sqlite';
$c['mail_sink'] = '/tmp/gw/sink';
$c['inbound_secret'] = 'wp-ci-shared-secret-0123456789';
$c['min_fill_seconds'] = 2;
$c['ip_limit'] = 50;
$c['email_limit'] = 50;

return $c;
