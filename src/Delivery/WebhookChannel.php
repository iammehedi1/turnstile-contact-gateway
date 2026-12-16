<?php

declare(strict_types=1);

namespace ContactGateway\Delivery;

use ContactGateway\Http\HttpClient;
use ContactGateway\Security\Signature;

/**
 * Signed JSON webhook (Standard Webhooks headers) or a Slack incoming-webhook message.
 * Slack authenticates incoming webhooks by the secret URL and ignores signature headers;
 * they are still sent when a secret is configured, so a relay in between can verify them.
 */
final class WebhookChannel implements Channel
{
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $url,
        private readonly string $format = 'json',
        private readonly ?string $secret = null,
    ) {
    }

    public function deliver(Submission $submission, string $deliveryId, int $now): int
    {
        $body = $this->format === 'slack' ? self::slackBody($submission) : self::jsonBody($submission, $now);
        $headers = ['Content-Type' => 'application/json'];
        if ($this->secret !== null && $this->secret !== '') {
            $headers += Signature::headers($this->secret, $deliveryId, $now, $body);
        }

        $result = $this->http->post($this->url, $headers, $body);
        $status = $result->status;
        if ($status >= 200 && $status < 300) {
            return $status;
        }
        if ($status === 0) {
            throw new DeliveryFailed($result->error ?? 'no response', permanent: $result->policyBlocked);
        }
        if ($status >= 300 && $status < 400) {
            throw new DeliveryFailed("HTTP $status: redirects are not followed; point the channel at the final URL", permanent: true, httpStatus: $status);
        }
        // 408/425/429 and 5xx are the receiver saying "later". Any other 4xx (400, 401, 403, 404, 410...)
        // means the request or the endpoint is wrong, and retrying the same bytes cannot fix it.
        $retryable = $status >= 500 || in_array($status, [408, 425, 429], true);
        throw new DeliveryFailed("HTTP $status", permanent: !$retryable, retryAfter: $result->retryAfter, httpStatus: $status);
    }

    public static function jsonBody(Submission $s, int $now): string
    {
        return json_encode([
            'type' => 'contact.submitted',
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'data' => [
                'submission_id' => $s->id,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z', $s->createdAt),
                'name' => $s->name,
                'email' => $s->email,
                'subject' => $s->subject,
                'message' => $s->message,
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function slackBody(Submission $s): string
    {
        $subject = $s->subject !== '' ? $s->subject : '(no subject)';
        $text = '*New contact message* ' . self::slackEscape($subject) . "\n"
            . 'From ' . self::slackEscape($s->name) . ' (' . self::slackEscape($s->email) . ")\n"
            . '>' . str_replace("\n", "\n>", self::slackEscape($s->message));

        return json_encode([
            'text' => 'New contact message from ' . self::slackEscape($s->name),
            'blocks' => [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => mb_substr($text, 0, 2900)]]],
            'unfurl_links' => false,
            'unfurl_media' => false,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Slack's documented escaping: &, < and > become entities. Without it a visitor could post
     * "<!channel>" to ping everyone, or "<https://evil.example|Reset your password>" as a fake link.
     */
    public static function slackEscape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }
}
