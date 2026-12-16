// Runs tests/conformance/scenarios.json through the browser simulator (web/sim/gateway.js) and
// compares every step with expected.json, which the PHP implementation produced.
// Usage: node tests/conformance/sim.test.mjs   (exit 1 on any difference)
import { readFileSync } from 'node:fs';
import { isDeepStrictEqual } from 'node:util';
import { Gateway, config, issueStamp, isPublic, delay } from '../../web/sim/gateway.js';

const dir = new URL('.', import.meta.url);
const input = JSON.parse(readFileSync(new URL('scenarios.json', dir)));
const expected = JSON.parse(readFileSync(new URL('expected.json', dir)));
const STAMP_KEY = 'stamp-key-not-secret-0123456789';
const START = 1800000000;

async function run(cfgRaw, steps) {
  const g = new Gateway(config(cfgRaw), { stampKey: STAMP_KEY, start: START });
  let nextVerdict = 'pass';
  g.verify = () => {
    const v = nextVerdict;
    nextVerdict = 'pass';
    return {
      fail: { success: false, errorCodes: ['invalid-input-response'] },
      spent: { success: false, errorCodes: ['timeout-or-duplicate'] },
      unavailable: { success: false, errorCodes: ['verifier-unavailable'] },
    }[v] ?? { success: true, errorCodes: [] };
  };
  const out = [];
  for (const step of steps) {
    if ('advance' in step) { g.advance(step.advance); out.push({ now: g.now - START }); continue; }
    if ('crash' in step) { out.push({ claimed: g.claim(10).length }); continue; }
    if ('replay_dead' in step) { out.push({ requeued: g.replayDead() }); continue; }
    if ('submit' in step) {
      const s = { ...step.submit };
      const age = 'stamp_age' in s ? s.stamp_age : 10;
      const stamp = age === null ? '' : age === 'forged' ? `v1.${g.now - 60}.${'A'.repeat(43)}` : await issueStamp(STAMP_KEY, g.now - age);
      nextVerdict = s.verdict ?? 'pass';
      const ip = s.ip ?? '192.0.2.10';
      for (const k of ['stamp_age', 'verdict', 'ip']) delete s[k];
      // Same key order as the PHP payload, so the byte count matches too.
      const payload = { form_stamp: stamp, ...s, ...Object.fromEntries(Object.entries({ name: 'Ada Example', email: 'ada@example.com', subject: 'Project enquiry', message: 'Hello, I would like to talk about a project.' }).filter(([k]) => !(k in s))) };
      const r = await g.submit(payload, ip);
      const o = { status: r.status, code: r.body.error ?? r.body.status, trace: r.trace.map(([a, b]) => `${a}:${b}`).join(' ') };
      if (r.body.retry_after != null) o.retry_after = r.body.retry_after;
      if (r.body.limit != null) o.limit = r.body.limit;
      if (r.body.fields) o.fields = Object.keys(r.body.fields);
      if (r.headers['Idempotent-Replayed']) o.replayed = r.headers['Idempotent-Replayed'];
      out.push(o);
      continue;
    }
    if ('worker' in step) {
      const scripts = { mail: [...(step.worker.mail ?? ['ok'])], crm: [...(step.worker.crm ?? [200])] };
      const take = (q) => (q.length > 1 ? q.shift() : q[0]);
      const tally = await g.runOnce((job, channel) => {
        if (channel.type === 'mail') return take(scripts.mail);
        const a = take(scripts.crm);
        if (a === 'blocked') return { status: 0, error: 'blocked by target policy: resolves to non-public address 10.0.0.5', policyBlocked: true };
        if (a === 0) return { status: 0, error: 'connection timed out' };
        if (Array.isArray(a)) return { status: a[0], retryAfter: a[1] };
        return { status: a };
      });
      out.push({ tally, jobs: g.jobs.map((j) => [j.id, j.channel, j.status, j.attempts, j.status === 'queued' ? j.nextAttemptAt - g.now : null, j.lastError]) });
      continue;
    }
    throw new Error('unknown step ' + JSON.stringify(step));
  }
  return out;
}

let failures = 0;
let checks = 0;
for (const s of input.scenarios) {
  const got = await run({ ...input.defaults, ...(s.config ?? {}) }, s.steps);
  const want = expected.scenarios[s.name];
  got.forEach((step, i) => {
    checks++;
    if (!isDeepStrictEqual(step, want[i])) {
      failures++;
      console.log(`FAIL ${s.name} step ${i + 1}\n  php: ${JSON.stringify(want[i])}\n  js:  ${JSON.stringify(step)}`);
    }
  });
  if (got.length !== want.length) { failures++; console.log(`FAIL ${s.name}: ${got.length} steps vs ${want.length}`); }
}
for (const ip of input.addresses) {
  checks++;
  if (isPublic(ip) !== expected.addresses[ip]) { failures++; console.log(`FAIL isPublic(${ip}) js=${isPublic(ip)} php=${expected.addresses[ip]}`); }
}
const cfg = config();
for (const [key, want] of Object.entries(expected.backoff)) {
  checks++;
  const [job, attempt] = key.split(':').map(Number);
  if (delay(cfg, job, attempt) !== want) { failures++; console.log(`FAIL backoff ${key} js=${delay(cfg, job, attempt)} php=${want}`); }
}
console.log(`${checks - failures}/${checks} conformance checks match the PHP golden file`);
process.exit(failures ? 1 : 0);
