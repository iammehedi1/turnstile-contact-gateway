import { Gateway, config, STAGES, validate, randomHex } from './sim/gateway.js';

const IP = '192.0.2.10';
const STAMP_KEY = 'stamp-key-not-secret-0123456789';
const START = 1800000000;
const CFG = config({
  channels: [
    { type: 'mail', name: 'mail' },
    {
      type: 'webhook',
      name: 'crm',
      url: 'https://hooks.example.com/contact',
      format: 'json',
      secret: 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw',
    },
  ],
});
const FIELDS = ['name', 'email', 'subject', 'message'];
const STAGE_LABELS = {
  size: 'Payload size',
  honeypot: 'Honeypot',
  stamp: 'Form stamp',
  validate: 'Validation',
  rate_limit: 'Rate limit',
  idempotency: 'Idempotency',
  token: 'Token claim',
  siteverify: 'Turnstile siteverify',
  duplicate: 'Duplicate content',
  enqueue: 'Enqueue',
};
const SAMPLES = [
  ['Ada Example', 'ada@example.com', 'Project enquiry', 'Hello, I would like to talk about a small website project next month.'],
  ['Grace Sample', 'grace@example.org', 'Speaking invitation', 'Would you be free to give a short talk at our meetup in the spring?'],
  ['Alan Placeholder', 'alan@example.net', '', 'Quick question about the contact gateway: does it run on shared hosting?'],
  ['Noor Demo', 'noor@example.com', 'Plugin question', 'We relay through the WordPress shortcode and want to confirm the signed webhook behaviour.'],
  ['Iris Testcase', 'iris@example.org', 'Retry behaviour', 'If the CRM webhook returns 503 for a while, how long does the queue keep retrying?'],
  ['Milo Synthetic', 'milo@example.net', 'Queue stats', 'Does the worker lease expire if a delivery attempt crashes halfway through?'],
];

const $ = (id) => document.getElementById(id);
const form = $('contact-form');
const result = $('result');
const submitBtn = $('submit');

let gateway;
let openedAt = Date.now();
let manualAdvance = 0;
let busy = false;
let sampleIndex = 0;
let token = null;
let lastToken = null;
let draftKey = null;
let formStamp = null;
let verifyFailure = false;
let lastAccepted = null;
let sinkRenderSeq = 0;

function newToken() {
  return 'sim.' + randomHex(6);
}
function newKey() {
  return 'k-' + randomHex(12);
}
function makeGateway() {
  const g = new Gateway(CFG, { stampKey: STAMP_KEY, start: START });
  g.verify = () =>
    verifyFailure
      ? { success: false, errorCodes: ['invalid-input-response'] }
      : { success: true, errorCodes: [] };
  return g;
}
function syncClock() {
  const elapsed = Math.floor((Date.now() - openedAt) / 1000) + manualAdvance;
  const now = START + elapsed;
  if (now > gateway.now) gateway.now = now;
}
function pad(n) {
  return String(n).padStart(2, '0');
}
function fmtElapsed(seconds) {
  const s = Math.max(0, Math.floor(seconds));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const sec = s % 60;
  return h ? `${h}:${pad(m)}:${pad(sec)}` : `${m}:${pad(sec)}`;
}
function duration(seconds) {
  const s = Math.max(0, Math.round(seconds));
  if (s < 60) return `${s} s`;
  const m = Math.floor(s / 60);
  const rest = s % 60;
  if (m < 60) return rest ? `${m} min ${rest} s` : `${m} min`;
  const h = Math.floor(m / 60);
  const mr = m % 60;
  return mr ? `${h} h ${mr} min` : `${h} h`;
}
function code(text) {
  const node = document.createElement('code');
  node.textContent = text;
  return node;
}
function para(...parts) {
  const p = document.createElement('p');
  for (const part of parts) p.append(part instanceof Node ? part : document.createTextNode(String(part)));
  return p;
}

function updateCounter() {
  $('message-count').textContent = Array.from(form.elements.message.value).length + ' / 5000';
}

function stampTimestamp(stamp) {
  const m = /^v1\.(\d{1,12})\./.exec(stamp || '');
  return m ? Number(m[1]) : null;
}

