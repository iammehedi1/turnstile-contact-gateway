// Browser walkthrough of the simulated preview: every state, keyboard use, mobile layout,
// and proof that the page makes no off-origin requests.
// Usage: BASE_URL=http://127.0.0.1:10901/ node tests/e2e/preview.mjs [screenshot-dir]
import { chromium } from 'playwright';
import assert from 'node:assert/strict';

const base = process.env.BASE_URL || 'http://127.0.0.1:10901/';
const shots = process.argv[2];
const origin = new URL(base).origin;
const browser = await chromium.launch();
const results = [];
const step = async (name, fn) => {
  await fn();
  results.push(name);
  console.log('ok  ', name);
};

async function open(viewport) {
  const page = await browser.newPage({ viewport });
  const offOrigin = [];
  const errors = [];
  page.on('request', (r) => { if (!r.url().startsWith(origin)) offOrigin.push(r.url()); });
  page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
  page.on('pageerror', (e) => errors.push(e.message));
  const response = await page.goto(base, { waitUntil: 'networkidle' });
  assert.equal(response.status(), 200);
  return { page, offOrigin, errors };
}

const title = (page) => page.locator('#result h3').innerText();
const send = async (page) => {
  await page.click('#submit');
  await page.waitForFunction(() => document.querySelector('#submit').textContent === 'Send message');
};
const sinkCount = (page) => page.locator('#sink-count').innerText();
const choose = (page, value) => page.check(`input[name="scenario"][value="${value}"]`);

// Desktop: every state.
{
  const { page, offOrigin, errors } = await open({ width: 1440, height: 900 });
  await step('simulated label visible', async () => {
    assert.match(await page.locator('.notice').first().innerText(), /Simulated preview/);
  });
  await step('validation error state', async () => {
    await send(page);
    assert.equal(await title(page), 'Fix 3 fields');
    assert.equal(await page.getAttribute('#name', 'aria-invalid'), 'true');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'result');
    if (shots) await page.screenshot({ path: `${shots}/desktop-validation.png`, fullPage: true });
  });
  await step('success state, one copy in the sink', async () => {
    await page.click('#fill-sample');
    await send(page);
    assert.equal(await title(page), 'Message sent');
    assert.equal(await sinkCount(page), '1');
    if (shots) await page.screenshot({ path: `${shots}/desktop-success.png`, fullPage: true });
  });
  await step('resend with same key is answered from storage', async () => {
    await page.click('#result button:text("Resend with the same key")');
    await page.waitForFunction(() => document.querySelector('#result h3').textContent.startsWith('Already'));
    assert.equal(await sinkCount(page), '1');
  });
  await step('reused token is refused', async () => {
    await page.click('#fill-sample');
    await choose(page, 'reuse-token');
    await send(page);
    assert.equal(await title(page), 'Verification token already used');
    assert.equal(await page.isChecked('input[name="scenario"][value="normal"]'), true);
  });
  await step('delivery failure keeps message pending', async () => {
    await choose(page, 'delivery-fail');
    await send(page);
    assert.equal(await title(page), 'Saved, not delivered');
    assert.equal(await sinkCount(page), '1');
    assert.match(await page.locator('#response-body').innerText(), /"status": "pending"/);
    if (shots) await page.screenshot({ path: `${shots}/desktop-delivery-failed.png`, fullPage: true });
  });
  await step('retry delivers exactly once', async () => {
    await page.click('#result button:text("Retry delivery")');
    await page.waitForFunction(() => document.querySelector('#result h3').textContent === 'Delivered on retry');
    assert.equal(await sinkCount(page), '2');
  });
  await step('rate limit after five checked requests', async () => {
    await page.click('#result button:text("Send the same text as a new message")');
    await page.waitForFunction(() => document.querySelector('#result h3').textContent === 'Too many messages');
    assert.match(await page.locator('#response-status').innerText(), /HTTP 429/);
    if (shots) await page.screenshot({ path: `${shots}/desktop-rate-limited.png`, fullPage: true });
  });
  await step('limit expires when the clock advances', async () => {
    await page.click('#result button:text("Advance clock 10 minutes")');
    assert.match(await page.locator('#limit-usage').innerText(), /^0 of 5/);
    await page.click('#fill-sample');
    await choose(page, 'verify-fail');
    await send(page);
    assert.equal(await title(page), 'Verification failed');
  });
  await step('identical message is a duplicate', async () => {
    await page.click('#fill-sample'); // wraps to the first sample, already delivered
    await send(page);
    assert.equal(await title(page), 'This message was already sent');
    assert.equal(await sinkCount(page), '2');
  });
  await step('forced rate-limit scenario', async () => {
    await page.click('#reset-demo');
    await page.click('#fill-sample');
    await choose(page, 'rate-limit');
    await send(page);
    assert.equal(await title(page), 'Too many messages');
  });
  await step('no off-origin requests, no console errors', async () => {
    assert.deepEqual(offOrigin, []);
    assert.deepEqual(errors, []);
  });
  await page.close();
}

// Keyboard only.
{
  const { page } = await open({ width: 1440, height: 900 });
  await step('keyboard: skip link, fill and submit', async () => {
    await page.keyboard.press('Tab');
    assert.equal(await page.evaluate(() => document.activeElement.textContent), 'Skip to the form');
    assert.notEqual(await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle), 'none');
    await page.keyboard.press('Enter');
    await page.keyboard.press('Tab');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'name');
    await page.keyboard.type('Kay Board');
    await page.keyboard.press('Tab');
    await page.keyboard.type('kay@example.com');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await page.keyboard.type('Typed entirely with the keyboard.');
    await page.keyboard.press('Tab');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'submit');
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.querySelector('#result h3')?.textContent === 'Message sent');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'result');
  });
  await step('keyboard: every focusable control shows a focus ring', async () => {
    const missing = await page.evaluate(async () => {
      const bad = [];
      const els = [...document.querySelectorAll('a[href], button, input, textarea, [tabindex="0"]')].filter((e) => e.offsetParent);
      for (const el of els) {
        el.focus();
        const s = getComputedStyle(el);
        if (s.outlineStyle === 'none' && s.boxShadow === 'none') bad.push(el.id || el.textContent.trim().slice(0, 30));
      }
      return bad;
    });
    assert.deepEqual(missing, []);
  });
  await page.close();
}

// Mobile.
{
  const { page, offOrigin } = await open({ width: 390, height: 844 });
  await step('mobile: no horizontal scroll, success flow works', async () => {
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= 390));
    await page.click('#fill-sample');
    await send(page);
    assert.equal(await title(page), 'Message sent');
    await choose(page, 'delivery-fail');
    await page.click('#fill-sample');
    await send(page);
    assert.equal(await title(page), 'Saved, not delivered');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= 390));
    if (shots) await page.screenshot({ path: `${shots}/mobile-delivery-failed.png`, fullPage: true });
  });
  await step('mobile: touch targets at least 44px tall', async () => {
    const small = await page.evaluate(() => [...document.querySelectorAll('button, input[type=text], input[type=email], .choice')]
      .filter((e) => e.offsetParent && e.getBoundingClientRect().height < 44).map((e) => e.id || e.textContent.trim().slice(0, 30)));
    assert.deepEqual(small, []);
    assert.deepEqual(offOrigin, []);
  });
  await page.close();
}

await browser.close();
console.log(`\n${results.length} checks passed against ${base}`);
