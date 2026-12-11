/* Add-track staging page. Nothing is saved until the form is posted. */
(function () {
  'use strict';
  var stage = document.getElementById('stage');
  if (!stage) { return; }
  var pickerUrl = stage.getAttribute('data-picker-url');
  var apps = [];
  try { apps = JSON.parse(stage.getAttribute('data-apps') || '[]'); } catch (e) { apps = []; }
  var rowsEl = document.getElementById('stage-rows');
  var items = [];
  var NEEDS_DURATION_URL = ['picture', 'web', 'youtube'];

  function humanSize(b) {
    var u = ['B', 'KB', 'MB', 'GB'], i = 0; b = b || 0;
    while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
    return (i === 0 ? b : b.toFixed(1)) + ' ' + u[i];
  }
  function el(tag, text, cls) { var e = document.createElement(tag); if (text != null) { e.textContent = text; } if (cls) { e.className = cls; } return e; }
  function needsDuration(it) {
    if (it.source === 'widget') { return true; }
    if (it.source === 'url') { return NEEDS_DURATION_URL.indexOf(it.url_type) !== -1; }
    return !(it.kind === 'video' || it.kind === 'audio');
  }

  // Source switcher
  var sel = document.getElementById('source');
  sel.addEventListener('change', function () {
    document.querySelectorAll('[data-source-panel]').forEach(function (p) { p.classList.add('hidden'); });
    document.getElementById('src-' + sel.value).classList.remove('hidden');
  });

  function render() {
    rowsEl.textContent = '';
    items.forEach(function (it, idx) {
      var tr = document.createElement('tr');
      tr.appendChild(el('td', it.name));
      tr.appendChild(el('td', it.label));
      var tdD = document.createElement('td');
      if (needsDuration(it)) {
        var inp = document.createElement('input'); inp.type = 'number'; inp.min = '1'; inp.style.width = '110px';
        inp.value = it.duration_sec || ''; inp.setAttribute('aria-label', 'Length in seconds for ' + it.name);
        inp.addEventListener('input', function () { it.duration_sec = inp.value; });
        tdD.appendChild(inp);
      } else { tdD.appendChild(el('span', it.duration_sec ? it.duration_sec + ' (from file)' : 'From file', 'muted')); }
      tr.appendChild(tdD);
      var tdA = el('td', null, 'actions-col');
      var rm = el('button', 'Remove', 'btn secondary small'); rm.type = 'button';
      rm.addEventListener('click', function () { items.splice(idx, 1); render(); });
      tdA.appendChild(rm); tr.appendChild(tdA);
      rowsEl.appendChild(tr);
    });
    var has = items.length > 0;
    document.getElementById('stage-wrap').classList.toggle('hidden', !has);
    document.getElementById('stage-empty').classList.toggle('hidden', has);
    document.getElementById('stage-count').textContent = items.length + (items.length === 1 ? ' track' : ' tracks');
    document.querySelectorAll('[data-commit]').forEach(function (b) { b.disabled = !has; });
  }

  // External source
  document.getElementById('ex-add').addEventListener('click', function () {
    var name = document.getElementById('ex-name').value.trim();
    var url = document.getElementById('ex-url').value.trim();
    var type = document.getElementById('ex-type').value;
    var dur = document.getElementById('ex-dur').value;
    var err = document.getElementById('ex-err');
    err.textContent = '';
    if (!name) { err.textContent = 'Enter a name.'; return; }
    if (!/^https?:\/\/\S+$/i.test(url)) { err.textContent = 'Enter a full URL starting with http:// or https://.'; return; }
    if (NEEDS_DURATION_URL.indexOf(type) !== -1 && !(parseInt(dur, 10) > 0)) { err.textContent = 'Enter a length in seconds for this type.'; return; }
    items.push({ source: 'url', name: name, url: url, url_type: type, duration_sec: dur, label: 'Link: ' + type });
    document.getElementById('ex-name').value = ''; document.getElementById('ex-url').value = ''; document.getElementById('ex-dur').value = '';
    render();
  });

  // Widget
  var wdAdd = document.getElementById('wd-add');
  if (wdAdd) {
    wdAdd.addEventListener('click', function () {
      var id = document.getElementById('wd-app').value;
      var dur = document.getElementById('wd-dur').value;
      var err = document.getElementById('wd-err');
      err.textContent = '';
      if (!(parseInt(dur, 10) > 0)) { err.textContent = 'Enter a length in seconds.'; return; }
      var app = apps.filter(function (a) { return String(a.id) === String(id); })[0];
      if (!app) { return; }
      items.push({ source: 'widget', app_id: app.id, name: app.name, duration_sec: dur, label: 'Widget' });
      render();
    });
  }

  // Cloud picker
  var dlg = document.getElementById('dlg-picker');
  var pkRows = document.getElementById('pk-rows');
  var pkCrumbs = document.getElementById('pk-crumbs');
  var pkErr = document.getElementById('pk-err');
  var chosen = {}; // id -> file object, kept across folders

  function updCount() {
    var n = Object.keys(chosen).length;
    document.getElementById('pk-selcount').textContent = n ? n + ' selected' : '';
  }
  function load(folderId) {
    pkErr.textContent = '';
    var q = folderId ? '?folder=' + encodeURIComponent(folderId) : '';
    fetch(pickerUrl + q, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) { throw new Error('Could not load files (' + r.status + ')'); } return r.json(); })
      .then(function (d) {
        pkCrumbs.textContent = '';
        var root = el('button', 'All files', 'link-btn'); root.type = 'button'; root.addEventListener('click', function () { load(null); });
        pkCrumbs.appendChild(root);
        (d.breadcrumbs || []).forEach(function (c) {
          pkCrumbs.appendChild(document.createTextNode(' / '));
          var b = el('button', c.name, 'link-btn'); b.type = 'button'; b.addEventListener('click', function () { load(c.id); });
          pkCrumbs.appendChild(b);
        });
        pkRows.textContent = '';
        (d.folders || []).forEach(function (f) {
          var tr = document.createElement('tr');
          tr.appendChild(document.createElement('td'));
          var td = document.createElement('td'); td.colSpan = 3;
          var b = el('button', f.name, 'link-btn'); b.type = 'button'; b.addEventListener('click', function () { load(f.id); });
          td.appendChild(el('span', 'Folder: ', 'muted')); td.appendChild(b); tr.appendChild(td); pkRows.appendChild(tr);
        });
        (d.files || []).forEach(function (f) {
          var tr = document.createElement('tr');
          var c = document.createElement('td'); c.className = 'check-col';
          var cb = document.createElement('input'); cb.type = 'checkbox'; cb.checked = !!chosen[f.id]; cb.setAttribute('aria-label', 'Select ' + f.name);
          cb.addEventListener('change', function () { if (cb.checked) { chosen[f.id] = f; } else { delete chosen[f.id]; } updCount(); });
          c.appendChild(cb); tr.appendChild(c);
          tr.appendChild(el('td', f.name)); tr.appendChild(el('td', f.kind)); tr.appendChild(el('td', humanSize(f.size), 'num'));
          pkRows.appendChild(tr);
        });
        if (!(d.folders || []).length && !(d.files || []).length) {
          var tr = document.createElement('tr'); var td = el('td', 'This folder is empty.', 'muted'); td.colSpan = 4; tr.appendChild(td); pkRows.appendChild(tr);
        }
        updCount();
      })
      .catch(function (e) { pkErr.textContent = e.message || 'Could not load files.'; });
  }
  document.getElementById('open-picker').addEventListener('click', function () { chosen = {}; load(null); dlg.showModal(); });
  document.getElementById('pk-cancel').addEventListener('click', function () { dlg.close(); });
  document.getElementById('pk-select').addEventListener('click', function () {
    Object.keys(chosen).forEach(function (id) {
      var f = chosen[id];
      items.push({ source: 'file', file_id: f.id, name: f.name, kind: f.kind, duration_sec: f.duration_sec || '', label: 'Cloud: ' + f.kind });
    });
    dlg.close(); render();
  });

  // Commit
  var form = document.getElementById('stage-form');
  form.addEventListener('submit', function (e) {
    var err = document.getElementById('stage-err'); err.textContent = '';
    if (!items.length) { e.preventDefault(); return; }
    for (var k = 0; k < items.length; k++) {
      if (needsDuration(items[k]) && !(parseInt(items[k].duration_sec, 10) > 0)) {
        e.preventDefault(); err.textContent = 'Enter a length in seconds for "' + items[k].name + '".'; return;
      }
    }
    form.querySelectorAll('input[data-item]').forEach(function (i) { i.remove(); });
    items.forEach(function (it, i) {
      ['source', 'file_id', 'app_id', 'name', 'url', 'url_type', 'duration_sec'].forEach(function (key) {
        if (it[key] === undefined || it[key] === null || it[key] === '') { return; }
        var h = document.createElement('input'); h.type = 'hidden'; h.setAttribute('data-item', '1');
        h.name = 'items[' + i + '][' + key + ']'; h.value = it[key]; form.appendChild(h);
      });
    });
  });
  render();
})();
