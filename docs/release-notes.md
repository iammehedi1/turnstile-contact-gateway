# Release notes

## v0.2.1 (2026-12-17): audit hardening fixes

Confirmed defects from an audit pass, each with a regression test.

### Fixes

- Parser regexes ended with `$` without the `D` modifier, so PHP accepted a trailing newline. Fixed for the idempotency key, form stamp, webhook timestamp, channel name and CLI option parser.
- Signed requests whose body was truncated at `max_body_bytes + 1` by `Request::fromGlobals()` failed signature verification and returned 401 instead of 413. Oversized bodies now stop at the size check first.
- JSON request bodies are decoded as objects, so an empty array `[]` is rejected as `bad_json` instead of being treated as an empty object.
- Inbound webhook-id replay claims lasted `2 * signature_tolerance` seconds, exactly the last second a future-dated signature can still verify. Claims now last one second longer.
- `Database::migrate()` overwrote `PRAGMA user_version` when opening a database from a newer schema. It now refuses newer schema versions instead of downgrading the marker.
- Queue state updates from a worker whose lease expired could overwrite another worker's delivered/queued/dead outcome. Updates are now fenced on the claimed status and attempt number.
- curl could honour `http_proxy`/`https_proxy` environment variables and bypass the `CURLOPT_RESOLVE` address pinning. Proxy use is disabled for outbound webhooks.
- `Retry-After` HTTP-date parsing accepted normalised invalid dates and mismatched weekdays; those now return null.
- Config validation now rejects malformed `whsec_` webhook secrets and CR/LF/NUL in `mail_to`/`mail_from` at startup.

### Checks run locally (macOS, PHP 8.6.0, Node 24.24.0, Playwright 1.65)

- `vendor/bin/phpunit`: 252 tests, 80692 assertions, OK.
- `vendor/bin/phpstan analyse` with `phpstan.neon` and `phpstan-tests.neon`: no errors. `phpstan-wordpress.neon`: no errors with `--memory-limit=512M`.
- `npm run -s lint:openapi`: valid.
- `./tests/smoke.sh`: 29 passed, fail=0.
- `npm run -s conformance`: 160/160 checks match the PHP golden file.
- `npm run -s e2e` against a local static server on 127.0.0.1:10901: 26 checks passed.

### Not verified locally

- Infection mutation testing (no coverage driver locally; CI only).
- WordPress plugin against real WordPress (Docker not available locally).
- GitHub Actions and the deployed Pages URL.

### Verified in CI

CI run 49889965120 on ce69930 passed all six jobs: PHPUnit and API smoke on PHP 8.3 and 8.5, the plugin against real WordPress in Docker, PHPStan with coverage, Infection, OpenAPI and conformance, and the Pages build, browser walkthrough and deploy.

## v0.2.1 (2026-12-17): Pages demo on the v0.2 simulator

The GitHub Pages demo now runs on `web/sim/gateway.js`, the same simulator checked against the PHP golden file.

### Changes

- Replaced the v0.1-only page controller with a module page (`web/index.html`, `web/app.js`) that submits through the v0.2 pipeline and shows the decision per check, the queued job per channel, the inline first attempt, delivery attempts with backoff, dead letters with replay, SSRF policy blocks, idempotent replay and conflict, and the mail sink. `web/mock.js` was removed.
- Kept the existing CSS variables, IBM Plex fonts and visual language, and added layout and controls for keyboard use, visible focus, 44 px targets, 390 px mobile width without horizontal scroll, 4.5:1 text contrast and reduced motion.
- Rewrote `tests/e2e/preview.mjs` for the new UI.

### Checks run locally (macOS, PHP 8.6.0, Node 24.24.0, Playwright 1.65)

- `vendor/bin/phpunit`: 237 tests, 80657 assertions, OK.
- `vendor/bin/phpstan analyse` with `phpstan.neon` and `phpstan-tests.neon`: no errors. `phpstan-wordpress.neon`: no errors with `--memory-limit=512M` (the default 128M CLI limit was too low locally).
- `npm run -s lint:openapi`: valid.
- `./tests/smoke.sh`: 29 passed, fail=0.
- `npm run conformance`: 160/160 checks match the PHP golden file.
- `npm run e2e` against a local static server: 26 checks passed, including when served under the `/turnstile-contact-gateway/` subpath.

