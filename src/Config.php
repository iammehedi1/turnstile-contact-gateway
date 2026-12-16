<?php

declare(strict_types=1);

namespace ContactGateway;

/**
 * Typed, validated configuration. Built from the plain array in config.php so a
 * typo or a weak key fails at startup instead of on the first real submission.
 */
final class Config
{
    /**
     * @param list<string> $allowedOrigins
     * @param list<string> $trustedProxies CIDRs whose client-IP header is believed
     * @param list<array{type:string, name:string, url?:string, secret?:string, format?:string}> $channels
     */
    public function __construct(
        public readonly string $hashKey,
        public readonly string $database,
        public readonly string $verifier = 'fixture',
        public readonly string $turnstileSecret = '1x0000000000000000000000000000000AA',
        public readonly ?string $expectedHostname = null,
        public readonly int $maxBodyBytes = 16384,
        public readonly int $ipLimit = 5,
        public readonly int $ipWindow = 600,
        public readonly int $emailLimit = 3,
        public readonly int $emailWindow = 3600,
        public readonly int $tokenTtl = 86400,
        public readonly int $duplicateWindow = 86400,
        public readonly string $honeypotField = 'website',
        public readonly bool $requireFormStamp = true,
        public readonly string $formStampKey = '',
        public readonly int $minFillSeconds = 3,
        public readonly int $maxFormAge = 7200,
        public readonly string $inboundSecret = '',
        public readonly int $signatureTolerance = 300,
        public readonly array $allowedOrigins = [],
        public readonly array $trustedProxies = [],
        public readonly string $clientIpHeader = 'X-Forwarded-For',
        public readonly string $opsToken = '',
        public readonly array $channels = [['type' => 'mail', 'name' => 'mail']],
        public readonly string $mailTransport = 'file',
        public readonly string $mailSink = 'var/mail-sink',
        public readonly string $sendmailPath = '/usr/sbin/sendmail',
        public readonly string $mailTo = 'inbox@example.com',
        public readonly string $mailFrom = 'Contact Gateway <gateway@example.com>',
        public readonly int $maxAttempts = 8,
        public readonly int $backoffBase = 30,
        public readonly int $backoffCap = 21600,
        public readonly int $leaseSeconds = 120,
        public readonly bool $inlineDelivery = true,
        public readonly int $retentionDays = 30,
        public readonly bool $allowPrivateTargets = false,
    ) {
        if (strlen($hashKey) < 16) {
            throw new \InvalidArgumentException('hash_key must be at least 16 characters.');
        }
        if ($requireFormStamp && strlen($formStampKey) < 16) {
            throw new \InvalidArgumentException('form_stamp_key must be at least 16 characters when require_form_stamp is on.');
        }
        if ($inboundSecret !== '' && strlen($inboundSecret) < 24) {
            throw new \InvalidArgumentException('inbound_secret must be at least 24 characters.');
        }
        if (str_starts_with($inboundSecret, 'whsec_')) {
            // The WordPress plugin uses the secret bytes as-is; a whsec_ value would be decoded on one side only.
            throw new \InvalidArgumentException('inbound_secret is a plain shared string; do not use the whsec_ form here.');
        }
        if (!in_array($verifier, ['fixture', 'siteverify'], true)) {
            throw new \InvalidArgumentException("verifier must be 'fixture' or 'siteverify'.");
        }
        if (!in_array($mailTransport, ['file', 'sendmail', 'failing'], true)) {
            throw new \InvalidArgumentException("mail_transport must be 'file', 'sendmail' or 'failing'.");
        }
        if ($maxAttempts < 1 || $backoffBase < 1 || $backoffCap < $backoffBase || $leaseSeconds < 10) {
            throw new \InvalidArgumentException('Queue settings are out of range.');
        }
        if (preg_match('/[\r\n\0]/', $mailTo) === 1 || preg_match('/[\r\n\0]/', $mailFrom) === 1) {
            throw new \InvalidArgumentException('mail_to and mail_from must be single-line header values.');
        }
        $names = [];
        foreach ($channels as $channel) {
            if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $channel['name']) !== 1) {
                throw new \InvalidArgumentException("Channel name '{$channel['name']}' must match [a-z][a-z0-9_-]{0,31}.");
            }
            if (isset($names[$channel['name']])) {
                throw new \InvalidArgumentException("Channel name '{$channel['name']}' is used twice.");
            }
            $names[$channel['name']] = true;
            if ($channel['type'] === 'webhook') {
                if (!isset($channel['url']) || !in_array($channel['format'] ?? 'json', ['json', 'slack'], true)) {
                    throw new \InvalidArgumentException("Webhook channel '{$channel['name']}' needs a url and format json|slack.");
                }
                if (($channel['format'] ?? 'json') === 'json' && strlen($channel['secret'] ?? '') < 24) {
                    throw new \InvalidArgumentException("Webhook channel '{$channel['name']}' needs a secret of 24+ characters (whsec_... works).");
                }
                $secret = $channel['secret'] ?? null;
                if (is_string($secret) && str_starts_with($secret, 'whsec_')) {
                    $decoded = base64_decode(substr($secret, 6), true);
                    if ($decoded === false || $decoded === '') {
                        throw new \InvalidArgumentException("Webhook channel '{$channel['name']}' has a whsec_ secret that is not valid base64.");
                    }
                }
            } elseif ($channel['type'] !== 'mail') {
                throw new \InvalidArgumentException("Channel type '{$channel['type']}' is not supported.");
            }
        }
    }

    /** @param array<string,mixed> $raw keys in snake_case, as in config.example.php */
    public static function fromArray(array $raw): self
    {
        $args = [];
        foreach ((new \ReflectionMethod(self::class, '__construct'))->getParameters() as $param) {
            $key = strtolower((string) preg_replace('/[A-Z]/', '_$0', $param->getName()));
            if (array_key_exists($key, $raw)) {
                $args[$param->getName()] = $raw[$key];
            }
        }
        $unknown = array_diff(array_keys($raw), array_map(
            static fn (\ReflectionParameter $p): string => strtolower((string) preg_replace('/[A-Z]/', '_$0', $p->getName())),
            (new \ReflectionMethod(self::class, '__construct'))->getParameters(),
        ));
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown config keys: ' . implode(', ', $unknown));
        }

        try {
            // Types are enforced by the constructor at runtime; a TypeError becomes a config error below.
            return new self(...$args); // @phpstan-ignore argument.type
        } catch (\TypeError $e) {
            throw new \InvalidArgumentException('Config value has the wrong type: ' . $e->getMessage(), 0, $e);
        }
    }

    /** @return list<string> */
    public function channelNames(): array
    {
        return array_map(static fn (array $c): string => $c['name'], $this->channels);
    }
}
