/* Files page: rename dialog and upload queue. */
(function () {
  'use strict';
  var csrf = (document.querySelector('meta[name=csrf-token]') || {}).content || '';

  function humanSize(b) {
    var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
    while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
    return (i === 0 ? b : b.toFixed(1)) + ' ' + u[i];
  }

  // Rename / move
  var rdlg = document.getElementById('dlg-rename');
  if (rdlg) {
    document.querySelectorAll('[data-rename]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var isFile = btn.getAttribute('data-kind') === 'file';
        document.getElementById('rename-form').action = btn.getAttribute('data-action');
        document.getElementById('rename-title').textContent = isFile ? 'Rename or move file' : 'Rename folder';
        document.getElementById('rn-name').value = btn.getAttribute('data-name');
        var move = document.getElementById('rn-move'), sel = document.getElementById('rn-folder');
        move.classList.toggle('hidden', !isFile);
        sel.disabled = !isFile;
        if (isFile) { sel.value = btn.getAttribute('data-folder') || ''; }
        rdlg.showModal();
        document.getElementById('rn-name').select();
      });
    });
  }

  // Resolution of a video's player copy
  var resDlg = document.getElementById('dlg-resolution');
  if (resDlg) {
    document.querySelectorAll('[data-resolution]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var current = btn.getAttribute('data-current');
        document.getElementById('resolution-form').action = btn.getAttribute('data-action');
        document.getElementById('res-name').textContent = btn.getAttribute('data-name');
        document.querySelectorAll('#resolution-form input[name=resolution]').forEach(function (r) {
          r.checked = r.value === current;
        });
        document.getElementById('res-legacy').checked = btn.getAttribute('data-legacy') === '1';
        resDlg.showModal();
      });
    });
  }

  // Upload
  var dlg = document.getElementById('dlg-upload');
  if (!dlg) { return; }
  var url = dlg.getAttribute('data-upload-url');
  var folderId = dlg.getAttribute('data-folder-id');
  var exts = JSON.parse(dlg.getAttribute('data-exts') || '[]');
  var maxBytes = parseInt(dlg.getAttribute('data-max-bytes'), 10) || 2147483648;
  var input = document.getElementById('up-input');
  var tbody = document.getElementById('up-rows');
  var wrap = document.getElementById('up-wrap');
  var emptyMsg = document.getElementById('up-empty');
  var allBtn = document.getElementById('up-all');
  var items = [];
  var uploadedAny = false;

  function validate(file) {
    var m = /\.([^.]+)$/.exec(file.name);
    var ext = m ? m[1].toLowerCase() : '';
    if (exts.indexOf(ext) === -1) { return 'File type not allowed (use ' + exts.join(', ') + ')'; }
    if (file.size > maxBytes) { return 'Larger than 2 GB'; }
    if (file.size === 0) { return 'File is empty'; }
    return null;
  }

  function refresh() {
    var has = items.length > 0;
    wrap.classList.toggle('hidden', !has);
    emptyMsg.classList.toggle('hidden', has);
    allBtn.disabled = !items.some(function (it) { return it.state === 'ready' || it.state === 'failed'; });
  }

  function setStatus(it, text, cls) {
    it.status.textContent = '';
    if (it.bar) { it.status.appendChild(it.bar); }
    var s = document.createElement('span');
    s.textContent = text;
    if (cls) { s.className = cls; }
    it.status.appendChild(s);
  }

  function addFile(file) {
    var it = { file: file, state: 'ready', xhr: null };
    var err = validate(file);
    var tr = document.createElement('tr');
    tr.className = 'upload-row' + (err ? ' invalid' : '');
    var tdName = document.createElement('td'); tdName.textContent = file.name;
    var tdSize = document.createElement('td'); tdSize.className = 'num'; tdSize.textContent = humanSize(file.size);
    var tdStatus = document.createElement('td');
    var tdAct = document.createElement('td'); tdAct.className = 'actions-col';
    var bUp = document.createElement('button'); bUp.type = 'button'; bUp.className = 'btn small'; bUp.textContent = 'Upload';
    var bRm = document.createElement('button'); bRm.type = 'button'; bRm.className = 'btn secondary small'; bRm.textContent = 'Remove';
    tdAct.appendChild(bUp); tdAct.appendChild(document.createTextNode(' ')); tdAct.appendChild(bRm);
    tr.appendChild(tdName); tr.appendChild(tdSize); tr.appendChild(tdStatus); tr.appendChild(tdAct);
    tbody.appendChild(tr);
    it.tr = tr; it.status = tdStatus; it.bUp = bUp; it.bRm = bRm;
    if (err) { it.state = 'invalid'; bUp.disabled = true; setStatus(it, err, 'err'); } else { setStatus(it, 'Ready'); }
    bUp.addEventListener('click', function () { upload(it); });
    bRm.addEventListener('click', function () {
      if (it.xhr) { it.xhr.abort(); }
      tr.remove();
      items.splice(items.indexOf(it), 1);
      refresh();
    });
    items.push(it);
  }

  function upload(it) {
    if (it.state !== 'ready' && it.state !== 'failed') { return; }
    it.state = 'uploading';
    it.bUp.disabled = true;
    it.bRm.textContent = 'Cancel';
    var bar = document.createElement('div'); bar.className = 'bar';
    var inner = document.createElement('span'); inner.style.width = '0%'; bar.appendChild(inner);
    it.bar = bar;
    setStatus(it, '0%');
    var fd = new FormData();
    fd.append('file', it.file);
    if (folderId) { fd.append('folder_id', folderId); }
    var xhr = new XMLHttpRequest();
    it.xhr = xhr;
    xhr.open('POST', url);
    xhr.setRequestHeader('X-CSRF-TOKEN', csrf);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.upload.onprogress = function (e) {
      if (e.lengthComputable) {
        var p = Math.round(e.loaded / e.total * 100);
        inner.style.width = p + '%';
        setStatus(it, p + '%');
      }
    };
    xhr.onload = function () {
      it.xhr = null; it.bar = null;
      if (xhr.status >= 200 && xhr.status < 300) {
        it.state = 'done'; uploadedAny = true;
        it.bUp.classList.add('hidden'); it.bRm.textContent = 'Remove';
        setStatus(it, 'Uploaded', '');
      } else {
        var msg = 'Upload failed (' + xhr.status + ')';
        try {
          var j = JSON.parse(xhr.responseText);
          if (j.errors) { msg = Object.keys(j.errors).map(function (k) { return j.errors[k].join(' '); }).join(' '); }
          else if (j.message) { msg = j.message; }
        } catch (x) { /* keep default */ }
        it.state = 'failed'; it.bUp.disabled = false; it.bUp.textContent = 'Retry'; it.bRm.textContent = 'Remove';
        it.tr.classList.add('invalid');
        setStatus(it, msg, 'err');
      }
      refresh();
    };
    xhr.onerror = function () {
      it.xhr = null; it.bar = null; it.state = 'failed'; it.bUp.disabled = false; it.bRm.textContent = 'Remove';
      setStatus(it, 'Network error', 'err'); refresh();
    };
    xhr.onabort = function () { it.xhr = null; };
    xhr.send(fd);
    refresh();
  }

  input.addEventListener('change', function () {
    Array.prototype.forEach.call(input.files, addFile);
    input.value = '';
    refresh();
  });
  allBtn.addEventListener('click', function () {
    items.slice().forEach(function (it) { if (it.state === 'ready') { upload(it); } });
  });
  document.getElementById('up-close').addEventListener('click', function () {
    var busy = items.some(function (it) { return it.state === 'uploading'; });
    if (busy && !window.confirm('Uploads are still running. Cancel them and close?')) { return; }
    items.forEach(function (it) { if (it.xhr) { it.xhr.abort(); } });
    dlg.close();
  });
  dlg.addEventListener('close', function () {
    items.forEach(function (it) { if (it.xhr) { it.xhr.abort(); } });
    if (uploadedAny) { window.location.reload(); }
  });
  refresh();
})();

