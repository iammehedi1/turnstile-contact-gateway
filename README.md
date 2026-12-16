# Turnstile Contact Gateway

A PHP 8.3 and SQLite contact-form gateway: Turnstile verification, spam friction and rate limits in front, a durable delivery queue with retries, backoff, a dead-letter list and signed webhooks behind.

[![CI](https://github.com/iammehedi1/turnstile-contact-gateway/actions/workflows/ci.yml/badge.svg)](https://github.com/iammehedi1/turnstile-contact-gateway/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**Preview:** https://iammehedi1.github.io/turnstile-contact-gateway/ (a browser simulator of the v0.2 pipeline running on `web/sim/gateway.js`: decisions per check, the SQLite queue, delivery attempts with backoff, dead letters and idempotent replay; no network requests).

## Why

A contact form is the one public write endpoint on most brochure and WordPress sites. The usual plugin sends mail inside the request, so a slow SMTP relay or a Slack outage loses the message or makes the visitor retry and send it twice. This gateway answers `202 Accepted` once the message is safely in SQLite, then a worker delivers it to each channel with at-least-once semantics, stable delivery ids for receiver-side dedupe, and a dead-letter list an operator can replay.

## Quick start

Requirements: PHP 8.3+ with `pdo_sqlite`, `mbstring` and `curl`, plus Composer. Node 22 only for the browser checks.

```sh
composer install
cp config.example.php config.php     # runs as-is with Cloudflare's test keys and the fixture verifier
php -S 127.0.0.1:10900 -t public public/router.php
bin/gateway worker                   # or rely on the inline first attempt after the response
```

Operator commands (exit codes `0` ok, `1` error, `2` usage, `3` dead letters present):

```sh
bin/gateway config:check --json
bin/gateway queue:stats --fail-on-dead
bin/gateway dlq:list
bin/gateway dlq:replay <job-id>      # or --all
bin/gateway gc                       # prune rate hits, claims and old submissions
```

## Example output

From the real-WordPress CI job (MariaDB 11.4, `wordpress:6-php8.3-apache`, the plugin relaying to the gateway container), run 49792229747:

```text
ok   too fast is enforced through the relay: 400 form_too_fast
ok   signed relay accepted: 202 accepted sub_5b056e42c7d32f86119c4c84
ok   Idempotency-Key replay returns the same submission (202 accepted sub_5b056e42c7d32f86119c4c84)
ok   honeypot looks like success: 202 accepted sub_53a1132d9c88b335364c340b
ok   token reuse caught by the gateway: 409 token_reused
ok   gateway delivered exactly 1 message inline
ok   wrong shared secret is refused: 401 bad_signature
```

## How it works

```mermaid
flowchart LR
  B[Browser or WP plugin] -->|POST /api/contact| K[Kernel: CORS, 415, signature]
  K --> P{Pipeline}
  P -->|size, honeypot, form stamp, validate| R[Rate limit: IP + email sliding log]
  R --> I[Idempotency replay]
  I --> T[Token claim, single use]
  T --> V[Turnstile siteverify]
  V --> D[Duplicate content]
  D --> Q[(SQLite: submission + one job per channel)]
  Q -->|202 Accepted| B
  Q --> W[Worker: lease, attempt, backoff]
  W --> M[Mail: file sink or sendmail]
  W --> H[Webhook: Standard Webhooks HMAC, Slack]
  W -->|permanent or attempts exhausted| X[Dead letters: dlq:replay]
```

Decisions:

- **The server owns retries.** The client gets `202` once the message is durable, never a `502` asking it to retry. Delivery is at-least-once under a lease (`locked_until`); each job carries a stable `msg_` delivery id so a receiver can drop duplicates.
- **Backoff is equal jitter with a deterministic hash** (`fnv1a32("job:attempt")`), capped at `backoff_cap`. `Retry-After` is honoured up to the cap. 408, 425, 429, 5xx and network errors retry; 3xx, other 4xx and SSRF blocks go straight to dead.
- **Replays are checked before the token claim**, so a client that lost the response can resend with the same Idempotency-Key and token and get `Idempotent-Replayed: true`. The same key with different content is `422`.
- **Rate limits are a sliding log per hashed IP and per hashed email**, recorded all-or-none so one rule cannot burn the other's quota. Replays count.
- **Spam friction is cheap and silent.** A filled honeypot gets a fake `202`. A signed form stamp (`v1.<ts>.<hmac>`) enforces a minimum fill time and a maximum age; it works behind a full-page cache because the stamp comes from an uncached endpoint.
- **Webhook targets are an SSRF surface.** https only, no userinfo, every resolved address must be public (IPv4-mapped and NAT64 forms included), curl pinned to the checked address with `CURLOPT_RESOLVE`, no redirects, capped body.
- **Signatures use the Standard Webhooks scheme** both ways: outbound to receivers, inbound from the WordPress plugin. Verification is constant-time over every candidate, timestamps have a tolerance, and an inbound `webhook-id` is claimed once against replay.

## Features

| Area | What ships |
|---|---|
| Intake | JSON API, OpenAPI 3.1 spec (`openapi.yaml`), CORS allow-list, trusted-proxy client IP |
| Abuse | Turnstile siteverify, single-use tokens, honeypot, form stamp, IP and email sliding windows, duplicate content |
| Delivery | SQLite queue, leases, equal-jitter backoff, dead letters with replay, inline first attempt after `fastcgi_finish_request` |
| Channels | Mail (file sink, sendmail with header-injection checks), JSON webhook (HMAC signed), Slack (mrkdwn escaped) |
| Ops | `bin/gateway` CLI, `GET /api/health` with queue stats behind a bearer token, JSON request log with stage trace |
| WordPress | `[contact_gateway]` shortcode plugin that relays through a signed server-side REST route |

## Test matrix

| Check | Where | Command |
|---|---|---|
| PHPUnit (252 tests, failure paths, property test over backoff) | CI PHP 8.3 and 8.5, local | `vendor/bin/phpunit` |
| API smoke on the built-in server (29 checks) | CI, local | `tests/smoke.sh` |
| PHPStan max on `src`, 6 on tests, 8 on the plugin | CI, local | `vendor/bin/phpstan analyse` (+ `-c` the other two configs) |
| Mutation testing | CI only (needs pcov) | `vendor/bin/infection` |
| OpenAPI lint and two-way spec/code contract | CI, local | `npm run lint:openapi`, `OpenApiContractTest` |
| PHP/JS simulator parity (golden file) | CI, local | `npm run conformance` |
| Browser walkthrough of the simulator (Playwright) | CI Pages build, local | serve `web/` and run `npm run e2e` (or the built site under its subpath) |
| Plugin against real WordPress, curl and a real Chromium | CI (Docker Compose) | `tests/wordpress/run.sh` |

## Honest comparison

- **Contact Form 7 or WPForms** send inside the request and depend on the site's mail setup. They are easier to install. This gateway adds a separate service to run, but survives a downstream outage without losing or duplicating messages.
- **Formspree-style hosted endpoints** need no server at all. This gateway keeps the data on your host and lets you audit every check.
- **A plain Turnstile check in PHP** stops bots but does nothing for delivery, rate limits or replays.

## Known limits

- **SQLite means one host.** The queue and rate limits are not shared across servers.
- **At-least-once, not exactly-once.** A worker that dies after the receiver accepted but before the row is marked delivered will send again; receivers should dedupe on `webhook-id`.
- **No SMTP client.** Mail goes through `sendmail` or the file sink.
- **No CSRF token.** The API expects Turnstile plus a same-origin or signed caller.

## Related tools

- [wordpress-vps-blueprint](https://github.com/iammehedi1/wordpress-vps-blueprint): Ansible roles for a hardened multi-site Ubuntu VPS with nginx, PHP-FPM, Redis and fail2ban; use it when deploying the WordPress relay and gateway on your own host.
- [wp-hosting-doctor](https://github.com/iammehedi1/wp-hosting-doctor): Read-only WP-CLI checks for PHP version, cron and Action Scheduler; use it when the WordPress site using the gateway has hosting problems that could affect form delivery.
- [nginx-wp-lint](https://github.com/iammehedi1/nginx-wp-lint): WordPress-aware nginx config linter; use it to check that POST form routes and the signed REST relay are not cached and that FastCGI settings fit.
- [request-path-inspector](https://github.com/iammehedi1/request-path-inspector): DevTools panel for cache layers, cookies and redirects; use it when the form page or relay path behaves differently in the browser than the gateway logs show.

## License

MIT. IBM Plex Sans and IBM Plex Mono are self-hosted under the SIL Open Font License (`web/fonts/OFL.txt`).