### Not verified locally

- Infection mutation testing (no coverage driver locally; CI only).
- WordPress plugin against real WordPress (Docker not available locally).
- GitHub Pages build/deploy and the deployed live URL. CI builds the site, runs the walkthrough against the locally served `/turnstile-contact-gateway/` subpath, and deploys afterwards; the live URL itself was not exercised locally.

## v0.2.0 (2026-12-16)

Queue-based delivery, signed webhooks, spam friction, an OpenAPI spec, a WordPress shortcode plugin tested against real WordPress, and stricter static analysis.

**Tested commit:** `a94ba6c13b49c93e8b319be7188e8cef6afe3d30`; this notes file was added in a later docs-only commit (CI run linked below).

### Changes

- `202 Accepted` with one SQLite job per channel; a worker delivers with leases, equal-jitter backoff, `Retry-After` support and a dead-letter list (`bin/gateway dlq:list|dlq:show|dlq:replay`).
- Mail channel (file sink or sendmail), JSON webhook signed with the Standard Webhooks scheme, Slack webhook with mrkdwn escaping.
- SSRF policy for webhook targets: https only, public addresses only (IPv4-mapped and NAT64 included), pinned resolution, no redirects.
- Honeypot with a fake success, HMAC form stamp with minimum fill time, sliding-window limits per IP and per email, `Idempotency-Key` header with replay and conflict detection.
- Inbound signed requests from the WordPress plugin, with replay protection on `webhook-id`.
- OpenAPI 3.1 spec with a two-way contract test; Redocly lint.
- PHPStan max on `src`, 6 on tests, 8 on the plugin; Infection mutation testing in CI.
- `web/sim/gateway.js`: a JavaScript mirror of the pipeline, checked against a PHP golden file. At this release the Pages page still ran the v0.1 mock; the demo was rebuilt on this simulator in the Unreleased change above.

### Checks run locally (macOS, PHP 8.6.0, Node 23)

- `vendor/bin/phpunit`: 237 tests OK.
- `vendor/bin/phpstan analyse` with `phpstan.neon`, `phpstan-tests.neon`, `phpstan-wordpress.neon`: no errors.
- `npm run conformance`: 160/160 values match the PHP golden file.
- `tests/smoke.sh`: 29 checks passed on 127.0.0.1:10900.
- `npm run lint:openapi`: valid.
- Not run locally: Infection (no coverage driver) and the WordPress Docker job (no local Docker).

### Checks run in CI (GitHub Actions)

- CI run: https://github.com/iammehedi1/turnstile-contact-gateway/actions/runs/49847433783 (success, including deploy). Jobs: PHPUnit and smoke on PHP 8.3 and 8.5; PHPStan, coverage, Infection, Redocly, conformance and smoke on PHP 8.4; plugin against real WordPress with curl checks and a Chromium run; Pages build with the browser walkthrough under the project subpath; deploy.

### Pages verification

- `BASE_URL=https://iammehedi1.github.io/turnstile-contact-gateway/ node tests/e2e/preview.mjs` passed 16 checks against the live URL: desktop 1440x900, mobile 390x844 (no horizontal scroll, 44px targets), keyboard (skip link, focus rings), no off-origin requests.
- All assets, `openapi.yaml`, `sim/gateway.js` and `evidence/summary.json` return 200.
- `impeccable detect` on the live URL: 3 findings (two line lengths over 80 characters, one nested card) left open; the page was still the v0.1 design at this release. The Pages demo rebuild is described above under Unreleased.

## v0.1.0 (2026-12-09)

First public release: a PHP and SQLite contact gateway with a JSON API, PHPUnit tests, an API smoke test, and a simulated preview on GitHub Pages.

**Tested commit:** `59b426d0bece36f134fd903eec39ee9964287583`. This file was added in a later docs-only commit, and CI ran again on it.

