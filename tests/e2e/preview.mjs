// Browser walkthrough of the simulated v0.2 preview: every pipeline decision, queue state,
// retry, dead letter, replay, keyboard use, mobile layout, contrast, reduced motion and proof
// that the page makes no off-origin requests.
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
  page.on('request', (request) => {
    if (!request.url().startsWith(origin)) offOrigin.push(request.url());
  });
  page.on('console', (message) => {
    if (message.type() === 'error') errors.push(message.text());
  });
  page.on('pageerror', (error) => errors.push(error.message));
  const response = await page.goto(base, { waitUntil: 'networkidle' });
  assert.equal(response.status(), 200);
  await page.waitForFunction(() => {
    const token = document.querySelector('#token-preview')?.textContent || '';
    const stamp = document.querySelector('#stamp-status')?.textContent || '';
    return token.startsWith('sim.') && stamp.startsWith('Age');
  });
  return { page, offOrigin, errors };
}

const waitTitle = (page, text) =>
  page.waitForFunction((lookup) => document.querySelector('#result h3')?.textContent === lookup, text);
const waitIdle = (page, selector) =>
  page.waitForFunction((sel) => {
    const node = document.querySelector(sel);
    return node && !node.disabled;
  }, selector);
const send = async (page) => {
  await page.click('#submit');
  await waitIdle(page, '#submit');
};
const chooseScenario = (page, value) => page.check(`input[name="scenario"][value="${value}"]`);
const chooseDownstream = (page, value) => page.check(`input[name="downstream"][value="${value}"]`);
const fill = async (page, fields) => {
  for (const [name, value] of Object.entries(fields)) await page.fill('#' + name, value);
};
const resetDemo = async (page) => {
  await page.click('#reset-demo');
  await page.waitForFunction(() => document.querySelector('#stamp-status').textContent.startsWith('Age'));
  await page.click('#advance-10s');
};

