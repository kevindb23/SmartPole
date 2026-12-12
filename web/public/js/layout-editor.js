/* Broadcast layout editor: screen size, custom boxes, drag content onto boxes, focus box, preview.
   Vanilla JS. Geometry lives in layout-math.js (also used by the node tests). */
(function () {
  'use strict';
  var root = document.getElementById('layout-editor');
  var M = window.LayoutMath;
  if (!root || !M) { return; }
  var cfg = JSON.parse(document.getElementById('le-config').textContent);
  var readonly = root.getAttribute('data-readonly') === '1';
  var $ = function (id) { return document.getElementById(id); };
  var canvas = $('le-canvas');
  var COLORS = ['#cfe3df', '#e1e6c9', '#ecdcc6', '#d6dff0', '#ead4dc', '#dcdcdc'];

  var st = {
    mode: cfg.mode === 'custom' ? 'custom' : 'preset',
    preset: cfg.preset, W: cfg.width, H: cfg.height,
    focusMode: cfg.focusMode || 'none', focusZone: cfg.focusZone,
    zones: JSON.parse(JSON.stringify(cfg.customZones)),
    sel: [], unit: 'pct', dirty: false, guides: [], cw: 0, ch: 0
  };
  var plById = {};
  cfg.playlists.forEach(function (p) { plById[p.id] = p; });
  var undoStack = [], redoStack = [];

  /* ---------- helpers ---------- */
  function snapshot() { return JSON.stringify({ zones: st.zones, fm: st.focusMode, fz: st.focusZone, pr: st.preset, W: st.W, H: st.H, mode: st.mode }); }
  function restore(s) {
    var o = JSON.parse(s);
    st.zones = o.zones; st.focusMode = o.fm; st.focusZone = o.fz; st.preset = o.pr; st.W = o.W; st.H = o.H; st.mode = o.mode;
    st.sel = st.sel.filter(function (id) { return viewZones().some(function (z) { return z.id === id; }); });
  }
  function commit() {
    var s = snapshot();
    if (undoStack.length && undoStack[undoStack.length - 1] === s) { return; }
    undoStack.push(s); if (undoStack.length > 100) { undoStack.shift(); }
    redoStack = []; st.dirty = true; updateButtons();
  }
  function say(text, bad) { var m = $('le-msg'); m.textContent = text || ''; m.className = 'le-msg' + (bad ? ' bad' : text ? ' ok' : ''); }
  function px(v) { return Math.round(v); }
  function presetPickers(i) { return document.querySelectorAll('[data-picker][data-field="zones[' + i + '][]"]'); }
  function presetContent(i) {
    var res = { loopback: [], advertising: [] }, pk = presetPickers(i);
    ['loopback', 'advertising'].forEach(function (k, n) {
      if (!pk[n]) { return; }
      pk[n].querySelectorAll('li[data-id]').forEach(function (li) { res[k].push(parseInt(li.getAttribute('data-id'), 10)); });
    });
    return res;
  }
  function viewZones() {
    if (st.mode === 'custom') { return st.zones; }
    return cfg.presetZones.map(function (z) { return Object.assign({}, z, presetContent(z.id)); });
  }
  function byId(id) { var a = viewZones().filter(function (z) { return z.id === id; }); return a[0] || null; }
  function selZones() { return st.sel.map(byId).filter(Boolean); }
  function nextId() { var used = st.zones.map(function (z) { return z.id; }); for (var i = 0; i < 64; i++) { if (used.indexOf(i) === -1) { return i; } } return null; }
  function dimText(z) { return px(z.w / 100 * st.W) + ' x ' + px(z.h / 100 * st.H) + ' px, ' + M.round(z.w, 1) + ' x ' + M.round(z.h, 1) + '%'; }

  /* ---------- canvas ---------- */
  function layoutCanvas() {
    var wrap = canvas.parentNode, avail = Math.max(wrap.clientWidth - 2, 160), maxH = 440;
    var k = Math.min(avail / st.W, maxH / st.H);
    st.cw = Math.max(Math.round(st.W * k), 60); st.ch = Math.max(Math.round(st.H * k), 60);
    canvas.style.width = st.cw + 'px'; canvas.style.height = st.ch + 'px';
    canvas.classList.toggle('grid', $('le-grid').checked);
  }

  function render() {
    layoutCanvas();
    canvas.textContent = '';
    for (var gi = 1; gi < 10; gi++) {
      ['v', 'h'].forEach(function (a) { var l = document.createElement('div'); l.className = 'le-gl ' + a; if (a === 'v') { l.style.left = gi * 10 + '%'; } else { l.style.top = gi * 10 + '%'; } canvas.appendChild(l); });
    }
    var zs = viewZones();
    zs.forEach(function (z, idx) {
      var b = document.createElement('div');
      var isFocus = st.focusZone === z.id && st.focusMode !== 'none';
      b.className = 'le-box' + (st.sel.indexOf(z.id) !== -1 ? ' sel' : '') + (isFocus ? ' focus' : '');
      b.setAttribute('data-id', z.id);
      b.style.left = z.x + '%'; b.style.top = z.y + '%'; b.style.width = z.w + '%'; b.style.height = z.h + '%';
      b.style.zIndex = String(10 + (z.z || 0));
      b.style.background = COLORS[idx % COLORS.length];
      b.setAttribute('role', 'button'); b.tabIndex = 0;
      b.setAttribute('aria-label', z.name + ', ' + dimText(z));
      var n = (z.loopback || []).length + (z.advertising || []).length;
      var label = document.createElement('span'); label.className = 'le-name'; label.textContent = z.name; b.appendChild(label);
      var dim = document.createElement('span'); dim.className = 'le-dim'; dim.textContent = dimText(z); b.appendChild(dim);
      var sum = document.createElement('span'); sum.className = 'le-sum';
      sum.textContent = n ? n + (n === 1 ? ' playlist: ' : ' playlists: ') + (z.loopback || []).concat(z.advertising || []).map(function (id) { return plById[id] ? plById[id].name : '?'; }).join(', ') : 'No content yet';
      b.appendChild(sum);
      if (isFocus) { var f = document.createElement('span'); f.className = 'le-tag'; f.textContent = 'Focus'; b.appendChild(f); }
      if (st.mode === 'custom' && !readonly && st.sel.length === 1 && st.sel[0] === z.id) {
        ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'].forEach(function (h) {
          var hd = document.createElement('span'); hd.className = 'le-h le-h-' + h; hd.setAttribute('data-h', h); b.appendChild(hd);
        });
      }
      canvas.appendChild(b);
    });
    var g = document.createElement('div'); g.className = 'le-guides'; g.id = 'le-guides'; canvas.appendChild(g);
    drawGuides();
    syncControls(); drawPreview();
  }

  function drawGuides() {
    var g = $('le-guides'); if (!g) { return; }
    g.textContent = '';
    st.guides.forEach(function (o) {
      var l = document.createElement('div'); l.className = 'le-guide ' + o.axis;
      if (o.axis === 'x') { l.style.left = o.pos + '%'; } else { l.style.top = o.pos + '%'; }
      g.appendChild(l);
    });
  }

  function numbersFor(z) {
    var f = st.unit === 'px' ? { x: z.x / 100 * st.W, y: z.y / 100 * st.H, w: z.w / 100 * st.W, h: z.h / 100 * st.H } : z, d = st.unit === 'px' ? 0 : 1;
    $('le-x').value = M.round(f.x, d); $('le-y').value = M.round(f.y, d); $('le-bw').value = M.round(f.w, d); $('le-bh').value = M.round(f.h, d);
  }

  function syncControls() {
    var custom = st.mode === 'custom';
    document.querySelectorAll('[data-le-mode]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-le-mode') === st.mode ? 'true' : 'false'); });
    var ps = document.getElementById('zones-form'); if (ps) { ps.closest('section').hidden = custom; }
    var lf = document.getElementById('layout-form'); if (lf) { lf.closest('section').hidden = custom; }
    $('le-size').value = st.preset; $('le-w').value = st.W; $('le-h').value = st.H;
    $('le-w').disabled = $('le-h').disabled = st.preset !== 'custom' || readonly;
    $('le-focus-mode').value = st.focusMode;
    $('le-info').textContent = st.W + ' x ' + st.H + ' px, ' + (custom ? st.zones.length + ' of ' + cfg.maxZones + ' boxes' : 'preset layout, boxes are fixed');
    $('le-palette').hidden = !custom || readonly;
    var zs = selZones(), ins = $('le-inspector');
    ins.hidden = zs.length === 0;
    if (zs.length) {
      var z = zs[0];
      $('le-name').value = z.name; $('le-name').disabled = !custom || readonly;
      numbersFor(z);
      ['le-x', 'le-y', 'le-bw', 'le-bh'].forEach(function (i) { $(i).disabled = !custom || readonly || zs.length > 1; });
      $('le-fit').value = z.fit || 'contain'; $('le-fit').disabled = !custom || readonly;
      $('le-focus').checked = st.focusZone === z.id && st.focusMode !== 'none';
      $('le-focus').disabled = readonly;
      document.querySelectorAll('[data-le-unit]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-le-unit') === st.unit ? 'true' : 'false'); });
      renderContentList(z);
    }
    updateButtons();
  }

  function renderContentList(z) {
    var ul = $('le-content'); ul.textContent = '';
    ['loopback', 'advertising'].forEach(function (kind) {
      (z[kind] || []).forEach(function (id, i) {
        var li = document.createElement('li'); li.setAttribute('data-id', id);
        var s = document.createElement('span'); s.textContent = (plById[id] ? plById[id].name : 'Playlist ' + id) + ' (' + kind + ')'; li.appendChild(s);
        if (!readonly) {
          if (st.mode === 'custom') {
            [['Up', -1], ['Down', 1]].forEach(function (a) {
              var b = document.createElement('button'); b.type = 'button'; b.className = 'btn secondary small'; b.textContent = a[0];
              b.addEventListener('click', function () { moveContent(z, kind, i, a[1]); });
              li.appendChild(b);
            });
          }
          var r = document.createElement('button'); r.type = 'button'; r.className = 'btn danger small'; r.textContent = 'Remove';
          r.addEventListener('click', function () { removeContent(z, kind, id); });
          li.appendChild(r);
        }
        ul.appendChild(li);
      });
    });
    if (!ul.children.length) { var n = document.createElement('li'); n.className = 'none'; n.textContent = 'No playlists'; ul.appendChild(n); }
    var sel = $('le-add-pl'), cur = sel.value; sel.textContent = '';
    var o0 = document.createElement('option'); o0.value = ''; o0.textContent = 'Choose a playlist'; sel.appendChild(o0);
    cfg.playlists.forEach(function (p) { var o = document.createElement('option'); o.value = p.id; o.textContent = p.name + ' (' + p.kind + ')'; sel.appendChild(o); });
    sel.value = cur; sel.disabled = $('le-add-pl-btn').disabled = readonly;
  }

  function updateButtons() {
    $('le-undo').disabled = undoStack.length <= 1; $('le-redo').disabled = redoStack.length === 0;
    var custom = st.mode === 'custom' && !readonly;
    $('le-add').disabled = !custom || st.zones.length >= cfg.maxZones;
    ['le-front', 'le-back', 'le-del'].forEach(function (i) { $(i).disabled = !custom; });
    document.querySelectorAll('[data-le-align]').forEach(function (b) { b.disabled = !custom; });
    $('le-dup').disabled = !custom || st.zones.length >= cfg.maxZones;
  }

  /* ---------- content assignment ---------- */
  function addContent(z, id) {
    var p = plById[id]; if (!p) { return; }
    if (st.mode === 'custom') {
      var list = z[p.kind]; if (list.indexOf(id) === -1) { list.push(id); commit(); }
    } else {
      var pk = presetPickers(z.id)[p.kind === 'advertising' ? 1 : 0]; if (!pk) { return; }
      var sel = pk.querySelector('[data-select]'), add = pk.querySelector('[data-add]'); if (!sel || !add) { return; }
      sel.value = String(id); add.click(); st.dirty = true; say('Added. Press Save zones below to keep the content of preset boxes.');
    }
    render();
  }
  function removeContent(z, kind, id) {
    if (st.mode === 'custom') { z[kind] = z[kind].filter(function (x) { return x !== id; }); commit(); }
    else {
      var pk = presetPickers(z.id)[kind === 'advertising' ? 1 : 0];
      var li = pk && pk.querySelector('li[data-id="' + id + '"]'); if (li) { var b = li.querySelector('[data-remove]'); if (b) { b.click(); } }
      st.dirty = true;
    }
    render();
  }
  function moveContent(z, kind, i, d) {
    var a = z[kind], j = i + d; if (j < 0 || j >= a.length) { return; }
    var t = a[i]; a[i] = a[j]; a[j] = t; commit(); render();
  }

  /* ---------- editing operations (custom mode) ---------- */
  function newZone(x, y, w, h) {
    var id = nextId(); if (id === null || st.zones.length >= cfg.maxZones) { say('You can have at most ' + cfg.maxZones + ' boxes.', true); return null; }
    var b = M.fit({ x: x, y: y, w: w, h: h });
    var z = { id: id, name: 'Box ' + (st.zones.length + 1), x: b.x, y: b.y, w: b.w, h: b.h, z: st.zones.length, fit: 'contain', loopback: [], advertising: [] };
    st.zones.push(z); return z;
  }
  function addBox(cx, cy) {
    if (st.mode !== 'custom') { st.mode = 'custom'; st.sel = []; }
    var z = newZone((cx === undefined ? 50 : cx) - 20, (cy === undefined ? 50 : cy) - 20, 40, 40); if (!z) { render(); return; }
    st.sel = [z.id]; commit(); render();
  }
  function setBox(z, b) { z.x = b.x; z.y = b.y; z.w = b.w; z.h = b.h; }
  function doAlign(mode) {
    var zs = selZones(); if (!zs.length || st.mode !== 'custom') { return; }
    var res = M.align(zs.map(function (z) { return { x: z.x, y: z.y, w: z.w, h: z.h }; }), mode);
    zs.forEach(function (z, i) { setBox(z, res[i]); }); commit(); render();
  }
  function reorderZ(dir) {
    var zs = selZones(); if (!zs.length) { return; }
    zs.forEach(function (z) { z.z = Math.max(0, Math.min(99, (z.z || 0) + dir)); }); commit(); render();
  }
  function duplicate() {
    var out = [];
    selZones().forEach(function (z) {
      var n = newZone(Math.min(z.x + 3, 100 - z.w), Math.min(z.y + 3, 100 - z.h), z.w, z.h); if (!n) { return; }
      n.name = (z.name + ' copy').slice(0, 40); n.fit = z.fit; n.z = Math.min(99, (z.z || 0) + 1); n.loopback = z.loopback.slice(); n.advertising = z.advertising.slice(); out.push(n.id);
    });
    if (out.length) { st.sel = out; commit(); }
    render();
  }
  function del() {
    if (!st.sel.length || st.mode !== 'custom') { return; }
    st.zones = st.zones.filter(function (z) { return st.sel.indexOf(z.id) === -1; });
    if (st.sel.indexOf(st.focusZone) !== -1) { st.focusZone = null; st.focusMode = 'none'; }
    st.sel = []; commit(); render();
  }
  function setSize(w, h) {
    st.W = Math.max(cfg.min, Math.min(cfg.max, parseInt(w, 10) || st.W)); st.H = Math.max(cfg.min, Math.min(cfg.max, parseInt(h, 10) || st.H));
  }

  /* ---------- pointer interaction ---------- */
  var drag = null;
  function pct(e) { var r = canvas.getBoundingClientRect(); return { x: (e.clientX - r.left) / r.width * 100, y: (e.clientY - r.top) / r.height * 100 }; }
  function unionOf(list) {
    var x1 = Math.min.apply(null, list.map(function (o) { return o.x; })), y1 = Math.min.apply(null, list.map(function (o) { return o.y; }));
    var x2 = Math.max.apply(null, list.map(function (o) { return o.x + o.w; })), y2 = Math.max.apply(null, list.map(function (o) { return o.y + o.h; }));
    return { x: x1, y: y1, w: x2 - x1, h: y2 - y1 };
  }
  canvas.addEventListener('pointerdown', function (e) {
    var boxEl = e.target.closest('.le-box');
    if (!boxEl) { st.sel = []; render(); return; }
    var id = parseInt(boxEl.getAttribute('data-id'), 10);
    var handle = e.target.getAttribute && e.target.getAttribute('data-h');
    if (e.shiftKey) { st.sel = st.sel.indexOf(id) === -1 ? st.sel.concat([id]) : st.sel.filter(function (x) { return x !== id; }); render(); return; }
    if (st.sel.indexOf(id) === -1) { st.sel = [id]; render(); }
    if (st.mode !== 'custom' || readonly) { return; }
    drag = { type: handle ? 'resize' : 'move', handle: handle, start: pct(e), orig: selZones().map(function (z) { return { id: z.id, x: z.x, y: z.y, w: z.w, h: z.h }; }), moved: false };
    try { canvas.setPointerCapture(e.pointerId); } catch (err) { /* ignore */ }
    e.preventDefault();
  });
  canvas.addEventListener('pointermove', function (e) {
    if (!drag) { return; }
    var p = pct(e), dx = p.x - drag.start.x, dy = p.y - drag.start.y;
    var tolX = 6 / st.cw * 100, tolY = 6 / st.ch * 100, snapOn = $('le-snap').checked && !e.altKey;
    var others = st.zones.filter(function (z) { return drag.orig.every(function (o) { return o.id !== z.id; }); });
    st.guides = [];
    if (drag.type === 'move') {
      var union = unionOf(drag.orig);
      var moved = M.fit({ x: union.x + dx, y: union.y + dy, w: union.w, h: union.h });
      if (snapOn) { var r = M.snapMove(moved, others, tolX, tolY); moved = r.box; st.guides = r.guides; }
      var ddx = moved.x - union.x, ddy = moved.y - union.y;
      drag.orig.forEach(function (o) { setBox(byId(o.id), M.fit({ x: o.x + ddx, y: o.y + ddy, w: o.w, h: o.h })); });
    } else {
      var o0 = drag.orig[0], nb = M.resize(o0, drag.handle, dx, dy);
      if (snapOn) { var rs = M.snapResize(nb, drag.handle, others, tolX, tolY); nb = rs.box; st.guides = rs.guides; }
      setBox(byId(o0.id), nb);
    }
    drag.moved = true; liveUpdate();
  });
  function endDrag() { if (!drag) { return; } var m = drag.moved; drag = null; st.guides = []; if (m) { commit(); } render(); }
  canvas.addEventListener('pointerup', endDrag);
  canvas.addEventListener('pointercancel', endDrag);
  function liveUpdate() {
    selZones().forEach(function (z) {
      var el = canvas.querySelector('.le-box[data-id="' + z.id + '"]'); if (!el) { return; }
      el.style.left = z.x + '%'; el.style.top = z.y + '%'; el.style.width = z.w + '%'; el.style.height = z.h + '%';
      var d = el.querySelector('.le-dim'); if (d) { d.textContent = dimText(z); }
    });
    drawGuides();
    var z = selZones()[0]; if (z) { numbersFor(z); }
    drawPreview();
  }

  /* ---------- drag and drop (palette tile, playlists) ---------- */
  $('le-template').addEventListener('dragstart', function (e) { e.dataTransfer.setData('text/plain', JSON.stringify({ type: 'box' })); e.dataTransfer.effectAllowed = 'copy'; });
  function clearDrop() { canvas.querySelectorAll('.le-box.drop').forEach(function (x) { x.classList.remove('drop'); }); }
  canvas.addEventListener('dragover', function (e) {
    e.preventDefault(); e.dataTransfer.dropEffect = 'copy';
    var b = e.target.closest('.le-box'); clearDrop(); if (b) { b.classList.add('drop'); }
  });
  canvas.addEventListener('dragleave', function (e) { if (e.target === canvas) { clearDrop(); } });
  canvas.addEventListener('drop', function (e) {
    e.preventDefault(); if (readonly) { return; }
    var data; try { data = JSON.parse(e.dataTransfer.getData('text/plain')); } catch (err) { return; }
    clearDrop();
    var p = pct(e);
    if (data.type === 'box') { addBox(p.x, p.y); return; }
    if (data.type === 'playlist') {
      var b = e.target.closest('.le-box'); if (!b) { say('Drop the playlist onto a box.', true); return; }
      var z = byId(parseInt(b.getAttribute('data-id'), 10)); if (z) { addContent(z, data.id); say(''); }
    }
  });
  function buildChips() {
    var host = $('le-playlists'); host.textContent = '';
    if (!cfg.playlists.length) { host.textContent = 'No playlists yet. Create one under Loopback playlists.'; return; }
    cfg.playlists.forEach(function (p) {
      var c = document.createElement('div'); c.className = 'le-chip'; c.draggable = !readonly; c.textContent = p.name; c.title = p.kind + ' playlist';
      c.addEventListener('dragstart', function (e) { e.dataTransfer.setData('text/plain', JSON.stringify({ type: 'playlist', id: p.id })); e.dataTransfer.effectAllowed = 'copy'; });
      host.appendChild(c);
    });
  }

  /* ---------- keyboard ---------- */
  root.addEventListener('keydown', function (e) {
    var tag = (e.target.tagName || '').toLowerCase();
    var typing = tag === 'input' || tag === 'select' || tag === 'textarea';
    if ((e.ctrlKey || e.metaKey) && !typing) {
      var k = e.key.toLowerCase();
      if (k === 'z' && !e.shiftKey) { e.preventDefault(); undo(); return; }
      if (k === 'y' || (k === 'z' && e.shiftKey)) { e.preventDefault(); redo(); return; }
    }
    if (typing || st.mode !== 'custom' || readonly || !st.sel.length) { return; }
    var step = e.shiftKey ? 5 : 1, dx = 0, dy = 0;
    if (e.key === 'ArrowLeft') { dx = -step; } else if (e.key === 'ArrowRight') { dx = step; } else if (e.key === 'ArrowUp') { dy = -step; } else if (e.key === 'ArrowDown') { dy = step; }
    else if (e.key === 'Delete') { e.preventDefault(); del(); return; }
    else { return; }
    e.preventDefault();
    selZones().forEach(function (z) { setBox(z, M.fit({ x: z.x + dx, y: z.y + dy, w: z.w, h: z.h })); });
    commit(); render();
    var first = canvas.querySelector('.le-box.sel'); if (first) { first.focus(); }
  });
  function undo() { if (undoStack.length <= 1) { return; } redoStack.push(undoStack.pop()); restore(undoStack[undoStack.length - 1]); st.dirty = true; render(); }
  function redo() { if (!redoStack.length) { return; } var s = redoStack.pop(); undoStack.push(s); restore(s); st.dirty = true; render(); }

  /* ---------- controls ---------- */
  document.querySelectorAll('[data-le-mode]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (readonly) { return; }
      var m = b.getAttribute('data-le-mode'); if (m === st.mode) { return; }
      st.mode = m; st.sel = []; if (m === 'custom' && !st.zones.length) { newZone(10, 10, 80, 80); }
      st.focusZone = null; st.focusMode = 'none'; commit(); render();
    });
  });
  $('le-size').addEventListener('change', function () {
    var k = $('le-size').value, p = cfg.screenPresets.filter(function (x) { return x.key === k; })[0];
    st.preset = k; if (p) { st.W = p.w; st.H = p.h; } commit(); render();
  });
  ['le-w', 'le-h'].forEach(function (id) { $(id).addEventListener('change', function () { st.preset = 'custom'; setSize($('le-w').value, $('le-h').value); commit(); render(); }); });
  $('le-grid').addEventListener('change', layoutCanvas);
  $('le-add').addEventListener('click', function () { addBox(); });
  $('le-del').addEventListener('click', del); $('le-dup').addEventListener('click', duplicate);
  $('le-front').addEventListener('click', function () { reorderZ(1); }); $('le-back').addEventListener('click', function () { reorderZ(-1); });
  document.querySelectorAll('[data-le-align]').forEach(function (b) { b.addEventListener('click', function () { doAlign(b.getAttribute('data-le-align')); }); });
  document.querySelectorAll('[data-le-unit]').forEach(function (b) { b.addEventListener('click', function () { st.unit = b.getAttribute('data-le-unit'); syncControls(); }); });
  $('le-name').addEventListener('change', function () { var z = selZones()[0]; if (z && st.mode === 'custom') { z.name = $('le-name').value.trim().slice(0, 40) || z.name; commit(); render(); } });
  $('le-fit').addEventListener('change', function () { var z = selZones()[0]; if (z && st.mode === 'custom') { z.fit = $('le-fit').value; commit(); } });
  [['le-x', 'x'], ['le-y', 'y'], ['le-bw', 'w'], ['le-bh', 'h']].forEach(function (p) {
    $(p[0]).addEventListener('change', function () {
      var z = selZones()[0]; if (!z || st.mode !== 'custom') { return; }
      var v = parseFloat($(p[0]).value); if (isNaN(v)) { render(); return; }
      if (st.unit === 'px') { v = v / ((p[1] === 'x' || p[1] === 'w') ? st.W : st.H) * 100; }
      var b = { x: z.x, y: z.y, w: z.w, h: z.h }; b[p[1]] = v; setBox(z, M.fit(b)); commit(); render();
    });
  });
  $('le-focus').addEventListener('change', function () {
    var z = selZones()[0]; if (!z) { return; }
    if ($('le-focus').checked) { st.focusZone = z.id; if (st.focusMode === 'none') { st.focusMode = 'fit'; } }
    else if (st.focusZone === z.id) { st.focusZone = null; st.focusMode = 'none'; }
    commit(); render();
  });
  $('le-focus-mode').addEventListener('change', function () {
    st.focusMode = $('le-focus-mode').value;
    if (st.focusMode !== 'none' && st.focusZone === null) { var z = selZones()[0] || viewZones()[0]; if (z) { st.focusZone = z.id; } }
    if (st.focusMode === 'none') { st.focusZone = null; }
    commit(); render();
  });
  $('le-add-pl-btn').addEventListener('click', function () {
    var z = selZones()[0], id = parseInt($('le-add-pl').value, 10); if (z && id) { addContent(z, id); $('le-add-pl').value = ''; }
  });
  $('le-undo').addEventListener('click', undo); $('le-redo').addEventListener('click', redo);

  /* ---------- save ---------- */
  var saveBtn = $('le-save');
  if (saveBtn) {
    saveBtn.addEventListener('click', function () {
      var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
      var body = { layout_mode: st.mode, screen_preset: st.preset, screen_width: st.W, screen_height: st.H, focus_mode: st.focusMode, focus_zone: st.focusMode === 'none' ? null : st.focusZone };
      if (st.mode === 'custom') {
        body.zones = st.zones.map(function (z) { return { id: z.id, name: z.name, x: z.x, y: z.y, w: z.w, h: z.h, z: z.z || 0, fit: z.fit || 'contain', loopback: z.loopback, advertising: z.advertising }; });
      }
      saveBtn.disabled = true; say('Saving...');
      fetch(cfg.saveUrl, { method: 'PUT', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, credentials: 'same-origin', body: JSON.stringify(body) })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }, function () { return { ok: r.ok, body: {} }; }); })
        .then(function (res) {
          saveBtn.disabled = false;
          if (res.ok) { st.dirty = false; say('Layout saved.'); } else { say((res.body && res.body.message) || 'The layout could not be saved.', true); }
        })
        .catch(function () { saveBtn.disabled = false; say('The layout could not be saved. Check the connection.', true); });
    });
  }
  window.addEventListener('beforeunload', function (e) { if (st.dirty) { e.preventDefault(); e.returnValue = ''; } });
  document.querySelectorAll('form').forEach(function (f) { f.addEventListener('submit', function () { st.dirty = false; }); });

  /* ---------- preview ---------- */
  var pvSizes = { '480x800': [480, 800], '800x1280': [800, 1280], '1280x800': [1280, 800], '1280x720': [1280, 720], '1920x1080': [1920, 1080] };
  function pvSize() {
    var v = $('pv-size').value;
    if (pvSizes[v]) { $('pv-w').value = pvSizes[v][0]; $('pv-h').value = pvSizes[v][1]; }
    return [Math.max(160, Math.min(7680, parseInt($('pv-w').value, 10) || 480)), Math.max(160, Math.min(7680, parseInt($('pv-h').value, 10) || 800))];
  }
  function paint(host, Dw, Dh, t, maxW, maxH) {
    var k = Math.min(maxW / Dw, maxH / Dh), all = viewZones();
    host.textContent = ''; host.style.width = Math.round(Dw * k) + 'px'; host.style.height = Math.round(Dh * k) + 'px';
    all.forEach(function (z, i) {
      var p = M.placeZone(z, st.W, st.H, t), d = document.createElement('div');
      d.className = 'le-pz' + (st.focusZone === z.id && st.focusMode !== 'none' ? ' focus' : '');
      d.style.left = p.x * k + 'px'; d.style.top = p.y * k + 'px'; d.style.width = p.w * k + 'px'; d.style.height = p.h * k + 'px';
      d.style.background = COLORS[i % COLORS.length]; d.style.zIndex = String(1 + (z.z || 0)); d.textContent = z.name;
      host.appendChild(d);
    });
  }
  function drawPreview() {
    var pv = $('pv-display'); if (!pv) { return; }
    var s = pvSize(), zone = byId(st.focusZone);
    var mode = zone ? st.focusMode : 'none';
    paint($('pv-design'), st.W, st.H, M.focusTransform(st.W, st.H, null, st.W, st.H, 'none'), 300, 300);
    paint(pv, s[0], s[1], M.focusTransform(st.W, st.H, zone, s[0], s[1], mode), 300, 300);
    $('pv-caption').textContent = 'Display ' + s[0] + ' x ' + s[1] + ', ' + (mode === 'none' ? 'whole screen' : mode === 'fit' ? 'focus box fitted' : 'centred on the focus box');
  }
  ['pv-size', 'pv-w', 'pv-h'].forEach(function (id) { $(id).addEventListener('change', function () { if (id !== 'pv-size') { $('pv-size').value = 'custom'; } drawPreview(); }); });

  /* ---------- start ---------- */
  buildChips();
  undoStack.push(snapshot());
  window.addEventListener('resize', render);
  render();
  window.signageLayoutEditor = { state: st, render: render };
})();
