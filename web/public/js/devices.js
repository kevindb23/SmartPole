/* Devices: live table refresh and activation dialog. */
(function () {
  'use strict';
  var csrf = (document.querySelector('meta[name=csrf-token]') || {}).content || '';
  var jsonHeaders = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

  function humanSize(b) {
    var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
    while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
    return (i === 0 ? b : b.toFixed(1)) + ' ' + u[i];
  }

  // Live refresh (defensive: ignores any other JSON shape)
  var panel = document.getElementById('devices-panel');
  if (panel) {
    var pollUrl = panel.getAttribute('data-poll-url');
    var setCell = function (row, field, text, badge) {
      var c = row.querySelector('[data-field="' + field + '"]');
      if (!c) { return; }
      if (badge) {
        var b = c.querySelector('.badge');
        if (b) { b.textContent = text; b.className = 'badge ' + badge; return; }
      }
      c.textContent = text;
    };
    var tick = function () {
      if (document.hidden) { return; }
      fetch(pollUrl, { headers: jsonHeaders, credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) {
          if (!data || !Array.isArray(data.devices)) { return; }
          data.devices.forEach(function (d) {
            if (!d || d.id == null) { return; }
            var row = document.querySelector('tr[data-device-id="' + d.id + '"]');
            if (!row) { return; }
            if ('online' in d) { setCell(row, 'online', d.online ? 'Online' : 'Offline', d.online ? 'ok live' : 'bad dot-off'); }
            if ('state' in d) { setCell(row, 'state', d.state ? String(d.state).charAt(0).toUpperCase() + String(d.state).slice(1) : ''); }
            if ('now_playing' in d) { setCell(row, 'now_playing', d.now_playing || ''); }
            if ('download_percent' in d) { setCell(row, 'download_percent', d.download_percent == null ? '' : d.download_percent + '%'); }
            if ('storage_free_bytes' in d) { setCell(row, 'storage_free_bytes', d.storage_free_bytes == null ? '' : humanSize(d.storage_free_bytes)); }
            if ('last_seen_human' in d) { setCell(row, 'last_seen_human', d.last_seen_human || 'Never'); }
          });
        })
        .catch(function () { /* keep the server-rendered table */ });
    };
    window.setInterval(tick, 10000);
  }

  // Activation
  var dlg = document.getElementById('dlg-activate');
  if (!dlg) { return; }
  var form = document.getElementById('activate-form');
  var status = document.getElementById('ac-status');
  var submit = document.getElementById('ac-submit');
  var timer = null, activated = false;

  function show(msg, cls) {
    status.textContent = msg; status.className = 'status-line' + (cls ? ' ' + cls : '');
  }
  function stop() { if (timer) { window.clearInterval(timer); timer = null; } }

  function poll(duid) {
    stop();
    var check = function () {
      fetch(dlg.getAttribute('data-check-url') + '?duid=' + encodeURIComponent(duid), { headers: jsonHeaders, credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : Promise.reject(new Error('Check failed (' + r.status + ')')); })
        .then(function (d) {
          if (d.device_seen) { stop(); activated = true; show('Device connected. Reloading...', 'ok'); window.setTimeout(function () { window.location.reload(); }, 800); }
          else { show('Waiting for the device...'); }
        })
        .catch(function (e) { show(e.message + ' Retrying...', 'error'); });
    };
    show('Waiting for the device...');
    timer = window.setInterval(check, 5000);
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var duid = document.getElementById('ac-duid').value.trim();
    var name = document.getElementById('ac-name').value.trim();
    if (!/^\d{6}$/.test(duid)) { show('Enter the 6-digit code.', 'error'); return; }
    if (!name) { show('Enter a name for the device.', 'error'); return; }
    submit.disabled = true; show('Activating...');
    fetch(dlg.getAttribute('data-activate-url'), {
      method: 'POST', credentials: 'same-origin',
      headers: Object.assign({ 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, jsonHeaders),
      body: JSON.stringify({ duid: duid, name: name })
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok, status: r.status, body: j }; });
    }).then(function (res) {
      if (res.ok) { activated = true; poll(duid); return; }
      var msg = 'Activation failed (' + res.status + ').';
      if (res.body && res.body.errors) { msg = Object.keys(res.body.errors).map(function (k) { return res.body.errors[k].join(' '); }).join(' '); }
      else if (res.body && res.body.message) { msg = res.body.message; }
      show(msg, 'error'); submit.disabled = false;
    }).catch(function () { show('Network error. Try again.', 'error'); submit.disabled = false; });
  });

  function closeDlg() { stop(); dlg.close(); }
  document.getElementById('ac-cancel').addEventListener('click', closeDlg);
  dlg.addEventListener('close', function () { stop(); if (activated) { window.location.reload(); return; } submit.disabled = false; status.className = 'status-line hidden'; });
})();
