# Turnstile Contact Gateway

A self-contained PHP 8 and SQLite contact form with a JSON API. It verifies Cloudflare Turnstile tokens on the server and validates every field within fixed limits. It rate-limits per hashed IP and refuses reused tokens and duplicate messages. It also stores failed deliveries so a retry sends them exactly once.

**Preview:** https://iammehedi1.github.io/turnstile-contact-gateway/

The preview is a **simulated** form. Verification and delivery are mocked in the browser, and the page makes no network calls. It sends no email. Demo controls let you reach every state: success, validation error, rate limit (and expiry), reused token, duplicate message, failed verification, failed delivery, and retry. The PHP service, the verifier fixtures and the mail sink run only on your machine or in CI.

## Setup

Requirements: PHP 8.3+ with `pdo_sqlite` and `mbstring`, plus Composer. Node 20+ is needed only for the browser walkthrough.

```sh
composer install
cp config.example.php config.php   # optional: the example runs as-is with test keys
php -S 127.0.0.1:10900 -t web public/router.php
```

Open http://127.0.0.1:10900/. That is the same page as the preview in live mode, posting to `/api/contact`. Delivered messages land as `.eml` files in `var/mail-sink/`. The SQLite database is `var/gateway.sqlite`. Both are gitignored.

`config.example.php` uses Cloudflare's documented test keys and the offline fixture verifier, so no real secret is ever needed for development. For production, set `verifier` to `siteverify`, use your real secret in the untracked `config.php`, and replace the delivery transport (see Known limits).

## Tests

```sh
vendor/bin/phpunit            # 32 unit tests, no network, no email
./tests/smoke.sh              # real API on the built-in server, 127.0.0.1:10900
npm ci && npx playwright install chromium
python3 -m http.server 10901 --bind 127.0.0.1 -d web &
BASE_URL=http://127.0.0.1:10901/ npm run e2e   # simulated preview walkthrough
```

The PHPUnit suite (`tests/GatewayTest.php`) covers:

- success: one `.eml` in a temporary sink, with the expected headers
- invalid token: Cloudflare's always-fail test secret returns 403 and stores nothing
- duplicate token: a reused token is refused with 409 without calling the verifier. This holds across a restart, because the token hashes live in SQLite.
- "token already spent" from the verifier (test secret `3x…`)
- duplicate content within 24 hours
- rate limit, then expiry: an injectable `ManualClock` steps past the window. Other IPs are unaffected. Only HMAC hashes are stored.
- downstream failure, then retry: 502 with the message stored as `pending`. A retry with the same key delivers once. A further retry answers `already_delivered` and the sink still holds one file.
- conflicting idempotency key, message in flight, oversized payload
- no live email path: `src/` contains no `mail()`, SMTP or socket calls

`tests/SiteverifyVerifierTest.php` checks the real siteverify client's request fields and response handling with a stubbed HTTP call. It also checks that the client fails closed. `tests/ValidatorTest.php` covers the field limits.

## API

`POST /api/contact` with JSON (or form-encoded) fields `name`, `email`, `subject` (optional), `message`, `token` (or `cf-turnstile-response`) and an optional `idempotency_key` (16-64 chars of `[A-Za-z0-9_-]`).

| Status | `error` / `status` | Meaning |
|---|---|---|
| 200 | `delivered` | Sent to the transport once |
| 200 | `already_delivered` | Retry of a delivered key; nothing sent |
| 403 | `verification_failed` | Turnstile rejected the token, or the verifier was unreachable |
| 409 | `duplicate` (`token_reused` / `content_duplicate`) | Token seen before, or same message within 24 h |
| 409 | `idempotency_conflict` / `in_progress` | Key used for other content, or a send is running |
| 413 | `payload_too_large` | Body over `max_body_bytes` (16 KB) |
| 422 | `validation` + `fields` | Per-field messages |
| 429 | `rate_limited` + `retry_after` | Also sends `Retry-After` |
| 502 | `delivery_failed` + `idempotency_key` | Stored as pending; safe to retry |

## Retry rule

When delivery fails, the submission stays in SQLite as `pending` and the client gets 502 with the idempotency key. If the client sent no key, the gateway derives one from the content hash. A later request with the same key and the same content passes all the usual checks (rate limit, a fresh single-use Turnstile token). It then makes **exactly one** new delivery attempt. There are no hidden retry loops. If the key is already `delivered`, the gateway answers 200 `already_delivered` from storage and sends nothing. Before sending, a row is claimed with `UPDATE … SET status='sending' WHERE status='pending'`, so two retries that arrive together cannot both send.

## Architecture decisions

- **Domain logic and edges are separate.** `Gateway` holds the rules. `Verifier` (`SiteverifyVerifier`, `FixtureVerifier`), `Transport` (`FileTransport`, `FailingTransport`) and `Clock` are interfaces, so the tests run offline and can move time forward.
- **The fixture verifier follows Cloudflare's documented test secrets.** `1x…AA` always passes, `2x…AA` always fails, and `3x…AA` returns `timeout-or-duplicate`. It is not an "accept everything" stub.
- **Check order puts cheap checks first:** size, validation, rate limit, token reuse, siteverify, duplicates, delivery. Validation failures do not use up rate-limit quota, so fixing a typo is free. Every checked request after validation counts, including rejected tokens.
- **Tokens are marked used before verification.** A token is single-use whatever the verdict, which matches Turnstile's own semantics and stops replay against a slow verifier.
- **Privacy:** IPs and tokens are stored only as HMAC-SHA256 hashes with a configured key. Rate hits and token hashes carry an `expires_at` and are purged on access.
- **Verification fails closed:** an unreachable or malformed siteverify response counts as a failure. An optional `expected_hostname` check rejects tokens issued for another site.
- **One page, two modes:** the preview in `web/` is the same file the local router serves. The router switches it to live mode against the real API. `web/mock.js` mirrors `Gateway` and `Validator` for the simulated preview.

## Known limits

- **There is no production mail transport.** Only the file sink and a failing stub ship. A real deployment needs an SMTP or HTTP-API `Transport`, and it is not included on purpose.
- **A crash mid-send leaves the row `sending`.** The gateway prefers at-most-once delivery, so such a message is never sent automatically. An operator has to reset it to `pending`.
- **The rate limit is a simple per-IP window.** It is not a sliding log across several servers. SQLite suits a single host.
- **The simulated preview is not the server.** Its email check is simpler than `FILTER_VALIDATE_EMAIL`, its demo hash is not SHA-256, and its state resets when the page reloads.
- **No CSRF token:** the API is meant to be same-origin and protected by Turnstile. Add a CSRF check if you embed the form in a cookie-authenticated site.

## License

MIT. IBM Plex Sans and IBM Plex Mono are self-hosted under the SIL Open Font License (`web/fonts/OFL.txt`).
