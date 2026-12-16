// In-browser port of the gateway pipeline and delivery queue, used by the Pages simulation.
// It mirrors src/Gateway.php, src/RateLimiter.php, src/Security/*, src/Queue/* and
// src/Delivery/WebhookChannel.php. tests/conformance/sim.test.mjs runs it against the golden
// file produced by the PHP code (tests/conformance/expected.json), so the two cannot drift.
// No network: verification and downstream answers are scripted by the caller.

export const DEFAULTS = Object.freeze({
  maxBodyBytes: 16384,
  honeypotField: 'website',
  requireFormStamp: true,
  minFillSeconds: 3,
  maxFormAge: 7200,
  ipLimit: 5, ipWindow: 600,
  emailLimit: 3, emailWindow: 3600,
  tokenTtl: 86400,
  duplicateWindow: 86400,
  maxAttempts: 8, backoffBase: 30, backoffCap: 21600, leaseSeconds: 120,
  channels: [{ type: 'mail', name: 'mail' }],
});

const SNAKE = (k) => k.replace(/_([a-z])/g, (_, c) => c.toUpperCase());
/** Accepts the PHP config's snake_case keys as well as camelCase. */
export function config(overrides = {}) {
  const out = { ...DEFAULTS };
  for (const [k, v] of Object.entries(overrides)) out[SNAKE(k)] = v;
  return out;
}

// ---------------------------------------------------------------- crypto helpers
const enc = new TextEncoder();
const subtle = globalThis.crypto.subtle;

