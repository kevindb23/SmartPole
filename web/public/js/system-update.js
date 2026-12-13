(function () {
  'use strict';
  var area = document.getElementById('update-area');
  if (!area) { return; }
  var $ = function (id) { return document.getElementById(id); };
  var statusUrl = area.getAttribute('data-status-url');
  var fallbackUrl = area.getAttribute('data-fallback-url');
  var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || (document.querySelector('#update-form input[name="_token"], #rollback-form input[name="_token"]') || {}).value;
  var cancelUrl = area.getAttribute('data-cancel-url');
  var ENDED = ['done', 'failed', 'rolled_back', 'cancelled'];
  var polling = false;
  var cancelAsked = false; // an in-flight status answer must not undo the label right after Cancel was pressed
  var misses = 0;

  var show = function (id, on) { var el = $(id); if (el) { el.hidden = !on; } };
  var withTimeout = function (url, ms) {
    var ctl = typeof AbortController === 'function' ? new AbortController() : null;
    var t = ctl ? setTimeout(function () { ctl.abort(); }, ms) : null;
    return fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: ctl ? ctl.signal : undefined })
      .then(function (r) { if (t) { clearTimeout(t); } return r; }, function (e) { if (t) { clearTimeout(t); } throw e; });
  };

  var paint = function (d) {
    var pct = Math.max(0, Math.min(100, parseInt(d.percent, 10) || 0));
    $('update-pct').textContent = pct + '%';
    $('update-fill').style.width = pct + '%';
    $('update-fill').parentNode.setAttribute('aria-valuenow', String(pct));
    if (d.message) { $('update-text').textContent = d.message; }
    var cb = $('update-cancel');
    if (cb) {
      cb.hidden = d.mode === 'rollback';
      cb.disabled = !d.can_cancel || cancelAsked;
      $('update-cancel-text').textContent = d.cancel_requested || cancelAsked ? 'Cancelling...' : 'Cancel update';
    }
    if (d.backup) { $('update-backup-path').textContent = d.backup; show('update-backup', true); }
    if (typeof d.log === 'string') { var log = $('update-log'); log.textContent = d.log; log.scrollTop = log.scrollHeight; }
  };

  var finish = function (d) {
    polling = false;
    show('update-progress', d.state === 'done' ? true : false);
    show('rollback-start', false);
    if (d.state === 'done') {
      var tag = d.target || area.getAttribute('data-target');
      $('update-ok').firstChild.textContent = (d.message || ('Updated to ' + tag)) + '. ';
      show('update-ok', true);
      document.querySelector('.upd').classList.add('done');
      setTimeout(function () { window.location.reload(); }, 3000);
    } else if (d.cancelled) {
      $('update-cancelled-text').textContent = d.message || 'Cancelled.';
      show('update-cancelled', true);
      show('update-fail', false);
      show('update-log', true);
      $('update-log-toggle').textContent = 'Hide log';
      show('update-start', false);
      setTimeout(function () { window.location.reload(); }, 4000);
    } else {
      $('update-failed-at').textContent = d.failed_step && d.failed_step !== 'Finished' && d.failed_step !== 'Stopped' ? ' at "' + d.failed_step + '"' : '';
      $('update-error').textContent = d.error || '';
      show('update-rolled', d.state === 'rolled_back');
      show('update-fail', true);
      show('update-log', true);
      $('update-log-toggle').textContent = 'Hide log';
      show('update-start', false);
    }
  };

  var handle = function (d) {
    misses = 0;
    if (ENDED.indexOf(d.state) !== -1) { paint(d); finish(d); return; }
    paint(d);
    setTimeout(poll, 1000);
  };

  // While the app restarts the main endpoint answers 503 or fails; the plain status file still works.
  var restarting = function () {
    misses++;
    withTimeout(fallbackUrl, 4000)
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (d && d.state) { d.message = d.message || 'The app is restarting...'; paint(d); if (ENDED.indexOf(d.state) !== -1) { finish(d); return; } }
        else { $('update-text').textContent = 'The app is restarting...'; }
        setTimeout(poll, 1000);
      })
      .catch(function () { $('update-text').textContent = 'The app is restarting...'; setTimeout(poll, 2000); });
  };

  var poll = function () {
    withTimeout(statusUrl, 5000)
      .then(function (r) {
        if (r.status === 401 || r.status === 403 || r.status === 419) { window.location.reload(); return null; }
        if (!r.ok) { restarting(); return null; }
        return r.json();
      })
      .then(function (d) { if (d && d.state) { handle(d); } })
      .catch(function () { restarting(); });
  };

  var begin = function () {
    if (polling) { return; }
    polling = true;
    show('update-start', false);
    show('rollback-start', false);
    show('update-progress', true);
    show('update-fail', false);
    show('update-cancelled', false);
    poll();
  };

  /* ---------- the confirmation modal (replaces the browser's confirm box) ---------- */
  var modal = $('upd-modal');
  var askConfirm = function (form) {
    return new Promise(function (resolve) {
      if (!modal || typeof modal.showModal !== 'function') { resolve(window.confirm(form.getAttribute('data-modal-message') || 'Continue?')); return; }
      $('upd-modal-title').textContent = form.getAttribute('data-modal-title') || 'Confirm';
      $('upd-modal-text').textContent = form.getAttribute('data-modal-message') || '';
      $('upd-modal-ok-text').textContent = form.getAttribute('data-modal-ok') || 'Confirm';
      var ok = $('upd-modal-ok'), cancel = $('upd-modal-cancel');
      ok.classList.toggle('danger', form.getAttribute('data-modal-danger') === '1');
      var answer = false;
      var done = function () { ok.removeEventListener('click', yes); cancel.removeEventListener('click', no); modal.removeEventListener('close', closed); };
      var yes = function () { answer = true; modal.close(); };
      var no = function () { answer = false; modal.close(); };
      // Escape and the backdrop close the dialog too: that counts as Cancel. The dialog traps focus while it is open.
      var closed = function () { done(); resolve(answer); };
      ok.addEventListener('click', yes); cancel.addEventListener('click', no); modal.addEventListener('close', closed);
      modal.showModal();
      cancel.focus();
    });
  };

  var post = function (url, form) {
    var opts = { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token || '', 'Content-Type': 'application/x-www-form-urlencoded' }, credentials: 'same-origin', body: form ? new URLSearchParams(new FormData(form)).toString() : '' };
    return fetch(url, opts).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }, function () { return { ok: r.ok, body: {} }; }); });
  };

  var wire = function (form, startingText, fallbackMessage) {
    if (!form) { return; }
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var btn = form.querySelector('button[type="submit"]');
      askConfirm(form).then(function (yes) {
        if (!yes) { return; }
        btn.disabled = true;
        post(form.getAttribute('action'), form)
          .then(function (res) {
            if (!res.ok) {
              btn.disabled = false;
              var note = document.querySelector('#update-start .update-note.js-note') || document.querySelector('.js-note');
              if (!note) { note = document.createElement('p'); note.className = 'muted update-note js-note'; form.parentNode.appendChild(note); }
              note.textContent = (res.body && res.body.message) || fallbackMessage;
              return;
            }
            $('update-text').textContent = startingText;
            begin();
          })
          .catch(function () { btn.disabled = false; });
      });
    });
  };
  wire($('update-form'), 'Starting the update...', 'The update could not be started.');
  wire($('rollback-form'), 'Starting the rollback...', 'The rollback could not be started.');

  var cancelBtn = $('update-cancel');
  if (cancelBtn) {
    cancelBtn.addEventListener('click', function () {
      cancelAsked = true;
      cancelBtn.disabled = true;
      $('update-cancel-text').textContent = 'Cancelling...';
      post(cancelUrl, null).then(function (res) {
        if (!res.ok) { cancelAsked = false; $('update-text').textContent = (res.body && res.body.message) || 'The update could not be cancelled.'; }
      }).catch(function () {});
    });
  }

  var toggle = $('update-log-toggle');
  if (toggle) {
    toggle.addEventListener('click', function () {
      var log = $('update-log');
      if (log.hidden) {
        withTimeout(statusUrl, 5000).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) { if (d && typeof d.log === 'string') { log.textContent = d.log; } }).catch(function () {});
        log.hidden = false; toggle.lastChild.textContent = 'Hide log';
      } else { log.hidden = true; toggle.lastChild.textContent = 'Show log'; }
    });
  }
  var reload = $('update-reload');
  if (reload) { reload.addEventListener('click', function () { window.location.reload(); }); }

  if (area.getAttribute('data-active') === '1') { begin(); }
})();