function updateClockView() {
  syncClock();
  $('clock-value').textContent = '+' + fmtElapsed(gateway.now - START);
  $('token-preview').textContent = token || 'none';
  $('stamp-preview').textContent = formStamp || 'none';

  const email = form.elements.email ? form.elements.email.value.trim() : '';
  const usage = gateway.usage(IP, email);
  $('limit-usage').textContent = `IP ${usage.ip} of ${CFG.ipLimit} in 10 min, email ${usage.email} of ${CFG.emailLimit} in 1 h`;

  const ts = stampTimestamp(formStamp);
  const age = ts === null ? null : gateway.now - ts;
  let stampText;
  if (age === null) stampText = 'No form stamp.';
  else if (age < 0) stampText = 'Stamp timestamp is ahead of the simulated clock.';
  else if (age < CFG.minFillSeconds) {
    stampText = `Age ${age} s, minimum fill needs ${CFG.minFillSeconds} s (advance the clock to submit).`;
  } else if (age > CFG.maxFormAge) {
    stampText = `Age ${age} s, stamp expired after ${CFG.maxFormAge} s.`;
  } else {
    stampText = `Age ${age} s, ready and valid for ${duration(CFG.maxFormAge - age)}.`;
  }
  $('stamp-status').textContent = stampText;

  document.querySelectorAll('[data-next-at]').forEach((node) => {
    const at = Number(node.dataset.nextAt);
    const left = Math.max(0, at - gateway.now);
    node.textContent = left <= 0 ? 'due now' : `in ${duration(left)}`;
  });
}

function showFieldError(field, message) {
  const el = $(field + '-error');
  if (!el) return;
  el.textContent = message || '';
  el.hidden = !message;
  const input = form.elements[field];
  if (input) {
    if (message) input.setAttribute('aria-invalid', 'true');
    else input.removeAttribute('aria-invalid');
  }
}
function clearFieldErrors() {
  FIELDS.concat('token').forEach((field) => showFieldError(field, null));
}

function panel(tone, title, parts, actions) {
  result.className = 'result result-' + tone;
  result.replaceChildren();
  const h = document.createElement('h3');
  h.textContent = title;
  const body = document.createElement('div');
  body.className = 'result-body';
  for (const part of parts) {
    if (part instanceof Node) body.append(part);
    else {
      const p = document.createElement('p');
      p.textContent = String(part);
      body.append(p);
    }
  }
  result.append(h, body);
  if (actions && actions.length) {
    const row = document.createElement('div');
    row.className = 'result-actions';
    actions.forEach((action, index) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'btn ' + (index === 0 ? 'btn-secondary' : 'btn-quiet');
      button.textContent = action[0];
      button.addEventListener('click', action[1]);
      row.append(button);
    });
    result.append(row);
  }
  result.hidden = false;
  result.focus();
}

function validationList(fields) {
  const list = document.createElement('ul');
  for (const field of Object.keys(fields)) {
    const li = document.createElement('li');
    const link = document.createElement('a');
    const target = form.elements[field];
    link.href = '#' + (target ? field : 'verify');
    link.textContent = fields[field];
    link.addEventListener('click', (event) => {
      event.preventDefault();
      const input = form.elements[field];
      if (input) input.focus();
      else submitBtn.focus();
    });
    li.append(link);
    list.append(li);
  }
  return list;
}

function setBusy(on) {
  busy = on;
  submitBtn.disabled = on;
  submitBtn.textContent = on ? 'Sending...' : 'Send message';
  form.setAttribute('aria-busy', on ? 'true' : 'false');
  $('verify').dataset.state = on ? 'checking' : 'ready';
  $('verify-status').textContent = on ? 'Checking simulated token' : 'Simulated check ready';
  ['run-worker', 'advance-next', 'replay-dead'].forEach((id) => {
    const button = $(id);
    if (button) button.disabled = on;
  });
  result.querySelectorAll('button').forEach((button) => {
    button.disabled = on;
  });
}

function showResponse(res) {
  $('response-empty').hidden = true;
  $('response-box').hidden = false;
  const base = res.status ? `HTTP ${res.status}` : 'No response';
  $('response-status').textContent = base + ' (simulated)';
  const headers = Object.entries(res.headers || {});
  const headerNode = $('response-headers');
  if (headers.length) {
    headerNode.hidden = false;
    headerNode.textContent = 'Headers: ' + headers.map(([name, value]) => `${name}: ${value}`).join(', ');
  } else {
    headerNode.hidden = true;
    headerNode.textContent = '';
  }
  $('response-body').textContent = JSON.stringify(res.body, null, 2);
}

