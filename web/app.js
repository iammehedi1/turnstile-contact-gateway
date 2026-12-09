// Form controller. Simulated mode talks to window.MockGateway; live mode (local PHP server
// only) posts to /api/contact and uses the real Turnstile widget.
(function () {
  'use strict';

  var live = document.documentElement.dataset.mode === 'live';
  var $ = function (id) { return document.getElementById(id); };
  var form = $('contact-form');
  var result = $('result');
  var submitBtn = $('submit');
  var FIELDS = ['name', 'email', 'subject', 'message'];
  var SAMPLES = [
    ['Ada Example', 'ada@example.com', 'Project enquiry', 'Hello, I would like to talk about a small website project next month.'],
    ['Grace Sample', 'grace@example.org', 'Speaking invitation', 'Would you be free to give a short talk at our meetup in the spring?'],
    ['Alan Placeholder', 'alan@example.net', '', 'Quick question about the contact gateway: does it run on shared hosting?']
  ];
  var sampleIndex = 0;
  var token = null, lastToken = null, widgetId = null;
  var draftKey = newKey();
  var lastPayload = null;
  var busy = false;

  document.querySelectorAll(live ? '[data-sim-only]' : '[data-live-only]').forEach(function (el) { el.hidden = true; });
  document.querySelectorAll(live ? '[data-live-only]' : '[data-sim-only]').forEach(function (el) { el.hidden = false; });
  if (live) {
    $('verify').hidden = true;
    loadTurnstile();
  } else {
    issueToken();
  }
  refreshSide();

  function newKey() {
    var bytes = new Uint8Array(12);
    crypto.getRandomValues(bytes);
    return 'k-' + Array.from(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }

  function issueToken() {
    lastToken = token;
    var bytes = new Uint8Array(6);
    crypto.getRandomValues(bytes);
    token = 'sim.' + Array.from(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    $('token-preview').textContent = token;
    setVerify('ready');
  }

  function setVerify(stateName) {
    var box = $('verify');
    box.dataset.state = stateName;
    $('verify-status').textContent = stateName === 'checking' ? 'Checking token' : 'Verified';
  }

  function loadTurnstile() {
    window.onTurnstileLoad = function () {
      widgetId = window.turnstile.render('#turnstile-widget', { sitekey: document.documentElement.dataset.sitekey });
    };
    var s = document.createElement('script');
    s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=onTurnstileLoad';
    s.async = true;
    document.head.appendChild(s);
  }

  function collect() {
    var data = {};
    FIELDS.forEach(function (f) { data[f] = form.elements[f].value; });
    data.idempotency_key = draftKey;
    return data;
  }

  function scenario() {
    var checked = document.querySelector('input[name="scenario"]:checked');
    return checked ? checked.value : 'normal';
  }

  function send(payload, retry) {
    if (busy) return;
    busy = true;
    lastPayload = payload;
    setBusy(true);
    var forced = live ? 'normal' : scenario();
    var body = Object.assign({}, payload);

    var request;
    if (live) {
      body.token = widgetId !== null && window.turnstile ? window.turnstile.getResponse(widgetId) || '' : '';
      request = fetch('api/contact', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(body)
      }).then(function (r) {
        return r.json().then(function (json) { return { status: r.status, body: json }; });
      });
    } else {
      body.token = forced === 'reuse-token' && lastToken ? lastToken : token;
      request = new Promise(function (resolve) {
        setTimeout(function () { resolve(window.MockGateway.submit(body, forced)); }, 450);
      });
    }

    request.then(function (response) {
      render(response, retry);
    }).catch(function () {
      render({ status: 0, body: { ok: false, error: 'network', message: 'Could not reach the gateway. Check your connection and try again.' } }, retry);
    }).then(function () {
      busy = false;
      setBusy(false);
      if (live) {
        if (widgetId !== null && window.turnstile) window.turnstile.reset(widgetId);
      } else {
        issueToken();
        if (forced !== 'normal') document.querySelector('input[name="scenario"][value="normal"]').checked = true;
      }
      refreshSide();
    });
  }

  function setBusy(on) {
    submitBtn.disabled = on;
    submitBtn.textContent = on ? 'Sending…' : 'Send message';
    form.setAttribute('aria-busy', on ? 'true' : 'false');
    result.querySelectorAll('button').forEach(function (b) { b.disabled = on; });
    if (!live && on) setVerify('checking');
  }

  function clearFieldErrors() {
    FIELDS.concat('token').forEach(function (f) { showFieldError(f, null); });
  }

  function showFieldError(field, message) {
    var el = $(field + '-error');
    if (!el) return;
    el.textContent = message || '';
    el.hidden = !message;
    var input = form.elements[field];
    if (input) {
      if (message) input.setAttribute('aria-invalid', 'true');
      else input.removeAttribute('aria-invalid');
    }
  }

  function render(response, retry) {
    var body = response.body || {};
    showResponse(response);
    clearFieldErrors();

    if (body.ok && body.status === 'delivered') {
      form.reset();
      updateCounter();
      draftKey = newKey();
      return panel('success', retry ? 'Delivered on retry' : 'Message sent',
        [(retry ? 'The pending message went out on this attempt. ' : '') + 'Reference ', code(body.id), '. The mail sink received one copy.'],
        [
          ['Resend with the same key', function () { send(lastPayload, true); }],
          ['Send the same text as a new message', function () { send(Object.assign({}, lastPayload, { idempotency_key: newKey() }), false); }]
        ]);
    }
    if (body.ok && body.status === 'already_delivered') {
      return panel('info', 'Already delivered, nothing sent',
        ['The gateway found key ', code(body.idempotency_key), ' marked delivered and answered from storage. The mail sink still holds one copy.'], []);
    }

    switch (body.error) {
      case 'validation':
        var fields = body.fields || {};
        Object.keys(fields).forEach(function (f) { showFieldError(f, fields[f]); });
        var keys = Object.keys(fields);
        var list = document.createElement('ul');
        keys.forEach(function (f) {
          var li = document.createElement('li');
          var a = document.createElement('a');
          a.href = '#' + (f === 'token' ? 'verify' : f);
          a.textContent = fields[f];
          a.addEventListener('click', function (e) {
            var target = form.elements[f];
            if (target) { e.preventDefault(); target.focus(); }
          });
          li.appendChild(a);
          list.appendChild(li);
        });
        return panel('error', keys.length === 1 ? 'Fix 1 field' : 'Fix ' + keys.length + ' fields', [list], []);
      case 'rate_limited':
        return panel('warning', 'Too many messages',
          ['This connection reached the limit. Try again in ', duration(body.retry_after), '. Nothing was sent.'],
          live ? [] : [['Advance clock 10 minutes', advanceClock]]);
      case 'duplicate':
        return body.reason === 'token_reused'
          ? panel('warning', 'Verification token already used',
              ['Each Turnstile token works once, so the gateway refused it without asking Cloudflare. A fresh token is ready: send again.'], [])
          : panel('warning', 'This message was already sent',
              ['The same message went through in the last 24 hours, so the gateway refused a second copy.'], []);
      case 'verification_failed':
        return panel('error', 'Verification failed',
          ['Turnstile rejected the token. A new check is ready: send again.'], []);
      case 'delivery_failed':
        return panel('error', 'Saved, not delivered',
          ['The downstream mail system failed. Your message is stored as pending under key ', code(body.idempotency_key),
            '. Retry makes one new delivery attempt and can never send it twice.'],
          [['Retry delivery', function () { send(lastPayload, true); }]]);
      default:
        return panel('error', 'Message not sent', [body.message || 'Something went wrong. Please try again.'], []);
    }
  }

  function code(text) {
    var c = document.createElement('code');
    c.textContent = text;
    return c;
  }

  function duration(seconds) {
    var m = Math.floor(seconds / 60), s = seconds % 60;
    return m ? m + ' min' + (s ? ' ' + s + ' s' : '') : s + ' s';
  }

  function panel(tone, title, parts, actions) {
    result.className = 'result result-' + tone;
    result.replaceChildren();
    var h = document.createElement('h3');
    h.textContent = title;
    var p = document.createElement(parts.length === 1 && parts[0].tagName === 'UL' ? 'div' : 'p');
    parts.forEach(function (part) { p.append(part); });
    result.append(h, p);
    if (actions.length) {
      var row = document.createElement('div');
      row.className = 'result-actions';
      actions.forEach(function (a, i) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn ' + (i === 0 ? 'btn-secondary' : 'btn-quiet');
        b.textContent = a[0];
        b.addEventListener('click', a[1]);
        row.append(b);
      });
      result.append(row);
    }
    result.hidden = false;
    result.focus();
  }

  function showResponse(response) {
    $('response-empty').hidden = true;
    $('response-box').hidden = false;
    var label = response.status ? 'HTTP ' + response.status : 'No response';
    if (!live) label += ' (simulated)';
    $('response-status').textContent = label;
    $('response-body').textContent = JSON.stringify(response.body, null, 2);
  }

  function refreshSide() {
    if (live) return;
    var mock = window.MockGateway;
    var t = mock.elapsed();
    var h = Math.floor(t / 3600), m = Math.floor((t % 3600) / 60), s = t % 60;
    $('clock-value').textContent = '+' + (h ? h + ':' + ('0' + m).slice(-2) : m) + ':' + ('0' + s).slice(-2);
    var used = mock.usage();
    $('limit-usage').textContent = used + ' of ' + mock.config.rateMax + ' requests used in this 10 minute window';
    var sink = mock.sink();
    $('sink-count').textContent = String(sink.length);
    $('sink-empty').hidden = sink.length > 0;
    var list = $('sink-list');
    list.replaceChildren();
    sink.forEach(function (m) {
      var li = document.createElement('li');
      var subj = document.createElement('span');
      subj.className = 'sink-subject';
      subj.textContent = m.subject;
      var meta = document.createElement('span');
      meta.className = 'sink-meta';
      meta.textContent = m.id + ' · ' + m.from;
      li.append(subj, meta);
      list.append(li);
    });
  }

  function advanceClock() {
    window.MockGateway.advance(600);
    refreshSide();
  }

  function updateCounter() {
    $('message-count').textContent = Array.from(form.elements.message.value).length + ' / 5000';
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    send(collect(), false);
  });

  form.elements.message.addEventListener('input', updateCounter);

  // Re-check a field on blur once it has an error or a value, never move focus.
  FIELDS.forEach(function (f) {
    form.elements[f].addEventListener('blur', function () {
      var input = form.elements[f];
      if (!input.value && input.getAttribute('aria-invalid') !== 'true') return;
      var errors = window.MockGateway ? window.MockGateway.validate(Object.assign(collect(), { token: 'x' }))[1] : {};
      showFieldError(f, errors[f] || null);
    });
  });

  if (!live) {
    $('fill-sample').addEventListener('click', function () {
      var s = SAMPLES[sampleIndex++ % SAMPLES.length];
      FIELDS.forEach(function (f, i) { form.elements[f].value = s[i]; });
      clearFieldErrors();
      updateCounter();
      draftKey = newKey();
    });
    $('advance-clock').addEventListener('click', advanceClock);
    $('reset-demo').addEventListener('click', function () {
      window.MockGateway.reset();
      form.reset();
      updateCounter();
      clearFieldErrors();
      result.hidden = true;
      $('response-box').hidden = true;
      $('response-empty').hidden = false;
      draftKey = newKey();
      lastToken = null;
      issueToken();
      refreshSide();
    });
  }
})();