// Desktop: every state.
{
  const { page, offOrigin, errors } = await open({ width: 1440, height: 900 });

  await step('simulated preview notice describes the v0.2 pipeline', async () => {
    const text = await page.locator('.notice').first().innerText();
    assert.match(text, /Simulated preview/);
    assert.match(text, /sim\/gateway\.js/);
    assert.doesNotMatch(await page.locator('body').innerText(), /v0\.1/);
    assert.equal(await page.locator('#queue-count').innerText(), '0');
    assert.equal(await page.locator('#trace-empty').isVisible(), true);
    assert.equal(await page.locator('#sink-count').innerText(), '0');
  });

  await step('empty submit returns validation errors and stops the trace', async () => {
    await page.click('#advance-10s');
    await send(page);
    await waitTitle(page, 'Fix 3 fields');
    assert.equal(await page.getAttribute('#name', 'aria-invalid'), 'true');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'result');
    assert.match(await page.locator('#response-status').innerText(), /HTTP 422/);
    assert.equal(await page.locator('#trace-list [data-stage="validate"]').getAttribute('data-state'), 'blocked');
    assert.match(await page.locator('#trace-list [data-stage="validate"]').innerText(), /validation/);
    assert.equal(await page.locator('#trace-list [data-stage="rate_limit"]').getAttribute('data-state'), 'skipped');
    assert.equal(await page.locator('#queue-count').innerText(), '0');
  });

  await step('too-fast form stamp returns 400 and resets the scenario', async () => {
    await page.click('#fill-sample');
    await chooseScenario(page, 'too-fast');
    await send(page);
    await waitTitle(page, 'Submitted too fast');
    assert.match(await page.locator('#response-status').innerText(), /HTTP 400/);
    assert.match(await page.locator('#trace-list [data-stage="stamp"]').innerText(), /form_too_fast/);
    assert.equal(await page.isChecked('input[name="scenario"][value="normal"]'), true);
    assert.equal(await page.locator('#queue-count').innerText(), '0');
  });

  await step('normal submission returns 202 and queues one job per channel', async () => {
    await send(page);
    await waitTitle(page, '202 Accepted, queued for delivery');
    const status = await page.locator('#response-status').innerText();
    assert.match(status, /HTTP 202/);
    const response = await page.locator('#response-body').innerText();
    assert.match(response, /"status": "accepted"/);
    assert.match(await page.locator('#trace-list [data-stage="enqueue"]').innerText(), /2 jobs/);
    assert.equal(await page.locator('#job-list .job').count(), 2);
    assert.equal(await page.locator('#job-list .job[data-status="delivered"]').count(), 2);
    assert.match(await page.locator('#result').innerText(), /Inline first attempt: 2 delivered/);
    assert.equal(await page.locator('#sink-count').innerText(), '1');
    const sink = await page.locator('#sink-list').innerText();
    assert.match(sink, /Project enquiry/);
    assert.match(sink, /ada@example\.com/);
    if (shots) await page.screenshot({ path: `${shots}/desktop-success.png`, fullPage: true });
  });

  await step('webhook attempt shows a signed Standard Webhooks request', async () => {
    await page.locator('#job-list details.request-details summary').first().click();
    const request = await page.locator('#job-list details.request-details pre').first().innerText();
    assert.match(request, /POST https:\/\/hooks\.example\.com\/contact/);
    assert.match(request, /webhook-id: msg_/);
    assert.match(request, /webhook-timestamp: /);
    assert.match(request, /webhook-signature: v1,/);
    assert.match(request, /"type":"contact\.submitted"/);
  });

  await step('replay with the same key returns the stored 202 without new jobs', async () => {
    await page.getByRole('button', { name: 'Replay this request' }).click();
    await waitTitle(page, 'Idempotent replay, nothing new queued');
    assert.match(await page.locator('#response-status').innerText(), /HTTP 202/);
    assert.match(await page.locator('#response-headers').innerText(), /Idempotent-Replayed: true/);
    assert.equal(await page.locator('#job-list .job').count(), 2);
    assert.equal(await page.locator('#sink-count').innerText(), '1');
    const idempotency = page.locator('#trace-list [data-stage="idempotency"]');
    assert.equal(await idempotency.getAttribute('data-state'), 'note');
    assert.match(await idempotency.innerText(), /replay, stored 202/);
    assert.equal(await page.locator('#trace-list [data-stage="enqueue"]').getAttribute('data-state'), 'skipped');
  });

  await step('same key with different content returns 422 conflict', async () => {
    await page.getByRole('button', { name: 'Reuse key with changed message' }).click();
    await waitTitle(page, 'Idempotency key conflict');
    assert.match(await page.locator('#response-status').innerText(), /HTTP 422/);
    assert.match(await page.locator('#response-body').innerText(), /idempotency_key_reused/);
    assert.equal(await page.locator('#job-list .job').count(), 2);
    assert.equal(await page.locator('#sink-count').innerText(), '1');
  });

  await step('temporary failure retries with backoff and delivers on the next attempt', async () => {
    await page.click('#advance-10s');
    await fill(page, {
      name: 'Grace Sample',
      email: 'grace@example.org',
      subject: 'Retry check',
      message: 'First attempt fails on both channels, then succeeds.',
    });
    await chooseDownstream(page, 'flaky');
    await send(page);
    await waitTitle(page, '202 Accepted, queued for delivery');
    assert.match(await page.locator('#result').innerText(), /Inline first attempt: 0 delivered, 2 retrying, 0 dead-lettered/);
    assert.equal(await page.locator('#job-list .job[data-status="retrying"]').count(), 2);
    assert.equal(await page.locator('#sink-count').innerText(), '1');

    for (let round = 0; round < 3; round += 1) {
      if ((await page.locator('#job-list .job[data-status="delivered"]').count()) >= 4) break;
      await page.click('#advance-next');
      await waitIdle(page, '#advance-next');
    }
    assert.equal(await page.locator('#job-list .job[data-status="delivered"]').count(), 4);
    assert.equal(await page.locator('#sink-count').innerText(), '2');
    const latest = await page.locator('#job-list .job').last().innerText();
    assert.match(latest, /Attempt 1 .*retry/);
    assert.match(latest, /Attempt 2 .*delivered/);
  });

  await step('webhook 410 moves a job to dead letters and replay delivers it', async () => {
    await page.click('#advance-10s');
    await fill(page, {
      name: 'Noor Demo',
      email: 'noor@example.com',
      subject: 'Dead letter',
      message: 'The CRM webhook rejects this one permanently with 410.',
    });
    await chooseDownstream(page, 'webhook-410');
    await send(page);
    await waitTitle(page, '202 Accepted, queued for delivery');
    assert.match(await page.locator('#result').innerText(), /1 delivered, 0 retrying, 1 dead-lettered/);
    assert.equal(await page.locator('#dead-box').isVisible(), true);
    assert.equal(await page.locator('#dead-count').innerText(), '1');
    assert.match(await page.locator('#dead-box').innerText(), /crm/);
    assert.equal(await page.locator('#job-list .job[data-status="dead"]').count(), 1);
    assert.match(await page.locator('#job-list .job[data-status="dead"]').innerText(), /410/);
    assert.equal(await page.locator('#sink-count').innerText(), '3');

    await chooseDownstream(page, 'normal');
    await page.click('#replay-dead');
    await waitIdle(page, '#replay-dead');
    assert.match(await page.locator('#worker-status').innerText(), /Requeued 1 dead job/);
    assert.equal(await page.locator('#dead-box').isVisible(), false);
    await page.click('#run-worker');
    await waitIdle(page, '#run-worker');
    assert.equal(await page.locator('#job-list .job[data-status="dead"]').count(), 0);
    assert.equal(await page.locator('#job-list .job[data-status="delivered"]').count(), 6);
    assert.equal(await page.locator('#sink-count').innerText(), '3');
    assert.match(await page.locator('#job-list .job').last().innerText(), /delivered/);
  });

  await step('SSRF policy block goes to dead letters', async () => {
    await page.click('#advance-10m');
    await fill(page, {
      name: 'Iris Testcase',
      email: 'iris@example.org',
      subject: 'SSRF block',
      message: 'The webhook target resolves to a private address.',
    });
    await chooseDownstream(page, 'webhook-blocked');
    await send(page);
    await waitTitle(page, '202 Accepted, queued for delivery');
    assert.match(await page.locator('#result').innerText(), /1 delivered, 0 retrying, 1 dead-lettered/);
    assert.match(await page.locator('#job-list .job[data-status="dead"]').innerText(), /blocked by target policy/);
    assert.equal(await page.locator('#dead-box').isVisible(), true);
    assert.equal(await page.locator('#sink-count').innerText(), '4');
  });

  await step('all visible text meets 4.5:1 contrast', async () => {
    const bad = await page.evaluate(() => {
      const parse = (value) => {
        const match = /rgba?\(([^)]+)\)/.exec(value);
        if (!match) return null;
        const parts = match[1].split(/[,\s/]+/).filter(Boolean).map(Number);
        return { r: parts[0], g: parts[1], b: parts[2], a: parts[3] === undefined ? 1 : parts[3] };
      };
      const blend = (top, bottom) => ({
        r: top.r * top.a + bottom.r * (1 - top.a),
        g: top.g * top.a + bottom.g * (1 - top.a),
        b: top.b * top.a + bottom.b * (1 - top.a),
        a: 1,
      });
      const channel = (value) => {
        const n = value / 255;
        return n <= 0.03928 ? n / 12.92 : Math.pow((n + 0.055) / 1.055, 2.4);
      };
      const luminance = (color) => 0.2126 * channel(color.r) + 0.7152 * channel(color.g) + 0.0722 * channel(color.b);
      const ratio = (a, b) => {
        const one = luminance(a);
        const two = luminance(b);
        return (Math.max(one, two) + 0.05) / (Math.min(one, two) + 0.05);
      };
      const background = (element) => {
        const layers = [];
        let node = element;
        while (node) {
          const bg = parse(getComputedStyle(node).backgroundColor);
          if (bg && bg.a > 0) {
            layers.push(bg);
            if (bg.a >= 1) break;
          }
          node = node.parentElement;
        }
        let out = { r: 255, g: 255, b: 255, a: 1 };
        for (let i = layers.length - 1; i >= 0; i -= 1) out = blend(layers[i], out);
        return out;
      };
      const bad = [];
      for (const element of document.querySelectorAll('body *')) {
        if (!element.offsetParent || element.closest('[aria-hidden="true"]') || element.closest('.trap')) continue;
        if (element.disabled || element.closest('button:disabled')) continue;
        const rect = element.getBoundingClientRect();
        if (rect.bottom <= 0 || rect.right <= 0) continue;
        const style = getComputedStyle(element);
        if (style.visibility === 'hidden' || style.display === 'none' || Number(style.opacity) === 0) continue;
        const text = [...element.childNodes]
          .filter((node) => node.nodeType === Node.TEXT_NODE)
          .map((node) => node.textContent.trim())
          .join(' ')
          .trim();
        if (!text) continue;
        const fg = parse(style.color);
        if (!fg) continue;
        const bg = background(element);
        const color = fg.a < 1 ? blend(fg, bg) : fg;
        const value = ratio(color, bg);
        if (value < 4.5) {
          bad.push({
            tag: element.tagName,
            id: element.id,
            className: typeof element.className === 'string' ? element.className : '',
            text: text.slice(0, 40),
            ratio: Number(value.toFixed(2)),
            color: style.color,
          });
        }
      }
      return bad;
    });
    assert.deepEqual(bad, []);
  });

  await step('reduced motion disables the checking pulse and transitions', async () => {
    await page.evaluate(() => {
      document.querySelector('#verify').dataset.state = 'checking';
    });
    const normal = await page.evaluate(() => getComputedStyle(document.querySelector('.verify-icon')).animationName);
    assert.equal(normal, 'pulse');
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const motion = await page.evaluate(() => {
      const button = getComputedStyle(document.querySelector('#submit'));
      const icon = getComputedStyle(document.querySelector('.verify-icon'));
      return {
        duration: button.transitionDuration,
        buttonAnimation: button.animationName,
        iconAnimation: icon.animationName,
      };
    });
    assert.ok(/^0s(, 0s)*$/.test(motion.duration), 'transition duration was ' + motion.duration);
    assert.equal(motion.buttonAnimation, 'none');
    assert.equal(motion.iconAnimation, 'none');
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await page.evaluate(() => {
      document.querySelector('#verify').dataset.state = 'ready';
    });
  });

  await step('reset demo clears the queue, sink and trace', async () => {
    await page.click('#reset-demo');
    assert.equal(await page.locator('#queue-count').innerText(), '0');
    assert.equal(await page.locator('#sink-count').innerText(), '0');
    assert.equal(await page.locator('#response-empty').isVisible(), true);
    assert.equal(await page.locator('#trace-empty').isVisible(), true);
    assert.equal(await page.locator('#dead-box').isVisible(), false);
    assert.match(await page.locator('#clock-value').innerText(), /^\+0:0[0-1]$/);
    await page.waitForFunction(() => document.querySelector('#stamp-status').textContent.startsWith('Age'));
  });

  await step('rate limit scenario returns 429 and advancing the window clears it', async () => {
    await page.click('#advance-10s');
    await page.click('#fill-sample');
    await chooseScenario(page, 'rate-limit');
    await send(page);
    await waitTitle(page, 'Too many messages');
    assert.match(await page.locator('#response-status').innerText(), /HTTP 429/);
    assert.match(await page.locator('#response-body').innerText(), /"limit": "ip"/);
    assert.match(await page.locator('#trace-list [data-stage="rate_limit"]').innerText(), /blocked: ip/);
    assert.match(await page.locator('#limit-usage').innerText(), /IP 5 of 5/);
    assert.equal(await page.locator('#queue-count').innerText(), '0');
    await page.getByRole('button', { name: 'Advance clock 10 minutes' }).click();
    assert.match(await page.locator('#limit-usage').innerText(), /IP 0 of 5/);
    if (shots) await page.screenshot({ path: `${shots}/desktop-rate-limited.png`, fullPage: true });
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
    await page.keyboard.type('Keyboard check');
    await page.keyboard.press('Tab');
    await page.keyboard.type('Typed entirely with the keyboard.');
    await page.keyboard.press('Tab');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'submit');
    await page.waitForFunction(() => document.querySelector('#stamp-status').textContent.includes('ready'));
    await page.keyboard.press('Enter');
    await page.waitForFunction(
      () => document.querySelector('#result h3')?.textContent === '202 Accepted, queued for delivery',
    );
    assert.equal(await page.evaluate(() => document.activeElement.id), 'result');
  });

  await step('keyboard: every focusable control shows a focus ring', async () => {
    const missing = await page.evaluate(() => {
      const bad = [];
      const elements = [...document.querySelectorAll('a[href], button, input, textarea, [tabindex="0"]')].filter(
        (element) =>
          element.offsetParent &&
          element.tabIndex >= 0 &&
          !element.closest('[aria-hidden="true"]') &&
          !(element.tagName !== 'SUMMARY' && element.closest('details:not([open])')),
      );
      for (const element of elements) {
        element.focus();
        const style = getComputedStyle(element);
        if (style.outlineStyle === 'none' && style.boxShadow === 'none') {
          bad.push(element.id || element.textContent.trim().slice(0, 30));
        }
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
    await page.click('#advance-10s');
    await page.click('#fill-sample');
    await send(page);
    await waitTitle(page, '202 Accepted, queued for delivery');
    assert.equal(await page.locator('#sink-count').innerText(), '1');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= 390));
    await page.locator('#job-list details.request-details summary').first().click();
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= 390));
    await page.click('#advance-10s');
    await page.click('#fill-sample');
    await chooseDownstream(page, 'webhook-410');
    await send(page);
    assert.equal(await page.locator('#dead-box').isVisible(), true);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= 390));
    if (shots) await page.screenshot({ path: `${shots}/mobile-dead-letter.png`, fullPage: true });
  });

  await step('mobile: touch targets at least 44px tall', async () => {
    const small = await page.evaluate(() =>
      [
        ...document.querySelectorAll(
          'button, input[type=text]:not([tabindex="-1"]), input[type=email], textarea, .choice, summary',
        ),
      ]
        .filter((element) => element.offsetParent && !element.closest('[hidden]') && element.getBoundingClientRect().height < 44)
        .map((element) => element.id || element.textContent.trim().slice(0, 30)),
    );
    assert.deepEqual(small, []);
    assert.deepEqual(offOrigin, []);
  });

  await page.close();
}