async function hmac(keyBytes, message) {
  const key = await subtle.importKey('raw', keyBytes, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
  return new Uint8Array(await subtle.sign('HMAC', key, enc.encode(message)));
}
const b64 = (bytes) => btoa(String.fromCharCode(...bytes));
const b64url = (bytes) => b64(bytes).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const hex = (bytes) => Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
export function randomHex(n) { return hex(globalThis.crypto.getRandomValues(new Uint8Array(n))); }

/** Constant-time comparison, as hash_equals(). */
function equals(a, b) {
  if (a.length !== b.length) return false;
  let diff = 0;
  for (let i = 0; i < a.length; i++) diff |= a.charCodeAt(i) ^ b.charCodeAt(i);
  return diff === 0;
}

// ---------------------------------------------------------------- FormStamp
export const MAX_SKEW = 30;
export async function issueStamp(key, now) {
  const payload = 'v1.' + now;
  return payload + '.' + b64url(await hmac(enc.encode(key), payload));
}
export async function checkStamp(stamp, key, now, minSeconds, maxAge) {
  const m = /^v1\.(\d{1,12})\.([A-Za-z0-9_-]{43})$/.exec(stamp);
  if (!m) return ['form_invalid', 0];
  if (!equals(b64url(await hmac(enc.encode(key), 'v1.' + m[1])), m[2])) return ['form_invalid', 0];
  const age = now - Number(m[1]);
  if (age < -MAX_SKEW) return ['form_invalid', 0];
  if (age < minSeconds) return ['form_too_fast', minSeconds - age];
  if (age > maxAge) return ['form_expired', 0];
  return ['ok', 0];
}

// ---------------------------------------------------------------- Standard Webhooks signature
export async function sign(secret, id, timestamp, body) {
  const key = secret.startsWith('whsec_') ? Uint8Array.from(atob(secret.slice(6)), (c) => c.charCodeAt(0)) : enc.encode(secret);
  return 'v1,' + b64(await hmac(key, `${id}.${timestamp}.${body}`));
}

// ---------------------------------------------------------------- Validator
const LIMITS = { name: [1, 100], email: [3, 254], subject: [0, 150], message: [10, 5000], token: [1, 2048] };
const REQUIRED = { name: 'Enter your name.', email: 'Enter your email address.', message: 'Enter a message.', token: 'Complete the verification check.' };
const phpTrim = (s) => s.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');
// Close to PHP's FILTER_VALIDATE_EMAIL for ordinary addresses; the server is the authority.
const EMAIL = /^[A-Za-z0-9.!#$%&'*+/=?^_`{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$/;

export function validate(input) {
  const clean = {};
  const errors = {};
  for (const [field, [min, max]] of Object.entries(LIMITS)) {
    const raw = input[field] ?? '';
    if (typeof raw !== 'string') { errors[field] = 'Must be text.'; continue; }
    const value = phpTrim(raw);
    const length = Array.from(value).length;
    const control = field === 'message' ? /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/ : /[\x00-\x1F\x7F]/;
    if (length === 0 && min > 0) errors[field] = REQUIRED[field] ?? 'This field is required.';
    else if (length < min) errors[field] = `Use at least ${min} characters.`;
    else if (length > max) errors[field] = `Use ${max} characters or fewer.`;
    else if (control.test(value)) errors[field] = field === 'message' ? 'Remove control characters.' : 'Use a single line without control characters.';
    clean[field] = value;
  }
  if (!errors.email && !EMAIL.test(clean.email ?? '')) errors.email = 'Enter an email address like name@example.com.';
  const key = input.idempotency_key ?? null;
  if (key !== null && key !== '') {
    if (typeof key !== 'string' || !/^[A-Za-z0-9_-]{16,64}$/.test(key)) errors.idempotency_key = 'Use 16-64 letters, digits, dashes or underscores.';
    else clean.idempotency_key = key;
  }
  return { clean, errors };
}

export function emailBucket(email) {
  const e = email.toLowerCase();
  const at = e.lastIndexOf('@');
  if (at < 0) return e;
  const local = e.slice(0, at);
  const plus = local.indexOf('+');
  return (plus <= 0 ? local : local.slice(0, plus)) + e.slice(at);
}

// ---------------------------------------------------------------- Backoff (FNV-1a, equal jitter)
export function fnv1a32(text) {
  let h = 0x811c9dc5;
  for (const byte of enc.encode(text)) { h ^= byte; h = Math.imul(h, 0x01000193) >>> 0; }
  return h >>> 0;
}
export function ceiling(cfg, attempt) {
  const exp = Math.min(Math.max(attempt - 1, 0), 30);
  return Math.min(cfg.backoffCap, cfg.backoffBase * 2 ** exp);
}
export function delay(cfg, jobId, attempt) {
  const c = ceiling(cfg, attempt);
  const half = Math.floor(c / 2);
  return c - half + (fnv1a32(`${jobId}:${attempt}`) % (half + 1));
}

// ---------------------------------------------------------------- SSRF policy (TargetPolicy::isPublic)
function parseV4(s) {
  const p = s.split('.');
  if (p.length !== 4 || p.some((x) => !/^\d{1,3}$/.test(x) || Number(x) > 255 || (x.length > 1 && x[0] === '0'))) return null;
  return p.map(Number);
}
function parseV6(s) {
  if (!s.includes(':')) return null;
  let tail = [];
  const v4 = /(\d+\.\d+\.\d+\.\d+)$/.exec(s);
  if (v4) {
    const b = parseV4(v4[1]);
    if (!b) return null;
    tail = b;
    s = s.slice(0, -v4[1].length) + '0:0';
  }
  const halves = s.split('::');
  if (halves.length > 2) return null;
  const groups = (h) => (h === '' ? [] : h.split(':'));
  const left = groups(halves[0]); const right = halves.length === 2 ? groups(halves[1]) : [];
  const missing = 8 - left.length - right.length;
  if ((halves.length === 1 && missing !== 0) || missing < 0) return null;
  const all = [...left, ...Array(halves.length === 2 ? missing : 0).fill('0'), ...right];
  if (all.some((g) => !/^[0-9a-f]{1,4}$/i.test(g))) return null;
  const bytes = all.flatMap((g) => { const n = parseInt(g, 16); return [n >> 8, n & 255]; });
  if (tail.length) bytes.splice(12, 4, ...tail);
  return bytes;
}
const packed = (ip) => parseV4(ip) ?? parseV6(ip);
function inCidr(cidr, bytes) {
  const [net, bitsText] = cidr.split('/');
  const n = packed(net);
  if (!n || n.length !== bytes.length) return false;
  const bits = Number(bitsText ?? n.length * 8);
  const whole = Math.floor(bits / 8);
  for (let i = 0; i < whole; i++) if (n[i] !== bytes[i]) return false;
  const rest = bits % 8;
  if (rest === 0) return true;
  const mask = (0xff << (8 - rest)) & 0xff;
  return (n[whole] & mask) === (bytes[whole] & mask);
}
const BLOCKED_V4 = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'];
const BLOCKED_V6 = ['::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8'];
export function isPublic(ip) {
  const b = packed(ip);
  if (!b) return false;
  if (b.length === 16) {
    const mapped = b.slice(0, 10).every((x) => x === 0) && b[10] === 255 && b[11] === 255;
    const nat64 = b[0] === 0 && b[1] === 0x64 && b[2] === 0xff && b[3] === 0x9b && b.slice(4, 12).every((x) => x === 0);
    if (mapped || nat64) return isPublic(b.slice(12).join('.'));
    return !BLOCKED_V6.some((c) => inCidr(c, b));
  }
  return !BLOCKED_V4.some((c) => inCidr(c, b));
}

// ---------------------------------------------------------------- the gateway
const STAGES = ['size', 'honeypot', 'stamp', 'validate', 'rate_limit', 'idempotency', 'token', 'siteverify', 'duplicate', 'enqueue'];
export { STAGES };

/**
 * One simulated gateway with its own store and virtual clock.
 * verify(token) -> { success, errorCodes } decides Turnstile; downstream(job, channel) -> answer
 * decides each delivery attempt: 'ok' | 'fail' for mail, or { status, retryAfter?, error?, policyBlocked? }.
 */
export class Gateway {
  constructor(cfg = config(), { stampKey = 'stamp-key-not-secret-0123456789', start = 1800000000 } = {}) {
    this.cfg = cfg;
    this.stampKey = stampKey;
    this.now = start;
    this.hits = new Map();          // bucket -> [timestamps]
    this.tokens = new Map();        // token -> expires_at
    this.submissions = [];          // { id, key, contentHash, fields, response, createdAt }
    this.jobs = [];                 // { id, submissionId, channel, status, attempts, nextAttemptAt, lockedUntil, lastError, log: [] }
    this.nextJobId = 1;
    this.verify = () => ({ success: true, errorCodes: [] });
  }

  advance(seconds) { this.now += seconds; }

  stamp(age = 10) { return issueStamp(this.stampKey, this.now - age); }

  /** Mirrors Gateway::submit(). Returns { status, body, headers, trace: [[stage, outcome]] }. */
  async submit(input, ip = '192.0.2.10', bodyBytes = JSON.stringify(input).length, idempotencyHeader = null) {
    const trace = [];
    const now = this.now;
    const stop = (stage, response, outcome) => {
      trace.push([stage, outcome ?? response.body.error ?? 'pass']);
      return { ...response, headers: response.headers ?? {}, trace };
    };
    const error = (status, code, message, extra = {}, headers = {}) => ({ status, body: { ok: false, error: code, message, ...extra }, headers });

    if (bodyBytes > this.cfg.maxBodyBytes) return stop('size', error(413, 'payload_too_large', 'The request is too large.'));
    trace.push(['size', 'pass']);

    const trap = input[this.cfg.honeypotField] ?? '';
    if (trap !== '') return stop('honeypot', this.accepted('sub_' + randomHex(12), 'auto-' + randomHex(8)), 'trap');
    trace.push(['honeypot', 'pass']);

    if (this.cfg.requireFormStamp) {
      const stamp = typeof input.form_stamp === 'string' ? input.form_stamp : '';
      const [verdict, wait] = await checkStamp(stamp, this.stampKey, now, this.cfg.minFillSeconds, this.cfg.maxFormAge);
      if (verdict !== 'ok') {
        const response = verdict === 'form_too_fast'
          ? error(400, verdict, 'That was quick. Wait a moment and send again.', { retry_after: wait }, { 'Retry-After': String(wait) })
          : verdict === 'form_expired'
            ? error(400, verdict, 'This form has expired. Reload the page and send again.')
            : error(400, verdict, 'This form could not be checked. Reload the page and send again.');
        return stop('stamp', response);
      }
    }
    trace.push(['stamp', 'pass']);

    if (idempotencyHeader !== null) input = { ...input, idempotency_key: idempotencyHeader.replace(/^[ \t"]+|[ \t"]+$/g, '') };
    const { clean, errors } = validate(input);
    if (Object.keys(errors).length) return stop('validate', { status: 422, body: { ok: false, error: 'validation', message: 'Some fields need attention.', fields: errors } });
    trace.push(['validate', 'pass']);

    const blocked = this.hit([
      { bucket: 'ip:' + ip, max: this.cfg.ipLimit, window: this.cfg.ipWindow },
      { bucket: 'email:' + emailBucket(clean.email), max: this.cfg.emailLimit, window: this.cfg.emailWindow },
    ]);
    if (blocked) {
      return stop('rate_limit', error(429, 'rate_limited', 'Too many messages. Try again later.', { limit: blocked.rule, retry_after: blocked.retryAfter }, { 'Retry-After': String(blocked.retryAfter) }), blocked.rule);
    }
    trace.push(['rate_limit', 'pass']);

    const contentHash = [clean.email.toLowerCase(), clean.name, clean.subject, clean.message].join('\0');
    const explicitKey = clean.idempotency_key ?? null;
    if (explicitKey !== null) {
      const replay = this.replay(explicitKey, contentHash);
      if (replay) return stop('idempotency', replay, replay.status === 422 ? 'idempotency_key_reused' : 'replay');
    }
    trace.push(['idempotency', 'pass']);

    for (const [t, exp] of this.tokens) if (exp <= now) this.tokens.delete(t);
    if (this.tokens.has(clean.token)) return stop('token', error(409, 'token_reused', 'This verification token was already used. Complete the check again.'));
    this.tokens.set(clean.token, now + this.cfg.tokenTtl);
    trace.push(['token', 'pass']);

    const verdict = this.verify(clean.token);
    if (!verdict.success) {
      const codes = verdict.errorCodes;
      const response = codes.includes('timeout-or-duplicate')
        ? error(409, 'token_reused', 'This verification token was already used. Complete the check again.')
        : codes.includes('verifier-unavailable')
          ? error(503, 'verification_unavailable', 'Verification is unavailable right now. Try again in a minute.', {}, { 'Retry-After': '30' })
          : error(403, 'verification_failed', 'Verification failed. Complete the check again.');
      return stop('siteverify', response, codes.join(','));
    }
    trace.push(['siteverify', 'pass']);

    if (this.submissions.some((s) => s.contentHash === contentHash && s.createdAt > now - this.cfg.duplicateWindow)) {
      return stop('duplicate', error(409, 'content_duplicate', 'This message was already sent.'));
    }
    trace.push(['duplicate', 'pass']);

    const id = 'sub_' + randomHex(12);
    const key = explicitKey ?? 'auto-' + randomHex(8);
    const response = this.accepted(id, key);
    const { token, idempotency_key, ...fields } = clean;
    this.submissions.push({ id, key, contentHash, fields, response: structuredClone(response.body), createdAt: now });
    for (const c of this.cfg.channels) {
      this.jobs.push({ id: this.nextJobId++, submissionId: id, channel: c.name, status: 'queued', attempts: 0, nextAttemptAt: now, lockedUntil: null, lastError: null, deliveredAt: null, log: [] });
    }
    return stop('enqueue', response, `${this.cfg.channels.length} jobs`);
  }

  accepted(id, key) {
    return {
      status: 202,
      body: {
        ok: true, status: 'accepted', submission_id: id, idempotency_key: key,
        deliveries: this.cfg.channels.map((c) => ({ channel: c.name, status: 'queued' })),
        message: 'Thanks, your message was received.',
      },
    };
  }

  replay(key, contentHash) {
    const row = this.submissions.find((s) => s.key === key);
    if (!row) return null;
    if (row.contentHash !== contentHash) {
      return { status: 422, body: { ok: false, error: 'idempotency_key_reused', message: 'This idempotency key was already used for a different message.' } };
    }
    return { status: 202, body: structuredClone(row.response), headers: { 'Idempotent-Replayed': 'true' } };
  }

  /** Sliding-window log over several rules; all record or none (RateLimiter::hit). */
  hit(rules) {
    const now = this.now;
    let blocked = null;
    for (const r of rules) {
      const hits = (this.hits.get(r.bucket) ?? []).filter((at) => at > now - r.window);
      this.hits.set(r.bucket, hits);
      if (hits.length >= r.max) {
        const retry = hits[hits.length - r.max] + r.window - now;
        if (!blocked || retry > blocked.retryAfter) blocked = { rule: r.bucket.split(':')[0], retryAfter: Math.max(1, retry) };
      }
    }
    if (!blocked) for (const r of rules) this.hits.get(r.bucket).push(now);
    return blocked;
  }

  usage(ip, email) {
    const now = this.now;
    const count = (bucket, window) => (this.hits.get(bucket) ?? []).filter((at) => at > now - window).length;
    return {
      ip: count('ip:' + ip, this.cfg.ipWindow),
      email: email ? count('email:' + emailBucket(email), this.cfg.emailWindow) : 0,
    };
  }

  // ------------------------------------------------------------ queue + worker
  claim(limit, submissionId = null) {
    const now = this.now;
    const due = this.jobs
      .filter((j) => ((j.status === 'queued' && j.nextAttemptAt <= now) || (j.status === 'delivering' && j.lockedUntil < now)) && (submissionId === null || j.submissionId === submissionId))
      .sort((a, b) => a.nextAttemptAt - b.nextAttemptAt || a.id - b.id)
      .slice(0, limit);
    const claimed = [];
    for (const j of due) {
      if (j.status === 'delivering' && j.attempts >= this.cfg.maxAttempts) {
        Object.assign(j, { status: 'dead', lockedUntil: null, lastError: 'worker lost the lease on the final attempt' });
        continue;
      }
      Object.assign(j, { status: 'delivering', attempts: j.attempts + 1, lockedUntil: now + this.cfg.leaseSeconds });
      claimed.push(j);
    }
    return claimed;
  }

  /** Worker::runOnce(). downstream(job, channelConfig) returns the scripted answer for one attempt. */
  async runOnce(downstream, limit = 20, submissionId = null) {
    const tally = { delivered: 0, retry: 0, dead: 0 };
    for (const job of this.claim(limit, submissionId)) {
      const outcome = await this.attempt(job, downstream);
      tally[outcome]++;
    }
    return tally;
  }

  async attempt(job, downstream) {
    const now = this.now;
    const channel = this.cfg.channels.find((c) => c.name === job.channel);
    let failure;
    let httpStatus = null;
    let request = null;
    if (!channel) failure = { message: `channel '${job.channel}' is no longer configured`, permanent: true };
    else {
      const deliveryId = await this.deliveryId(job);
      if (channel.type === 'webhook') request = await this.webhookRequest(job, channel, deliveryId);
      const answer = downstream(job, channel);
      if (channel.type === 'mail') {
        if (answer !== 'ok') failure = { message: 'Simulated downstream failure.', permanent: false };
      } else {
        httpStatus = answer.status || null;
        failure = classify(answer);
      }
    }
    const entry = { attempt: job.attempts, at: now, request, httpStatus };
    if (!failure) {
      Object.assign(job, { status: 'delivered', lockedUntil: null, lastError: null, deliveredAt: now });
      job.log.push({ ...entry, outcome: 'delivered', error: null });
      return 'delivered';
    }
    if (failure.permanent || job.attempts >= this.cfg.maxAttempts) {
      const reason = failure.permanent ? failure.message : `${failure.message} (gave up after ${job.attempts} attempts)`;
      Object.assign(job, { status: 'dead', lockedUntil: null, lastError: reason });
      job.log.push({ ...entry, outcome: 'dead', error: failure.message });
      return 'dead';
    }
    let wait = delay(this.cfg, job.id, job.attempts);
    if (failure.retryAfter != null) wait = Math.max(wait, Math.min(failure.retryAfter, this.cfg.backoffCap));
    Object.assign(job, { status: 'queued', lockedUntil: null, nextAttemptAt: now + wait, lastError: failure.message });
    job.log.push({ ...entry, outcome: 'retry', error: failure.message, wait });
    return 'retry';
  }

  replayDead() {
    let n = 0;
    for (const j of this.jobs) if (j.status === 'dead') { Object.assign(j, { status: 'queued', attempts: 0, nextAttemptAt: this.now }); n++; }
    return n;
  }

  async deliveryId(job) {
    const digest = new Uint8Array(await subtle.digest('SHA-256', enc.encode(`${job.submissionId}/${job.channel}`)));
    return 'msg_' + hex(digest).slice(0, 24);
  }

  /** The exact request a webhook attempt sends (body + Standard Webhooks headers). */
  async webhookRequest(job, channel, deliveryId) {
    const sub = this.submissions.find((s) => s.id === job.submissionId);
    const iso = (t) => new Date(t * 1000).toISOString().replace(/\.\d{3}Z$/, 'Z');
    const body = JSON.stringify({
      type: 'contact.submitted',
      timestamp: iso(this.now),
      data: { submission_id: sub.id, created_at: iso(sub.createdAt), ...sub.fields },
    });
    const headers = { 'content-type': 'application/json' };
    if (channel.secret) {
      Object.assign(headers, { 'webhook-id': deliveryId, 'webhook-timestamp': String(this.now), 'webhook-signature': await sign(channel.secret, deliveryId, this.now, body) });
    }
    return { url: channel.url, headers, body };
  }

  stats() {
    const s = { queued: 0, retrying: 0, delivering: 0, delivered: 0, dead: 0 };
    for (const j of this.jobs) s[j.status === 'queued' && j.attempts > 0 ? 'retrying' : j.status]++;
    return s;
  }
}

/** WebhookChannel::deliver() classification. Returns null on success, else a failure record. */
export function classify(answer) {
  const status = answer.status ?? 0;
  if (status >= 200 && status < 300) return null;
  if (status === 0) return { message: answer.error ?? 'no response', permanent: Boolean(answer.policyBlocked) };
  if (status >= 300 && status < 400) return { message: `HTTP ${status}: redirects are not followed; point the channel at the final URL`, permanent: true };
  const retryable = status >= 500 || [408, 425, 429].includes(status);
  return { message: `HTTP ${status}`, permanent: !retryable, retryAfter: answer.retryAfter ?? null };
}
