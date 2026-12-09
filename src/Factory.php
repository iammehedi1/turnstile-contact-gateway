<?php

declare(strict_types=1);

namespace ContactGateway;

use ContactGateway\Delivery\FailingTransport;
use ContactGateway\Delivery\FileTransport;
use ContactGateway\Verification\FixtureVerifier;
use ContactGateway\Verification\SiteverifyVerifier;

/** Builds a Gateway from a config array (see config.example.php). */
final class Factory
{
    /** @param array<string,mixed> $config */
    public static function fromConfig(array $config): Gateway
    {
        $verifier = match ($config['verifier'] ?? 'fixture') {
            'siteverify' => new SiteverifyVerifier((string) $config['turnstile_secret'], $config['expected_hostname'] ?? null),
            'fixture' => new FixtureVerifier((string) ($config['turnstile_secret'] ?? FixtureVerifier::PASS_SECRET)),
        };
        $transport = match ($config['transport'] ?? 'file') {
            'file' => new FileTransport((string) $config['mail_sink']),
            'failing' => new FailingTransport(),
        };

        return new Gateway(Database::connect((string) $config['database']), $verifier, $transport, new SystemClock(), $config);
    }
}
