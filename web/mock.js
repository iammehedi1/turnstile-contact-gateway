// In-browser stand-in for the PHP gateway, used only by the simulated preview.
// It mirrors src/Gateway.php and src/Validator.php: same check order, status codes and JSON.
// Nothing here makes a network request.
(function () {
  'use strict';

  var LIMITS = { name: [1, 100], email: [3, 254], subject: [0, 150], message: [10, 5000], token: [1, 2048] };
  var REQUIRED = {
    name: 'Enter your name.',
    email: 'Enter your email address.',
    message: 'Enter a message.',
    token: 'Complete the verification check.'
  };
  var CONFIG = { maxBodyBytes: 16384, rateMax: 5, rateWindow: 600, duplicateWindow: 86400 };
  var START = 1800000000;

  function fresh() {
    return { now: START, hits: [], usedTokens: {}, submissions: {}, sink: [], forced: 'normal' };
  }
  var state = fresh();

  function validate(input) {
    var clean = {}, errors = {};
    Object.keys(LIMITS).forEach(function (field) {
      var min = LIMITS[field][0], max = LIMITS[field][1];
      var value = typeof input[field] === 'string' ? input[field].trim() : '';
      var length = Array.from(value).length;
      var control = field === 'message' ? /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/ : /[\x00-\x1F\x7F]/;
      if (length === 0 && min > 0) errors[field] = REQUIRED[field];
      else if (length < min) errors[field] = 'Use at least ' + min + ' characters.';
      else if (length > max) errors[field] = 'Use ' + max + ' characters or fewer.';
      else if (control.test(value)) errors[field] = field === 'message' ? 'Remove control characters.' : 'Use a single line without control characters.';
      clean[field] = value;
    });
    // Close to PHP's FILTER_VALIDATE_EMAIL for ordinary addresses.
    if (!errors.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(clean.email)) {
      errors.email = 'Enter an email address like name@example.com.';
    }
    if (input.idempotency_key) {
      if (!/^[A-Za-z0-9_-]{16,64}$/.test(input.idempotency_key)) errors.idempotency_key = 'Use 16-64 letters, digits, dashes or underscores.';
      else clean.idempotency_key = input.idempotency_key;
    }
    return [clean, errors];
  }

  // Small non-cryptographic hash: fine for a demo key, the server uses SHA-256.
  function digest(text) {
    var h1 = 0x811c9dc5, h2 = 0x01000193;
    for (var i = 0; i < text.length; i++) {
      h1 = Math.imul(h1 ^ text.charCodeAt(i), 16777619) >>> 0;
      h2 = Math.imul(h2 + text.charCodeAt(i), 2246822519) >>> 0;
    }
    return ('0000000' + h1.toString(16)).slice(-8) + ('0000000' + h2.toString(16)).slice(-8);
  }

  function res(status, body, headers) {
    return { status: status, body: body, headers: headers || {} };
  }
  function err(status, code, message, extra) {
    var body = { ok: false, error: code, message: message };
    Object.keys(extra || {}).forEach(function (k) { body[k] = extra[k]; });
    return res(status, body);
  }

  function deliver(key, clean) {
    var row = state.submissions[key];
    if (row.status !== 'pending') return err(409, 'in_progress', 'This message is being delivered right now.');
    row.attempts++;
    var id = 'msg-' + digest('id' + key).slice(0, 12);
    if (state.forced === 'delivery-fail') {
      return err(502, 'delivery_failed', 'Your message is saved but could not be delivered. Retry to send it once.', {
        status: 'pending', idempotency_key: key, retryable: true
      });
    }
    row.status = 'delivered';
    state.sink.push({ id: id, subject: '[Contact] ' + (clean.subject || 'New contact form message'), from: clean.email, at: state.now });
    return res(200, { ok: true, status: 'delivered', id: id, idempotency_key: key, message: 'Message sent.' });
  }

  function submit(input) {
    var bytes = new TextEncoder().encode(JSON.stringify(input)).length;
    if (bytes > CONFIG.maxBodyBytes) return err(413, 'payload_too_large', 'The request is too large.');

    var v = validate(input), clean = v[0], errors = v[1];
    if (Object.keys(errors).length) {
      return res(422, { ok: false, error: 'validation', message: 'Some fields need attention.', fields: errors });
    }

    state.hits = state.hits.filter(function (expires) { return expires > state.now; });
    // Forced scenario: other requests from this visitor already used the window.
    while (state.forced === 'rate-limit' && state.hits.length < CONFIG.rateMax) state.hits.push(state.now + CONFIG.rateWindow);
    if (state.hits.length >= CONFIG.rateMax) {
      var retry = Math.max(1, Math.min.apply(null, state.hits) - state.now);
      return res(429, { ok: false, error: 'rate_limited', message: 'Too many messages from this connection. Try again later.', retry_after: retry }, { 'Retry-After': String(retry) });
    }
    state.hits.push(state.now + CONFIG.rateWindow);

    if (state.usedTokens[clean.token]) {
      return err(409, 'duplicate', 'This verification token was already used. Complete the check again.', { reason: 'token_reused' });
    }
    state.usedTokens[clean.token] = true;

    if (state.forced === 'verify-fail') return err(403, 'verification_failed', 'Verification failed. Complete the check again.');

    var contentHash = digest([clean.email.toLowerCase(), clean.name, clean.subject, clean.message].join('\n'));
    var explicitKey = !!clean.idempotency_key;
    var key = clean.idempotency_key || 'c-' + contentHash;
    var existing = state.submissions[key];
    if (existing) {
      if (existing.hash !== contentHash) return err(409, 'idempotency_conflict', 'This idempotency key belongs to a different message.');
      if (existing.status === 'delivered') {
        return explicitKey
          ? res(200, { ok: true, status: 'already_delivered', idempotency_key: key, message: 'This message was already delivered. Nothing was sent again.' })
          : err(409, 'duplicate', 'This message was already sent.', { reason: 'content_duplicate' });
      }
      return deliver(key, clean);
    }
    var twin = Object.keys(state.submissions).some(function (k) {
      var s = state.submissions[k];
      return s.hash === contentHash && s.createdAt > state.now - CONFIG.duplicateWindow;
    });
    if (twin) return err(409, 'duplicate', 'This message was already sent.', { reason: 'content_duplicate' });

    state.submissions[key] = { hash: contentHash, status: 'pending', attempts: 0, createdAt: state.now };
    return deliver(key, clean);
  }

  window.MockGateway = {
    config: CONFIG,
    validate: validate,
    submit: function (input, forced) {
      state.forced = forced || 'normal';
      var out = submit(input);
      state.forced = 'normal';
      return out;
    },
    advance: function (seconds) { state.now += seconds; },
    reset: function () { state = fresh(); },
    elapsed: function () { return state.now - START; },
    usage: function () {
      return state.hits.filter(function (e) { return e > state.now; }).length;
    },
    sink: function () { return state.sink.slice(); }
  };
})();