function traceView(stage, outcome) {
  if (outcome === null || outcome === undefined) return { state: 'skipped', text: 'not reached' };
  if (stage === 'enqueue') return { state: 'pass', text: String(outcome) };
  if (stage === 'honeypot' && outcome === 'trap') return { state: 'warning', text: 'trap, fake 202' };
  if (stage === 'idempotency' && outcome === 'replay') return { state: 'note', text: 'replay, stored 202' };
  if (outcome === 'pass') return { state: 'pass', text: 'pass' };
  return { state: 'blocked', text: 'blocked: ' + String(outcome) };
}

function renderTrace(res) {
  const seen = new Map(res.trace || []);
  $('trace-empty').hidden = true;
  const list = $('trace-list');
  list.replaceChildren();
  for (const stage of STAGES) {
    const executed = seen.has(stage);
    const outcome = executed ? seen.get(stage) : null;
    const view = traceView(stage, outcome);
    const li = document.createElement('li');
    li.className = 'trace-step';
    li.dataset.stage = stage;
    li.dataset.state = view.state;
    li.dataset.outcome = executed ? String(outcome) : 'not-reached';
    const name = document.createElement('span');
    name.className = 'trace-name';
    name.textContent = STAGE_LABELS[stage] || stage;
    const value = document.createElement('span');
    value.className = 'trace-outcome';
    value.textContent = view.text;
    li.append(name, value);
    list.append(li);
  }
}

function renderResult(res, tally) {
  const body = res.body || {};
  const headers = res.headers || {};
  const isReplay = headers['Idempotent-Replayed'] === 'true';
  const isHoneypot = (res.trace || []).some(([stage, outcome]) => stage === 'honeypot' && outcome === 'trap');

  if (body.ok && body.status === 'accepted') {
    if (isHoneypot) {
      return panel(
        'info',
        'Accepted: honeypot trap, nothing queued',
        [para('The honeypot field was filled, so the gateway returned a fake 202 without storing a submission or queueing a job. Trace: ', code('honeypot: trap'), '.')],
        [],
      );
    }
    if (isReplay) {
      const actions = lastAccepted ? [['Reuse key with changed message', conflictAccepted]] : [];
      return panel(
        'info',
        'Idempotent replay, nothing new queued',
        [para('Idempotency-Key ', code(body.idempotency_key), ' matched the stored submission. The gateway returned its stored 202 with ', code('Idempotent-Replayed: true'), '; no new job was created.')],
        actions,
      );
    }
    const channels = (body.deliveries || []).map((delivery) => delivery.channel).join(' and ');
    const parts = [
      para('Stored as ', code(body.submission_id), ' with one queued job per channel (', channels || 'none', '). Idempotency-Key ', code(body.idempotency_key), '.'),
    ];
    if (tally) {
      parts.push(para(`Inline first attempt: ${tally.delivered} delivered, ${tally.retry} retrying, ${tally.dead} dead-lettered.`));
    }
    return panel('success', '202 Accepted, queued for delivery', parts, [
      ['Replay this request', replayAccepted],
      ['Reuse key with changed message', conflictAccepted],
    ]);
  }

  switch (body.error) {
    case 'validation': {
      clearFieldErrors();
      const fields = body.fields || {};
      Object.keys(fields).forEach((field) => showFieldError(field, fields[field]));
      const count = Object.keys(fields).length;
      return panel('error', count === 1 ? 'Fix 1 field' : `Fix ${count} fields`, [validationList(fields)], []);
    }
    case 'rate_limited': {
      const scope = body.limit === 'email' ? 'per-email' : 'per-IP';
      const seconds = body.limit === 'email' ? 3600 : 600;
      return panel(
        'warning',
        'Too many messages',
        [para(`This visitor reached the ${scope} limit. Try again in ${duration(body.retry_after)}. Nothing was queued.`)],
        [[`Advance clock ${body.limit === 'email' ? '1 hour' : '10 minutes'}`, () => advanceClock(seconds)]],
      );
    }
    case 'idempotency_key_reused': {
      const actions = lastAccepted ? [['Replay the original request', replayAccepted]] : [];
      return panel('error', 'Idempotency key conflict', [para(body.message || 'This idempotency key was already used for a different message.')], actions);
    }
    case 'token_reused':
      return panel('warning', 'Verification token already used', [para(body.message || 'This verification token was already used.')], []);
    case 'content_duplicate':
      return panel('warning', 'Duplicate content', [para(body.message || 'This message was already sent.')], []);
    case 'verification_failed':
      return panel('error', 'Verification failed', [para(body.message || 'Verification failed.')], []);
    case 'verification_unavailable':
      return panel('warning', 'Verification unavailable', [para(body.message || 'Verification is unavailable.')], []);
    case 'form_too_fast':
      return panel(
        'warning',
        'Submitted too fast',
        [para(body.message || 'That was quick.', ' Try again in ', code(String(body.retry_after ?? 0)), ' s or advance the simulated clock.')],
        [['Advance clock 10 seconds', () => advanceClock(10)]],
      );
    case 'form_expired':
      return panel('error', 'Form expired', [para(body.message || 'This form has expired.')], []);
    case 'form_invalid':
      return panel('error', 'Form could not be checked', [para(body.message || 'This form could not be checked.')], []);
    case 'payload_too_large':
      return panel('error', 'Payload too large', [para(body.message || 'The request is too large.')], []);
    default:
      return panel('error', 'Message not sent', [para(body.message || 'Something went wrong. Please try again.')], []);
  }
}