// Additional pipeline scenarios.
{
  const { page, offOrigin, errors } = await open({ width: 1440, height: 900 });

  await step('filled honeypot under normal rules returns a fake 202 and queues nothing', async () => {
    await page.click('#advance-10s');
    await page.click('#fill-sample');
    await page.locator('#website').evaluate((input) => {
      input.value = 'http://spam.example';
      input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await send(page);
    await waitTitle(page, 'Accepted: honeypot trap, nothing queued');
    assert.match(await page.locator('#response-status').innerText(), /HTTP 202/);
    assert.match(await page.locator('#response-body').innerText(), /"status": "accepted"/);
    const honeypot = page.locator('#trace-list [data-stage="honeypot"]');
    assert.equal(await honeypot.getAttribute('data-state'), 'warning');
    assert.match(await honeypot.innerText(), /trap/);
    assert.equal(await page.locator('#queue-count').innerText(), '0');
    assert.equal(await page.locator('#sink-count').innerText(), '0');
    assert.equal(await page.evaluate(() => document.querySelector('#website').value), '');
  });

  await step('forced honeypot scenario returns a fake 202 and resets', async () => {
    await resetDemo(page);
    await page.click('#fill-sample');
    await chooseScenario(page, 'honeypot');
    await send(page);
    await waitTitle(page, 'Accepted: honeypot trap, nothing queued');
    assert.equal(await page.isChecked('input[name="scenario"][value="normal"]'), true);
    assert.equal(await page.locator('#queue-count').innerText(), '0');
  });

  await step('verification failure returns 403 after the token claim', async () => {
    await resetDemo(page);
    await page.click('#fill-sample');
    await chooseScenario(page, 'verify-fail');
    await send(page);
    await waitTitle(page, 'Verification failed');
    assert.match(await page.locator('#response-status').innerText(), /HTTP 403/);
    assert.equal(await page.locator('#trace-list [data-stage="token"]').getAttribute('data-state'), 'pass');
    const siteverify = page.locator('#trace-list [data-stage="siteverify"]');
    assert.equal(await siteverify.getAttribute('data-state'), 'blocked');
    assert.match(await siteverify.innerText(), /invalid-input-response/);
    assert.equal(await page.isChecked('input[name="scenario"][value="normal"]'), true);
    assert.equal(await page.locator('#queue-count').innerText(), '0');
  });

  await step('reused token is refused at the token claim', async () => {
    await resetDemo(page);
    await page.click('#fill-sample');
    await chooseScenario(page, 'reuse-token');
    await send(page);
    await waitTitle(page, 'Verification token already used');
    assert.match(await page.locator('#response-status').innerText(), /HTTP 409/);
    const tokenStage = page.locator('#trace-list [data-stage="token"]');
    assert.equal(await tokenStage.getAttribute('data-state'), 'blocked');
    assert.match(await tokenStage.innerText(), /token_reused/);
    assert.equal(await page.locator('#trace-list [data-stage="siteverify"]').getAttribute('data-state'), 'skipped');
    assert.equal(await page.isChecked('input[name="scenario"][value="normal"]'), true);
    assert.equal(await page.locator('#queue-count').innerText(), '0');
  });

  await step('mail channel down retries while the CRM webhook delivers', async () => {
    await resetDemo(page);
    await page.click('#fill-sample');
    await chooseDownstream(page, 'mail-down');
    await send(page);
    await waitTitle(page, '202 Accepted, queued for delivery');
    assert.match(await page.locator('#result').innerText(), /Inline first attempt: 1 delivered, 1 retrying, 0 dead-lettered/);
    assert.equal(await page.locator('#job-list .job[data-status="retrying"]').count(), 1);
    assert.equal(await page.locator('#job-list .job[data-status="delivered"]').count(), 1);
    assert.equal(await page.locator('#sink-count').innerText(), '0');
    const retrying = page.locator('#job-list .job[data-status="retrying"]');
    assert.match(await retrying.innerText(), /Simulated downstream failure/);
    assert.match(await retrying.innerText(), /Attempt 1 .*retry/);
    await page.click('#advance-next');
    await waitIdle(page, '#advance-next');
    assert.equal(await page.locator('#job-list .job[data-status="retrying"]').count(), 1);
    assert.match(await page.locator('#job-list .job[data-status="retrying"]').innerText(), /Attempt 2 .*retry/);
  });

  await step('5000-character message still conflicts on key reuse', async () => {
    await resetDemo(page);
    await fill(page, {
      name: 'Milo Synthetic',
      email: 'milo@example.net',
      subject: 'Boundary message',
      message: 'placeholder',
    });
    await page.locator('#message').evaluate((input) => {
      input.value = 'x'.repeat(5000);
      input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    assert.equal(await page.locator('#message-count').innerText(), '5000 / 5000');
    await send(page);
    await waitTitle(page, '202 Accepted, queued for delivery');
    await page.getByRole('button', { name: 'Reuse key with changed message' }).click();
    await waitTitle(page, 'Idempotency key conflict');
    assert.match(await page.locator('#response-status').innerText(), /HTTP 422/);
    assert.match(await page.locator('#response-body').innerText(), /idempotency_key_reused/);
  });

  await step('simulator exception clears the previous trace', async () => {
    await resetDemo(page);
    await page.click('#fill-sample');
    await send(page);
    await waitTitle(page, '202 Accepted, queued for delivery');
    assert.ok((await page.locator('#trace-list [data-state="pass"]').count()) > 0);
    await page.click('#advance-10s');
    await page.click('#fill-sample');
    const patched = await page.evaluate(() => {
      const original = crypto.subtle.sign;
      try {
        Object.defineProperty(crypto.subtle, 'sign', {
          configurable: true,
          value: () => Promise.reject(new Error('simulated crypto failure')),
        });
        window.__restoreSubtleSign = () => {
          Object.defineProperty(crypto.subtle, 'sign', { configurable: true, value: original });
        };
        return true;
      } catch (error) {
        return String(error);
      }
    });
    assert.equal(patched, true);
    await send(page);
    await waitTitle(page, 'Message not sent');
    assert.match(await page.locator('#response-status').innerText(), /No response/);
    assert.equal(await page.locator('#trace-list [data-state="pass"]').count(), 0);
    assert.equal(await page.locator('#trace-list [data-state="skipped"]').count(), 10);
    await page.evaluate(() => window.__restoreSubtleSign());
  });

  assert.deepEqual(offOrigin, []);
  assert.deepEqual(errors, []);
  await page.close();
}

await browser.close();
console.log(`\n${results.length} checks passed against ${base}`);