### Checks run locally (macOS, PHP 8.6.0, Composer 2.11, Node 23, Playwright 1.65)

- `vendor/bin/phpunit` passed: 32 tests, 83 assertions. These cover success, invalid token, reused token (also after a restart), spent token, duplicate content, and rate limit then expiry on a manual clock. They also cover a downstream failure followed by a retry that sends nothing twice, plus idempotency conflict, in-flight, oversized payload, and no live email path.
- `./tests/smoke.sh` passed, 12 checks. It runs the real API on PHP's built-in server at 127.0.0.1:10900 with the fixture verifier and a temporary file sink. Results: 200, duplicate token 409, duplicate content 409, 422, bad JSON 400, 413, two more 200s, 429, GET 405, form page in live mode, and exactly 3 `.eml` files.
- `npm run e2e` against `python3 -m http.server 10901` passed 16 checks. They also passed with the build copied under a `/turnstile-contact-gateway/` subpath on port 10903.
- Local live mode was checked in the browser: the form on the built-in server (127.0.0.1:10902) took a token from the Turnstile test sitekey widget. It posted to `/api/contact`, got HTTP 200 "Message sent", and one `.eml` file landed in the sink.
- Contrast was measured in Chromium. Every visible text element meets 4.5:1 in the initial, skip-focused, success, validation, verification-failed, token-reused, delivery-failed and rate-limited states. The skip link is 16.71:1.
- The secret scrub grep from the shared brief was run. Hits are Turnstile "token" domain terms, Cloudflare's public test keys, RFC 5737 and loopback IPs, and upstream package author emails inside `composer.lock`.

### Checks run in CI (GitHub Actions, ubuntu-latest)

- CI run: https://github.com/iammehedi1/turnstile-contact-gateway/actions/runs/48342307103 (success)
  - PHPUnit and API smoke on PHP 8.3: success
  - PHPUnit and API smoke on PHP 8.4: success
  - Simulated preview walkthrough (Playwright, Chromium): success
- Pages run: https://github.com/iammehedi1/turnstile-contact-gateway/actions/runs/48342307338 (success)

- Runs on commit `45dbdac` (Pages split into build and deploy jobs): CI https://github.com/iammehedi1/turnstile-contact-gateway/actions/runs/48343003787 (success), Pages https://github.com/iammehedi1/turnstile-contact-gateway/actions/runs/48343003910 (success). The 16-check walkthrough was re-run against the live URL after this deploy and passed.

### Publication result

- Repo: https://github.com/iammehedi1/turnstile-contact-gateway (public). It was created after GitHub's "created too many repositories, too quickly" rate limit cleared.
- Pages: https://iammehedi1.github.io/turnstile-contact-gateway/, deployed from GitHub Actions.
- Some early Pages runs failed. The first started before Pages was enabled. Others failed at random with `deploy-pages` reporting "Fetching artifact metadata failed / No artifacts named github-pages". That error appeared on both v4 and v5 of the actions, while the artifact did exist. The workflow now uploads in a `build` job and deploys in a separate `deploy` job (`needs: build`), the standard split. Action majors were also bumped to current versions.

### Verification result (published URL)

- `curl -sSfI` returned HTTP 200 for the page, `app.css`, `app.js`, `mock.js`, both font files used and `fonts/OFL.txt`.
- `BASE_URL=https://iammehedi1.github.io/turnstile-contact-gateway/ npm run e2e` passed all 16 checks:
  - desktop 1440x900: validation, success, already delivered, reused token, delivery failure, retry delivered once, rate limit, expiry after advancing the clock, verification failed, duplicate content, forced rate limit
  - no off-origin requests and no console errors
  - keyboard: skip link, fill and submit with the keyboard only, and a visible focus ring on every control
  - mobile 390x844: no horizontal scroll, success and delivery-failure flows, and touch targets of at least 44 px

### Blockers

None open. Real Cloudflare siteverify is tested only through a stubbed HTTP call. No live secret was used, by design.