function statChip(label, value, state) {
  const chip = document.createElement('span');
  chip.className = 'stat';
  if (state) chip.dataset.state = state;
  const name = document.createElement('span');
  name.textContent = label;
  const count = document.createElement('strong');
  count.textContent = String(value ?? 0);
  chip.append(name, count);
  return chip;
}

function jobNode(job) {
  const li = document.createElement('li');
  li.className = 'job';
  li.dataset.jobId = String(job.id);
  const displayStatus = job.status === 'queued' && job.attempts > 0 ? 'retrying' : job.status;
  li.dataset.status = displayStatus;

  const head = document.createElement('div');
  head.className = 'job-head';
  const id = document.createElement('span');
  id.className = 'job-id';
  id.textContent = '#' + job.id;
  const channel = document.createElement('strong');
  channel.className = 'job-channel';
  channel.textContent = job.channel;
  const badge = document.createElement('span');
  badge.className = 'badge';
  badge.dataset.status = displayStatus;
  badge.textContent = displayStatus;
  head.append(id, channel, badge);
  li.append(head);

  const sub = gateway.submissions.find((row) => row.id === job.submissionId);
  const meta = document.createElement('p');
  meta.className = 'job-meta';
  const deliveredPart = typeof job.deliveredAt === 'number' ? `, delivered at t+${fmtElapsed(job.deliveredAt - START)}` : '';
  meta.textContent = `${sub ? 'submission ' + sub.id : job.submissionId}, attempts ${job.attempts}${deliveredPart}`;
  li.append(meta);

  if (displayStatus === 'queued' || displayStatus === 'retrying') {
    const next = document.createElement('p');
    next.className = 'job-meta';
    next.append('Next attempt ');
    const span = document.createElement('span');
    span.dataset.nextAt = String(job.nextAttemptAt);
    const left = Math.max(0, job.nextAttemptAt - gateway.now);
    span.textContent = left <= 0 ? 'due now' : `in ${duration(left)}`;
    next.append(span);
    li.append(next);
  }
  if (job.lastError && (displayStatus === 'retrying' || displayStatus === 'dead')) {
    const error = document.createElement('p');
    error.className = 'job-error';
    error.textContent = job.lastError;
    li.append(error);
  }

  if (job.log.length) {
    const list = document.createElement('ol');
    list.className = 'attempts';
    for (const entry of job.log) {
      const item = document.createElement('li');
      item.className = 'attempt';
      item.dataset.outcome = entry.outcome;
      let line = `Attempt ${entry.attempt} at t+${fmtElapsed(entry.at - START)}: ${entry.outcome}`;
      if (entry.httpStatus !== null && entry.httpStatus !== undefined) line += `, HTTP ${entry.httpStatus}`;
      if (entry.wait !== null && entry.wait !== undefined) line += `, retry in ${duration(entry.wait)}`;
      if (entry.error) line += ` (${entry.error})`;
      item.textContent = line;
      list.append(item);
    }
    li.append(list);

    job.log
      .filter((entry) => entry.request)
      .forEach((entry) => {
        const details = document.createElement('details');
        details.className = 'request-details';
        const summary = document.createElement('summary');
        summary.textContent = `Signed webhook request, attempt ${entry.attempt}`;
        const pre = document.createElement('pre');
        pre.className = 'code';
        pre.tabIndex = 0;
        pre.setAttribute('aria-label', `Webhook request for attempt ${entry.attempt}`);
        const headers = Object.entries(entry.request.headers || {})
          .map(([name, value]) => `${name}: ${value}`)
          .join('\n');
        pre.textContent = `POST ${entry.request.url}\n${headers}\n\n${entry.request.body}`;
        details.append(summary, pre);
        li.append(details);
      });
  }
  return li;
}

