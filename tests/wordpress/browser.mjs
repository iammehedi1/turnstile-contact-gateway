// Real browser against the real WordPress page: Cloudflare's always-pass test sitekey widget
// issues a token, the plugin JS fetches a stamp, relays a signed request, shows the answer.
// Usage: WP_URL=http://127.0.0.1:10920/?page_id=N node tests/wordpress/browser.mjs
import { chromium } from 'playwright';
import assert from 'node:assert/strict';

const browser = await chromium.launch();
const page = await browser.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
await page.goto(process.env.WP_URL, { waitUntil: 'load', timeout: 60000 });

await page.fill('#cg-name', 'Grace Sample');
await page.fill('#cg-email', 'grace@example.org');
await page.fill('#cg-message', 'Sent by a real browser through the WordPress plugin.');
// The test widget solves itself and writes the dummy token into the form.
await page.waitForFunction(() => document.querySelector('[name="cf-turnstile-response"]')?.value, null, { timeout: 30000 });
assert.match(await page.inputValue('[name="form_stamp"]'), /^v1\.\d+\./);
await page.waitForTimeout(2500); // respect min_fill_seconds
await page.click('.cg-form button[type="submit"]');
await page.waitForFunction(() => /received|wrong|error/i.test(document.querySelector('.cg-status').textContent), null, { timeout: 15000 });
const status = await page.textContent('.cg-status');
assert.equal(status, 'Thanks, your message was received.');
assert.deepEqual(errors, []);
console.log('ok   browser flow:', status);
await browser.close();