// While a video is being encoded for players, refresh the list every 15 seconds so its status changes show.
// Not while a dialog is open, because a reload would cancel an upload in progress.
(function () {
  'use strict';
  if (!document.querySelector('[data-reload-while-encoding]')) { return; }
  function tick() {
    if (document.querySelector('dialog[open]')) { setTimeout(tick, 5000); return; }
    window.location.reload();
  }
  setTimeout(tick, 15000);
})();

// Encoding queue dialog: while it is open, fetch the queue every 3 seconds and redraw it.
(function () {
  'use strict';
  var qdlg = document.getElementById('dlg-queue');
  if (!qdlg) { return; }
  var url = qdlg.getAttribute('data-queue-url');
  var summary = document.getElementById('queue-summary');
  var warning = document.getElementById('queue-warning');
  var empty = document.getElementById('queue-empty');
  var wrap = document.getElementById('queue-wrap');
  var rows = document.getElementById('queue-rows');
  var timer = null;
  var busy = false;
  var csrf = (document.querySelector('meta[name=csrf-token]') || {}).content || '';
  var LABELS = { processing: 'Encoding', pending: 'Waiting', failed: 'Failed', stuck: 'Stuck', ready: 'Ready' };

  // Send a retry for one video, then redraw the list.
  function retry(encodeUrl, btn) {
    btn.disabled = true;
    fetch(encodeUrl, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'text/html' } })
      .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } })
      .catch(function () { summary.textContent = 'Could not queue the retry. Try again.'; })
      .then(load);
  }

  function text(tag, value, cls) {
    var el = document.createElement(tag);
    el.textContent = value;
    if (cls) { el.className = cls; }
    return el;
  }

  function countText(counts) {
    var parts = [];
    if (counts.processing) { parts.push(counts.processing + ' encoding'); }
    if (counts.pending) { parts.push(counts.pending + ' waiting'); }
    if (counts.failed) { parts.push(counts.failed + ' failed'); }
    return parts.length ? parts.join(', ') : 'No videos are waiting or encoding.';
  }

  function render(data) {
    summary.textContent = countText(data.counts) + '. Updated ' + new Date(data.checked_at).toLocaleTimeString() + '.';
    // Say why nothing is moving, instead of leaving the queue to sit silently.
    var problem = '';
    if (data.encoder_error) {
      problem = data.encoder_error + ' To install FFmpeg, run: winget install Gyan.FFmpeg';
    } else if (!data.worker.running && data.counts.pending > 0) {
      problem = 'No queue worker is running, so waiting videos will not be encoded. Start it with: php artisan queue:work --timeout=7200 (see the README).';
    }
    warning.textContent = problem;
    warning.classList.toggle('hidden', problem === '');
    rows.textContent = '';
    data.items.forEach(function (it) {
      var tr = document.createElement('tr');
      tr.appendChild(text('td', it.name));
      tr.appendChild(text('td', it.folder, 'muted'));
      tr.appendChild(text('td', LABELS[it.status] || it.status, 'queue-status ' + it.status));
      tr.appendChild(text('td', it.error || (it.status === 'ready' ? 'Ready for players' : ''), it.error ? 'queue-error' : 'muted'));
      var act = document.createElement('td');
      if (it.encode_url) {
        var b = text('button', 'Retry', 'btn secondary small');
        b.type = 'button';
        b.addEventListener('click', function () { retry(it.encode_url, b); });
        act.appendChild(b);
      }
      tr.appendChild(act);
      rows.appendChild(tr);
    });
    var has = data.items.length > 0;
    wrap.classList.toggle('hidden', !has);
    empty.classList.toggle('hidden', has);
  }

  function load() {
    if (busy) { return; }
    busy = true;
    fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
      .then(render)
      .catch(function () { summary.textContent = 'Could not load the queue. Trying again...'; })
      .then(function () { busy = false; });
  }

  document.querySelectorAll('[data-open="dlg-queue"]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      load();
      clearInterval(timer);
      timer = setInterval(load, 3000);
    });
  });
  qdlg.addEventListener('close', function () { clearInterval(timer); timer = null; });
})();