function renderQueue() {
  syncClock();
  const jobs = gateway.jobs;
  $('queue-count').textContent = String(jobs.length);
  const stats = gateway.stats();
  $('queue-stats').replaceChildren(
    statChip('queued', stats.queued, 'queued'),
    statChip('retrying', stats.retrying, 'retrying'),
    statChip('delivering', stats.delivering, 'delivering'),
    statChip('delivered', stats.delivered, 'delivered'),
    statChip('dead', stats.dead, 'dead'),
  );

  const dead = jobs.filter((job) => job.status === 'dead');
  const deadBox = $('dead-box');
  deadBox.hidden = dead.length === 0;
  $('dead-count').textContent = String(dead.length);
  $('dead-summary').textContent = dead.length
    ? `${dead.length} job${dead.length === 1 ? '' : 's'} in dead letters: ${dead.map((job) => `#${job.id} ${job.channel}`).join(', ')}. Replay resets attempts and requeues.`
    : '';

  const list = $('job-list');
  $('queue-empty').hidden = jobs.length > 0;
  list.replaceChildren();
  for (const job of jobs) list.append(jobNode(job));
}

async function renderSink() {
  const seq = ++sinkRenderSeq;
  const gw = gateway;
  const delivered = gw.jobs.filter((job) => job.channel === 'mail' && job.status === 'delivered');
  $('sink-count').textContent = String(delivered.length);
  $('sink-empty').hidden = delivered.length > 0;
  const list = $('sink-list');
  if (!delivered.length) {
    list.replaceChildren();
    return;
  }
  const items = [];
  for (const job of delivered) {
    const sub = gw.submissions.find((row) => row.id === job.submissionId);
    const id = await gw.deliveryId(job);
    if (seq !== sinkRenderSeq || gw !== gateway) return;
    const li = document.createElement('li');
    const subject = document.createElement('span');
    subject.className = 'sink-subject';
    subject.textContent = sub && sub.fields.subject ? sub.fields.subject : 'New contact form message';
    const meta = document.createElement('span');
    meta.className = 'sink-meta';
    meta.textContent = `${id} - ${sub ? sub.fields.email : 'unknown'} - job #${job.id}`;
    li.append(subject, meta);
    items.push(li);
  }
  if (seq !== sinkRenderSeq || gw !== gateway) return;
  list.replaceChildren(...items);
}

function refreshDeliveryViews() {
  renderQueue();
  renderSink().catch(() => {});
  updateClockView();
}

function setWorkerStatus(text) {
  $('worker-status').textContent = text;
}

function answerFor(mode, job, channel) {
  if (channel.type === 'mail') {
    if (mode === 'mail-down') return 'fail';
    if (mode === 'flaky') return job.attempts === 1 ? 'fail' : 'ok';
    return 'ok';
  }
  if (mode === 'flaky') return job.attempts === 1 ? { status: 500 } : { status: 200 };
  if (mode === 'webhook-410') return { status: 410 };
  if (mode === 'webhook-blocked') {
    return {
      status: 0,
      error: 'blocked by target policy: resolves to non-public address 10.0.0.5',
      policyBlocked: true,
    };
  }
  return { status: 200 };
}

async function runWorker({ submissionId = null, label = 'Worker run' } = {}) {
  syncClock();
  const mode = document.querySelector('input[name="downstream"]:checked')?.value || 'normal';
  const tally = await gateway.runOnce((job, channel) => answerFor(mode, job, channel), 20, submissionId);
  const total = tally.delivered + tally.retry + tally.dead;
  setWorkerStatus(
    total === 0
      ? `${label}: no jobs were due.`
      : `${label}: ${tally.delivered} delivered, ${tally.retry} retrying, ${tally.dead} dead-lettered.`,
  );
  refreshDeliveryViews();
  return tally;
}

