/*
 * The built-in spam check (a proof-of-work puzzle, see Lou\Captcha\ProofOfWork) and captcha glue for plain forms.
 *
 * window.powSolve(challenge) finds the number whose SHA-256 (salt + number) matches the challenge and resolves to the
 * answer to send in the "pow" field. forms.js uses it for site forms. Forms that post normally (the admin login) carry
 * their puzzle in data-pow-challenge: it is solved straight away and the submit waits for it if needed. Forms with
 * data-recaptcha get a reCAPTCHA v3 token just before they are sent.
 */
(function () {
  'use strict';
  var BATCH = 1000;

  function hex(buf) {
    var a = new Uint8Array(buf), s = '';
    for (var i = 0; i < a.length; i++) s += (a[i] < 16 ? '0' : '') + a[i].toString(16);
    return s;
  }

  function solve(c) {
    if (!c || !window.crypto || !window.crypto.subtle || !window.TextEncoder) return Promise.reject(new Error('unsupported'));
    var enc = new TextEncoder(), start = Date.now(), max = +c.maxnumber || 0;
    function run(from) {
      var jobs = [];
      for (var n = from; n <= max && n < from + BATCH; n++) jobs.push(crypto.subtle.digest('SHA-256', enc.encode(c.salt + n)));
      return Promise.all(jobs).then(function (hashes) {
        for (var i = 0; i < hashes.length; i++) {
          if (hex(hashes[i]) === c.challenge) return from + i;
        }
        if (from + BATCH > max) throw new Error('no solution');
        return run(from + BATCH);
      });
    }
    return run(0).then(function (n) {
      return btoa(JSON.stringify({ algorithm: c.algorithm, challenge: c.challenge, number: n, salt: c.salt, signature: c.signature, took: Date.now() - start }));
    });
  }
  window.powSolve = solve;

  function busy(form) {
    var b = form.querySelector('[type=submit]');
    if (b) b.disabled = true;
  }

  document.querySelectorAll('form[data-pow-challenge]').forEach(function (form) {
    var input = form.elements.pow, done = false, challenge;
    try { challenge = JSON.parse(form.getAttribute('data-pow-challenge')); } catch (e) { return; }
    var job = solve(challenge).then(function (answer) { if (input) input.value = answer; }, function () {}).then(function () { done = true; });
    form.addEventListener('submit', function (e) {
      if (done) return;
      e.preventDefault();
      busy(form);
      job.then(function () { form.submit(); });
    });
  });

  document.querySelectorAll('form[data-recaptcha]:not([data-form])').forEach(function (form) {
    var ready = false;
    form.addEventListener('submit', function (e) {
      if (ready || !window.grecaptcha) return;
      e.preventDefault();
      busy(form);
      window.grecaptcha.ready(function () {
        window.grecaptcha.execute(form.getAttribute('data-recaptcha'), { action: 'submit' }).then(function (token) {
          var input = form.elements['g-recaptcha-response'];
          if (input) input.value = token;
        }, function () {}).then(function () { ready = true; form.submit(); });
      });
    });
  });
})();
