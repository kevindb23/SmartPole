(function () {
  'use strict';
  var area = document.getElementById('update-area');
  if (!area) { return; }
  var $ = function (id) { return document.getElementById(id); };
  var statusUrl = area.getAttribute('data-status-url');
  var fallbackUrl = area.getAttribute('data-fallback-url');
  var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || (document.querySelector('#update-form input[name="_token"]') || {}).value;
  var polling = false;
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
    if (typeof d.log === 'string') { var log = $('update-log'); log.textContent = d.log; log.scrollTop = log.scrollHeight; }
  };

  var finish = function (d) {
    polling = false;
    show('update-progress', d.state === 'done' ? true : false);
    if (d.state === 'done') {
      var tag = d.target || area.getAttribute('data-target');
      $('update-ok').firstChild.textContent = 'Updated to ' + tag + '. ';
      show('update-ok', true);
      document.querySelector('.upd').classList.add('done');
      setTimeout(function () { window.location.reload(); }, 3000);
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
    if (['done', 'failed', 'rolled_back'].indexOf(d.state) !== -1) { paint(d); finish(d); return; }
    paint(d);
    setTimeout(poll, 1000);
  };

  // While the app restarts the main endpoint answers 503 or fails; the plain status file still works.
  var restarting = function () {
    misses++;
    withTimeout(fallbackUrl, 4000)
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (d && d.state) { d.message = d.message || 'The app is restarting...'; paint(d); if (['done', 'failed', 'rolled_back'].indexOf(d.state) !== -1) { finish(d); return; } }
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
    show('update-progress', true);
    show('update-fail', false);
    poll();
  };

  var form = $('update-form');
  if (form) {
    form.addEventListener('submit', function (e) {
      if (e.defaultPrevented) { return; } // the confirm dialog was cancelled
      e.preventDefault();
      var btn = form.querySelector('button[type="submit"]');
      btn.disabled = true;
      fetch(form.getAttribute('action'), { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token || '', 'Content-Type': 'application/x-www-form-urlencoded' }, credentials: 'same-origin', body: new URLSearchParams(new FormData(form)).toString() })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }, function () { return { ok: r.ok, body: {} }; }); })
        .then(function (res) {
          if (!res.ok) {
            btn.disabled = false;
            var note = document.querySelector('#update-start .update-note');
            if (!note) { note = document.createElement('p'); note.className = 'muted update-note'; $('update-start').appendChild(note); }
            note.textContent = (res.body && res.body.message) || 'The update could not be started.';
            return;
          }
          $('update-text').textContent = 'Starting the update...';
          begin();
        })
        .catch(function () { btn.disabled = false; });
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