function advanceClock(seconds) {
  syncClock();
  manualAdvance += seconds;
  syncClock();
  updateClockView();
}

async function advanceToNextAttempt() {
  syncClock();
  const queued = gateway.jobs.filter((job) => job.status === 'queued');
  if (!queued.length) {
    setWorkerStatus('Run at next attempt: no queued jobs are waiting.');
    return;
  }
  const nextAt = Math.min(...queued.map((job) => job.nextAttemptAt));
  if (nextAt > gateway.now) {
    manualAdvance += Math.ceil(nextAt - gateway.now);
    syncClock();
  }
  await runWorker({ label: 'Worker at next attempt' });
}

async function clearFormForNext() {
  FIELDS.forEach((field) => {
    form.elements[field].value = '';
  });
  form.elements.website.value = '';
  clearFieldErrors();
  updateCounter();
  draftKey = newKey();
  formStamp = await gateway.stamp(0);
}

function scenario() {
  return document.querySelector('input[name="scenario"]:checked')?.value || 'normal';
}

function collect() {
  const data = {};
  for (const field of FIELDS) data[field] = form.elements[field].value;
  data.website = form.elements.website.value;
  data.idempotency_key = draftKey;
  data.form_stamp = formStamp;
  data.token = token;
  return data;
}

function prefillRateLimit() {
  const rule = { bucket: 'ip:' + IP, max: CFG.ipLimit, window: CFG.ipWindow };
  let guard = 0;
  while (gateway.usage(IP).ip < CFG.ipLimit && guard < CFG.ipLimit + 1) {
    guard += 1;
    if (gateway.hit([rule])) break;
  }
}

async function performSubmit(input, opts = {}) {
  if (busy) return;
  const forced = opts.forced || 'normal';
  setBusy(true);
  verifyFailure = forced === 'verify-fail';
  clearFieldErrors();
  syncClock();

  const payload = structuredClone(input);
  const bodyBytes = new TextEncoder().encode(JSON.stringify(payload)).length;
  let res;
  try {
    res = await gateway.submit(payload, IP, bodyBytes, null);
  } catch (error) {
    verifyFailure = false;
    setBusy(false);
    showResponse({ status: 0, body: { ok: false, error: 'network', message: 'The simulator could not complete the request.' }, headers: {}, trace: [] });
    renderTrace({ trace: [] });
    panel('error', 'Message not sent', [para('The simulator could not complete the request.')], []);
    return;
  }
  verifyFailure = false;

  const body = res.body || {};
  const headers = res.headers || {};
  const isReplay = headers['Idempotent-Replayed'] === 'true';
  const isHoneypot = (res.trace || []).some(([stage, outcome]) => stage === 'honeypot' && outcome === 'trap');
  const acceptedNew = body.ok && body.status === 'accepted' && !isReplay && !isHoneypot;
  const acceptedFake = body.ok && body.status === 'accepted' && isHoneypot;

  if (acceptedNew) {
    lastAccepted = { input: structuredClone(payload), submissionId: body.submission_id, key: body.idempotency_key };
  }

  showResponse(res);
  renderTrace(res);

  let tally = null;
  if (acceptedNew) {
    tally = await runWorker({ submissionId: body.submission_id, label: 'Inline first attempt' });
  }
  renderResult(res, tally);

  const tokenStageReached = (res.trace || []).some(([stage]) => stage === 'token');
  if (tokenStageReached) lastToken = payload.token || lastToken;
  if (acceptedNew || acceptedFake || tokenStageReached) token = newToken();
  if (acceptedNew || acceptedFake) await clearFormForNext();

  if (forced !== 'normal') {
    const normal = document.querySelector('input[name="scenario"][value="normal"]');
    if (normal) normal.checked = true;
  }
  updateClockView();
  setBusy(false);
}

async function sendForm() {
  if (busy) return;
  const forced = scenario();
  syncClock();
  const input = collect();
  if (forced === 'too-fast') input.form_stamp = await gateway.stamp(0);
  if (forced === 'honeypot') input.website = 'http://spam.example';
  if (forced === 'reuse-token') {
    if (!lastToken) {
      const spent = 'sim.spent.' + randomHex(6);
      gateway.tokens.set(spent, gateway.now + CFG.tokenTtl);
      input.token = spent;
    } else {
      input.token = lastToken;
    }
  }
  if (forced === 'rate-limit') prefillRateLimit();
  await performSubmit(input, { forced });
}

