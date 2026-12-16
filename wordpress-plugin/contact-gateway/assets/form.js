/* Contact Gateway form: fetches a fresh stamp (page caches keep HTML for hours; the REST
 * stamp is never cached), posts JSON with an Idempotency-Key that survives retries of the
 * same draft, and resets Turnstile after every answer because tokens are single use. */
(function () {
  'use strict';
  var cfg = window.cgForm || {};
  document.querySelectorAll('[data-cg-form]').forEach(function (form) {
    var status = form.querySelector('.cg-status');
    var button = form.querySelector('button[type="submit"]');
    var key = null;
    var refreshStamp = function () {
      return fetch(cfg.stampUrl, { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (d) { form.elements.form_stamp.value = d.stamp || ''; })
        .catch(function () { /* the gateway answers form_invalid; the visitor can retry */ });
    };
    refreshStamp();
    form.addEventListener('input', function () { key = null; });
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      if (!form.reportValidity()) return;
      var data = Object.fromEntries(new FormData(form));
      data.token = data['cf-turnstile-response'] || '';
      delete data['cf-turnstile-response'];
      key = key || ('wp-' + Array.from(crypto.getRandomValues(new Uint8Array(12)), function (b) { return b.toString(16).padStart(2, '0'); }).join(''));
      button.disabled = true;
      status.textContent = 'Sending...';
      fetch(cfg.submitUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Idempotency-Key': key },
        body: JSON.stringify(data)
      })
        .then(function (r) { return r.json().catch(function () { return {}; }); })
        .then(function (d) {
          status.textContent = d.message || (d.ok ? 'Sent.' : 'Something went wrong. Please try again.');
          if (d.ok) { form.reset(); key = null; refreshStamp(); }
        })
        .catch(function () { status.textContent = 'Network error. Your message was not lost: send again.'; })
        .finally(function () {
          button.disabled = false;
          if (window.turnstile) window.turnstile.reset(form.querySelector('.cf-turnstile'));
        });
    });
  });
})();
