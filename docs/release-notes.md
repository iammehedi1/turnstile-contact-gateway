# Release notes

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
