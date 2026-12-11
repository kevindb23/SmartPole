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

  var initUrl = dlg.getAttribute('data-init-url');
  var completeUrl = dlg.getAttribute('data-complete-url');

  function errText(xhr, fallback) {
    var msg = fallback;
    try {
      var j = JSON.parse(xhr.responseText);
      if (j.errors) { msg = Object.keys(j.errors).map(function (k) { return j.errors[k].join(' '); }).join(' '); }
      else if (j.message) { msg = j.message; }
    } catch (x) { /* keep default */ }
    return msg;
  }

  function postJson(u, body, cb) {
    var xhr = new XMLHttpRequest();
    xhr.open('POST', u);
    xhr.setRequestHeader('X-CSRF-TOKEN', csrf);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('Content-Type', 'application/json');
    xhr.onload = function () {
      var j = null;
      try { j = JSON.parse(xhr.responseText); } catch (x) { /* not json */ }
      cb(xhr.status >= 200 && xhr.status < 300, j, xhr);
    };
    xhr.onerror = function () { cb(false, null, null); };
    xhr.send(JSON.stringify(body));
    return xhr;
  }

  function fail(it, msg) {
    it.xhr = null; it.bar = null; it.state = 'failed';
    it.bUp.disabled = false; it.bUp.textContent = 'Retry'; it.bRm.textContent = 'Remove';
    it.tr.classList.add('invalid');
    setStatus(it, msg, 'err');
    refresh();
  }

  // Duration of a local video/audio file, read in the browser (null if the browser cannot tell).
  function readDuration(file, kindIsVideo, cb) {
    var el = document.createElement(kindIsVideo ? 'video' : 'audio');
    var u = URL.createObjectURL(file), done = false;
    function end(v) {
      if (done) { return; }
      done = true; URL.revokeObjectURL(u); el.removeAttribute('src');
      cb(isFinite(v) && v > 0 ? v : null);
    }
    el.preload = 'metadata';
    el.onloadedmetadata = function () { end(el.duration); };
    el.onerror = function () { end(null); };
    setTimeout(function () { end(null); }, 8000);
    el.src = u;
  }

  // Direct mode: ask the server for a presigned PUT URL, PUT the bytes to the bucket, then tell the server to verify.
  function uploadDirect(it, plan) {
    it.state = 'uploading';
    it.bUp.disabled = true;
    it.bRm.textContent = 'Cancel';
    var bar = document.createElement('div'); bar.className = 'bar';
    var inner = document.createElement('span'); inner.style.width = '0%'; bar.appendChild(inner);
    it.bar = bar;
    setStatus(it, '0%');
    var m = /\.([^.]+)$/.exec(it.file.name), ext = m ? m[1].toLowerCase() : '';
    var isVideo = ext === 'mp4' || ext === 'avi', isAudio = ext === 'mp3' || ext === 'wav';
    var xhr = new XMLHttpRequest();
    it.xhr = xhr;
    xhr.open('PUT', plan.upload_url);
    Object.keys(plan.headers || {}).forEach(function (h) { xhr.setRequestHeader(h, plan.headers[h]); });
    xhr.upload.onprogress = function (e) {
      if (e.lengthComputable) {
        var p = Math.round(e.loaded / e.total * 99);
        inner.style.width = p + '%';
        setStatus(it, p + '%');
      }
    };
    xhr.onload = function () {
      it.xhr = null;
      if (xhr.status < 200 || xhr.status >= 300) { fail(it, 'Upload to storage failed (' + xhr.status + ')'); return; }
      inner.style.width = '100%';
      setStatus(it, 'Checking file...');
      function complete(duration) {
        var body = { token: plan.token };
        if (duration !== null) { body.duration_sec = duration; }
        it.xhr = postJson(completeUrl, body, function (ok, j, x) {
          it.xhr = null; it.bar = null;
          if (ok) {
            it.state = 'done'; uploadedAny = true;
            it.bUp.classList.add('hidden'); it.bRm.textContent = 'Remove';
            setStatus(it, 'Uploaded', '');
            refresh();
          } else {
            fail(it, x ? errText(x, 'Could not verify the upload (' + x.status + ')') : 'Network error');
          }
        });
      }
      if (isVideo || isAudio) { readDuration(it.file, isVideo, complete); } else { complete(null); }
    };
    xhr.onerror = function () { fail(it, 'Network error (is the storage CORS rule set?)'); };
    xhr.onabort = function () { it.xhr = null; };
    xhr.send(it.file);
    refresh();
  }

  function upload(it) {
    if (it.state !== 'ready' && it.state !== 'failed') { return; }
    if (!initUrl) { uploadMultipart(it); return; }
    it.state = 'checking';
    it.bUp.disabled = true;
    setStatus(it, 'Preparing...');
    it.xhr = postJson(initUrl, { name: it.file.name, size: it.file.size, folder_id: folderId ? parseInt(folderId, 10) : null, content_type: it.file.type || '' },
      function (ok, j, x) {
        it.xhr = null;
        if (!ok) { fail(it, x ? errText(x, 'Upload failed (' + x.status + ')') : 'Network error'); return; }
        if (j && j.direct) { uploadDirect(it, j); return; }
        it.state = 'ready';
        uploadMultipart(it);
      });
    refresh();
  }

  function uploadMultipart(it) {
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
