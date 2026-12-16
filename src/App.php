<?php

declare(strict_types=1);

namespace ContactGateway;

use ContactGateway\Delivery\Channel;
use ContactGateway\Delivery\FailingTransport;
use ContactGateway\Delivery\FileTransport;
use ContactGateway\Delivery\MailChannel;
use ContactGateway\Delivery\SendmailTransport;
use ContactGateway\Delivery\Transport;
use ContactGateway\Delivery\WebhookChannel;
use ContactGateway\Http\CurlHttpClient;
use ContactGateway\Http\HttpClient;
use ContactGateway\Http\Kernel;
use ContactGateway\Queue\Backoff;
use ContactGateway\Queue\Queue;
use ContactGateway\Queue\Worker;
use ContactGateway\Security\TargetPolicy;
use ContactGateway\Verification\FixtureVerifier;
use ContactGateway\Verification\SiteverifyVerifier;
use ContactGateway\Verification\Verifier;
use PDO;

/** Wires the object graph from a Config. Tests pass their own clock, HTTP client, verifier or transport. */
final class App
{
    public readonly PDO $pdo;
    public readonly Gateway $gateway;
    public readonly Queue $queue;
    public readonly Worker $worker;
    public readonly Kernel $kernel;

    public function __construct(
        public readonly Config $config,
        public readonly Clock $clock = new SystemClock(),
        ?HttpClient $http = null,
        ?Verifier $verifier = null,
        ?Transport $transport = null,
    ) {
        $this->pdo = Database::connect($config->database);
        $verifier ??= $config->verifier === 'siteverify'
            ? new SiteverifyVerifier($config->turnstileSecret, $config->expectedHostname)
            : new FixtureVerifier($config->turnstileSecret);
        $http ??= new CurlHttpClient(new TargetPolicy($config->allowPrivateTargets));
        $transport ??= match ($config->mailTransport) {
            'sendmail' => new SendmailTransport($config->sendmailPath),
            'failing' => new FailingTransport(),
            default => new FileTransport($config->mailSink),
        };

        /** @var array<string,Channel> $channels */
        $channels = [];
        foreach ($config->channels as $c) {
            $channels[$c['name']] = $c['type'] === 'mail'
                ? new MailChannel($transport, $config->mailTo, $config->mailFrom)
                : new WebhookChannel($http, $c['url'] ?? '', $c['format'] ?? 'json', $c['secret'] ?? null);
        }

        $this->gateway = new Gateway($this->pdo, $verifier, $clock, $config);
        $this->queue = new Queue($this->pdo);
        $this->worker = new Worker($this->pdo, $this->queue, $channels, $clock, new Backoff($config->backoffBase, $config->backoffCap), $config->maxAttempts, $config->leaseSeconds);
        $this->kernel = new Kernel($this->gateway, $this->queue, $clock, $config);
    }

    /** Loads config.php (or the file in CONTACT_GATEWAY_CONFIG), falling back to the committed example. */
    public static function configFromEnvironment(string $root): Config
    {
        $path = getenv('CONTACT_GATEWAY_CONFIG');
        if ($path === false || $path === '') {
            $path = is_file("$root/config.php") ? "$root/config.php" : "$root/config.example.php";
        }
        $raw = require $path;
        if (!is_array($raw)) {
            throw new \InvalidArgumentException("$path must return an array.");
        }

        /** @var array<string,mixed> $raw */
        return Config::fromArray($raw);
    }
}