async function replayAccepted() {
  if (!lastAccepted || busy) return;
  await performSubmit(structuredClone(lastAccepted.input), { forced: 'normal' });
}

async function conflictAccepted() {
  if (!lastAccepted || busy) return;
  const input = structuredClone(lastAccepted.input);
  const original = String(input.message || '');
  const suffix = ' Edited to reuse the key with different content.';
  input.message = original.length >= 5000
    ? original.slice(0, 4999) + (original.endsWith('!') ? '.' : '!')
    : original + suffix;
  await performSubmit(input, { forced: 'normal' });
}

async function workerAction(actionFn) {
  if (busy) return;
  setBusy(true);
  try {
    await actionFn();
  } finally {
    setBusy(false);
  }
}

async function resetDemo() {
  gateway = makeGateway();
  openedAt = Date.now();
  manualAdvance = 0;
  verifyFailure = false;
  busy = false;
  sampleIndex = 0;
  token = newToken();
  lastToken = null;
  draftKey = newKey();
  formStamp = null;
  lastAccepted = null;
  sinkRenderSeq += 1;

  form.reset();
  form.elements.website.value = '';
  clearFieldErrors();
  updateCounter();

  const normalScenario = document.querySelector('input[name="scenario"][value="normal"]');
  if (normalScenario) normalScenario.checked = true;
  const normalDownstream = document.querySelector('input[name="downstream"][value="normal"]');
  if (normalDownstream) normalDownstream.checked = true;

  result.hidden = true;
  result.replaceChildren();
  $('response-empty').hidden = false;
  $('response-box').hidden = true;
  $('response-status').textContent = '';
  $('response-headers').hidden = true;
  $('response-headers').textContent = '';
  $('response-body').textContent = '';
  $('trace-empty').hidden = false;
  $('trace-list').replaceChildren();
  $('worker-status').textContent = '';
  $('queue-empty').hidden = false;
  $('job-list').replaceChildren();
  $('queue-count').textContent = '0';
  $('queue-stats').replaceChildren();
  $('dead-box').hidden = true;
  $('dead-count').textContent = '0';
  $('dead-summary').textContent = '';
  $('sink-count').textContent = '0';
  $('sink-empty').hidden = false;
  $('sink-list').replaceChildren();
  $('verify-status').textContent = 'Simulated check ready';
  $('verify').dataset.state = 'ready';

  setBusy(false);
  renderQueue();
  renderSink().catch(() => {});
  updateClockView();
  formStamp = await gateway.stamp(0);
  updateClockView();
}

form.addEventListener('submit', (event) => {
  event.preventDefault();
  sendForm();
});

form.elements.message.addEventListener('input', updateCounter);
form.elements.email.addEventListener('input', updateClockView);
FIELDS.forEach((field) => {
  form.elements[field].addEventListener('blur', () => {
    const input = form.elements[field];
    if (!input.value && input.getAttribute('aria-invalid') !== 'true') return;
    const check = validate({ ...collect(), form_stamp: 'x' });
    showFieldError(field, check.errors[field] || null);
  });
});

$('fill-sample').addEventListener('click', () => {
  const sample = SAMPLES[sampleIndex % SAMPLES.length];
  sampleIndex += 1;
  FIELDS.forEach((field, index) => {
    form.elements[field].value = sample[index];
  });
  clearFieldErrors();
  updateCounter();
  updateClockView();
});
$('advance-10s').addEventListener('click', () => advanceClock(10));
$('advance-10m').addEventListener('click', () => advanceClock(600));
$('advance-1h').addEventListener('click', () => advanceClock(3600));
$('reset-demo').addEventListener('click', resetDemo);
$('run-worker').addEventListener('click', () => workerAction(() => runWorker({ label: 'Worker run' })));
$('advance-next').addEventListener('click', () => workerAction(advanceToNextAttempt));
$('replay-dead').addEventListener('click', () =>
  workerAction(async () => {
    syncClock();
    const count = gateway.replayDead();
    if (!count) {
      setWorkerStatus('No dead letters to replay.');
      return;
    }
    setWorkerStatus(`Requeued ${count} dead job${count === 1 ? '' : 's'} with attempts reset. Run the worker now to try again.`);
    refreshDeliveryViews();
  }),
);

await resetDemo();
setInterval(() => {
  if (document.hidden) return;
  syncClock();
  updateClockView();
}, 1000);
