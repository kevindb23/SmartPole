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
    preset: cfg.preset, W: cfg.width, H: cfg.height, orient: cfg.orientation === 'portrait' ? 'portrait' : 'landscape', presetRot: JSON.parse(JSON.stringify(cfg.presetRotations || {})),
    focusMode: cfg.focusMode || 'none', focusZone: cfg.focusZone,
    zones: JSON.parse(JSON.stringify(cfg.customZones)),
    sel: [], unit: 'pct', dirty: false, guides: [], cw: 0, ch: 0,
    refW: cfg.refW || 1920, refH: cfg.refH || 1080
  };
  function ensureAlign(z) {
    var a = z.align || {};
    z.align = { enabled: !!a.enabled, zoom: a.zoom === undefined ? 1 : +a.zoom, cx: a.cx === undefined ? 50 : +a.cx, cy: a.cy === undefined ? 50 : +a.cy };
    return z.align;
  }
  // Sizes are kept in the chosen orientation: landscape is wide, portrait is tall.
  function fitOrient(w, h, o) { var lo = Math.min(w, h), hi = Math.max(w, h); return o === 'portrait' ? [lo, hi] : [hi, lo]; }
  function presetKeyFor(w, h) { var k = w + 'x' + h; return cfg.screenPresets.some(function (x) { return x.key === k; }) ? k : 'custom'; }
  st.zones.forEach(ensureAlign);
  var plById = {};
  cfg.playlists.forEach(function (p) { plById[p.id] = p; });
  var undoStack = [], redoStack = [];

  /* ---------- helpers ---------- */
  function snapshot() { return JSON.stringify({ zones: st.zones, fm: st.focusMode, fz: st.focusZone, pr: st.preset, W: st.W, H: st.H, or: st.orient, pq: st.presetRot, mode: st.mode, rw: st.refW, rh: st.refH }); }
  function restore(s) {
    var o = JSON.parse(s);
    st.zones = o.zones; st.focusMode = o.fm; st.focusZone = o.fz; st.preset = o.pr; st.W = o.W; st.H = o.H; st.orient = o.or || st.orient; st.presetRot = o.pq || {}; st.mode = o.mode; st.refW = o.rw || st.refW; st.refH = o.rh || st.refH;
    st.sel = st.sel.filter(function (id) { return viewZones().some(function (z) { return z.id === id; }); });
  }
  function commit() {
    var s = snapshot();
    if (undoStack.length && undoStack[undoStack.length - 1] === s) { return; }
    undoStack.push(s); if (undoStack.length > 100) { undoStack.shift(); }
    redoStack = []; st.dirty = true; updateButtons();
    if (!$('le-msg').classList.contains('bad')) { say('Unsaved changes.'); }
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
    return cfg.presetZones.map(function (z) { return Object.assign({}, z, presetContent(z.id), { rotate: st.presetRot[z.id] || 0 }); });
  }
  /** Degrees a box's content is turned: 0, 90, 180 or 270. Custom boxes keep it on the box; preset boxes in st.presetRot. */
  function rotOf(z) { return st.mode === 'custom' ? (z.rotate || 0) : (st.presetRot[z.id] || 0); }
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
      var azOn = st.mode === 'custom' && z.align && z.align.enabled;
      if (azOn) { b.classList.add('aligned'); appendCrop(b, z); }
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
    renderTable(); renderAlign(); paintPreviews();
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
    syncAlignControls();
    document.querySelectorAll('[data-le-mode]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-le-mode') === st.mode ? 'true' : 'false'); });
    var ps = document.getElementById('zones-form'); if (ps) { ps.closest('section').hidden = custom; }
    var lf = document.getElementById('layout-form'); if (lf) { lf.closest('section').hidden = custom; }
    document.querySelectorAll('[data-le-orient]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-le-orient') === st.orient ? 'true' : 'false'); b.disabled = readonly; });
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
      document.querySelectorAll('[data-le-rot]').forEach(function (b) { b.setAttribute('aria-pressed', String(+b.getAttribute('data-le-rot') === rotOf(z))); b.disabled = readonly; });
      $('le-focus').checked = st.focusZone === z.id && st.focusMode !== 'none';
      $('le-focus').disabled = readonly;
      document.querySelectorAll('[data-le-unit]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-le-unit') === st.unit ? 'true' : 'false'); });
    }
    updateButtons();
  }

  function updateButtons() {
    $('le-undo').disabled = undoStack.length <= 1; $('le-redo').disabled = redoStack.length === 0;
    var custom = st.mode === 'custom' && !readonly;
    $('le-add').disabled = !custom || st.zones.length >= cfg.maxZones;
    ['le-front', 'le-back', 'le-del'].forEach(function (i) { $(i).disabled = !custom; });
    document.querySelectorAll('[data-le-align]').forEach(function (b) { b.disabled = !custom; });
    $('le-dup').disabled = !custom || st.zones.length >= cfg.maxZones;

    // Say why the box tools are off: preset boxes are fixed, so they cannot be moved, aligned, reordered, duplicated or deleted.
    var why = readonly ? 'You can view this layout but not change it.' : (st.mode !== 'custom' ? 'Preset boxes are fixed. Switch to Custom layout to move, align or reorder boxes.' : '');
    var note = $('le-fixed-note');
    if (note) { note.textContent = why; note.hidden = why === ''; }
    ['le-front', 'le-back', 'le-del', 'le-dup'].forEach(function (i) { var b = $(i); if (b.disabled && why) { b.title = why; } else if (b.disabled && i === 'le-dup') { b.title = 'The maximum number of boxes is reached.'; } else { b.removeAttribute('title'); } });
    document.querySelectorAll('[data-le-align]').forEach(function (b) { if (b.disabled && why) { b.title = why; } else { b.removeAttribute('title'); } });
  }

  /* ---------- boxes and playlists table (the real assignment) ---------- */
  function setAssigned(z, kind, list) { z[kind] = list; commit(); render(); }
  function playlistSelect(z) {
    var sel = document.createElement('select'); sel.setAttribute('aria-label', 'Add a playlist to ' + z.name);
    var o0 = document.createElement('option'); o0.value = ''; o0.textContent = 'Add a playlist...'; sel.appendChild(o0);
    [['loopback', 'Loopback playlists'], ['advertising', 'Advertising playlists']].forEach(function (g) {
      var og = document.createElement('optgroup'); og.label = g[1];
      cfg.playlists.filter(function (p) { return p.kind === g[0]; }).forEach(function (p) {
        var o = document.createElement('option'); o.value = p.id; o.textContent = p.name;
        if ((z.loopback || []).indexOf(p.id) !== -1 || (z.advertising || []).indexOf(p.id) !== -1) { o.disabled = true; }
        og.appendChild(o);
      });
      if (og.children.length) { sel.appendChild(og); }
    });
    sel.disabled = readonly;
    return sel;
  }
  function renderTable() {
    var wrap = $('le-table-wrap'), body = $('le-rows');
    wrap.hidden = st.mode !== 'custom';
    body.textContent = '';
    if (st.mode !== 'custom') { return; }
    st.zones.forEach(function (z) {
      var tr = document.createElement('tr'); tr.setAttribute('data-id', z.id);
      if (st.sel.indexOf(z.id) !== -1) { tr.className = 'sel'; }
      tr.addEventListener('click', function (e) { if (e.target.closest('input,select,button')) { return; } st.sel = [z.id]; render(); });
      var c = document.createElement('td'), name = document.createElement('input');
      name.type = 'text'; name.maxLength = 40; name.value = z.name; name.disabled = readonly; name.setAttribute('aria-label', 'Box name');
      name.addEventListener('change', function () { z.name = name.value.trim().slice(0, 40) || z.name; commit(); render(); });
      c.appendChild(name); tr.appendChild(c);
      c = document.createElement('td'); c.className = 'le-t-size nowrap'; c.textContent = sizeText(z); tr.appendChild(c);
      c = document.createElement('td'); c.className = 'le-t-pos nowrap'; c.textContent = posText(z); tr.appendChild(c);
      c = document.createElement('td');
      var ul = document.createElement('ul'); ul.className = 'picked';
      ['loopback', 'advertising'].forEach(function (kind) {
        (z[kind] || []).forEach(function (id) {
          var li = document.createElement('li'), sp = document.createElement('span');
          sp.textContent = (plById[id] ? plById[id].name : 'Playlist ' + id) + (kind === 'advertising' ? ' (advertising)' : '');
          li.appendChild(sp);
          if (!readonly) {
            var rm = document.createElement('button'); rm.type = 'button'; rm.className = 'btn danger small';
            rm.innerHTML = '<svg class="btn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3" fill="none" stroke="currentColor" stroke-width="2"/></svg>';
            rm.appendChild(document.createTextNode('Remove'));
            rm.addEventListener('click', function () { setAssigned(z, kind, z[kind].filter(function (x) { return x !== id; })); });
            li.appendChild(rm);
          }
          ul.appendChild(li);
        });
      });
      if (!ul.children.length) { var none = document.createElement('li'); none.className = 'none'; none.textContent = 'No playlists'; ul.appendChild(none); }
      c.appendChild(ul);
      if (!readonly) {
        var pa = document.createElement('div'); pa.className = 'pick-add';
        var sel = playlistSelect(z);
        sel.addEventListener('change', function () {     // choosing a playlist assigns it right away
          var id = parseInt(sel.value, 10), p = plById[id]; if (!p) { return; }
          setAssigned(z, p.kind, (z[p.kind] || []).concat([id]));
        });
        pa.appendChild(sel); c.appendChild(pa);
      }
      tr.appendChild(c);
      c = document.createElement('td'); var ca = document.createElement('input');
      ca.type = 'checkbox'; ca.checked = !!(z.align && z.align.enabled); ca.disabled = readonly; ca.setAttribute('aria-label', 'Manual alignment for ' + z.name);
      ca.addEventListener('change', function () { setAlignEnabled(z, ca.checked); });
      c.appendChild(ca); tr.appendChild(c);
      c = document.createElement('td'); var r = document.createElement('input');
      r.type = 'radio'; r.name = 'le-focus-box'; r.checked = st.focusZone === z.id && st.focusMode !== 'none'; r.disabled = readonly;
      r.setAttribute('aria-label', 'Focus ' + z.name);
      r.addEventListener('change', function () { st.focusZone = z.id; if (st.focusMode === 'none') { st.focusMode = 'fit'; } commit(); render(); });
      c.appendChild(r); tr.appendChild(c);
      c = document.createElement('td'); c.className = 'actions-col';
      if (!readonly) {
        var del2 = document.createElement('button'); del2.type = 'button'; del2.className = 'btn danger small';
        del2.innerHTML = '<svg class="btn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3" fill="none" stroke="currentColor" stroke-width="2"/></svg>';
        del2.appendChild(document.createTextNode('Remove box'));
        del2.addEventListener('click', function () { st.sel = [z.id]; del(); });
        c.appendChild(del2);
      }
      tr.appendChild(c); body.appendChild(tr);
    });
  }
  function sizeText(z) { return px(z.w / 100 * st.W) + ' x ' + px(z.h / 100 * st.H) + ' px (' + M.round(z.w, 1) + ' x ' + M.round(z.h, 1) + '%)'; }
  function posText(z) { return px(z.x / 100 * st.W) + ', ' + px(z.y / 100 * st.H) + ' px (' + M.round(z.x, 1) + ', ' + M.round(z.y, 1) + '%)'; }

  /* ---------- editing operations (custom mode) ---------- */
  function newZone(x, y, w, h) {
    var id = nextId(); if (id === null || st.zones.length >= cfg.maxZones) { say('You can have at most ' + cfg.maxZones + ' boxes.', true); return null; }
    var b = M.fit({ x: x, y: y, w: w, h: h });
    var z = { id: id, name: 'Box ' + (st.zones.length + 1), x: b.x, y: b.y, w: b.w, h: b.h, z: st.zones.length, fit: 'contain', loopback: [], advertising: [], align: { enabled: false, zoom: 1, cx: 50, cy: 50 } };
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
      n.name = (z.name + ' copy').slice(0, 40); n.fit = z.fit; n.z = Math.min(99, (z.z || 0) + 1); n.loopback = z.loopback.slice(); n.advertising = z.advertising.slice(); n.align = Object.assign({}, z.align); out.push(n.id);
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
    selZones().forEach(function (z) {
      var tr = $('le-rows').querySelector('tr[data-id="' + z.id + '"]'); if (!tr) { return; }
      tr.querySelector('.le-t-size').textContent = sizeText(z); tr.querySelector('.le-t-pos').textContent = posText(z);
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
      var b = e.target.closest('.le-box'); if (!b) { say('Drop the playlist onto a box to preview it.', true); return; }
      var z = byId(parseInt(b.getAttribute('data-id'), 10)); if (z) { setPreview(z.id, data.id); say('Preview only. Choose the playlist in the table to play it.'); }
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
    st.preset = k; if (p) { var f = fitOrient(p.w, p.h, st.orient); st.W = f[0]; st.H = f[1]; } commit(); render();
  });
  document.querySelectorAll('[data-le-orient]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (readonly) { return; }
      var o = b.getAttribute('data-le-orient'); if (o === st.orient) { return; }
      st.orient = o; var f = fitOrient(st.W, st.H, o); st.W = f[0]; st.H = f[1];
      st.preset = presetKeyFor(st.W, st.H); commit(); render();
    });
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
  document.querySelectorAll('[data-le-rot]').forEach(function (b) {
    b.addEventListener('click', function () {
      var z = selZones()[0]; if (!z || readonly) { return; }
      var deg = +b.getAttribute('data-le-rot');
      if (st.mode === 'custom') { z.rotate = deg; } else if (deg) { st.presetRot[z.id] = deg; } else { delete st.presetRot[z.id]; }
      commit(); render();
    });
  });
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
  $('le-undo').addEventListener('click', undo); $('le-redo').addEventListener('click', redo);

  /* ---------- save ---------- */
  var saveBtn = $('le-save');
  if (saveBtn) {
    saveBtn.addEventListener('click', function () {
      var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
      var body = { preset_rotations: st.presetRot, reference_width: st.refW, reference_height: st.refH, layout_mode: st.mode, screen_preset: st.preset, screen_width: st.W, screen_height: st.H, orientation: st.orient, focus_mode: st.focusMode, focus_zone: st.focusMode === 'none' ? null : st.focusZone };
      if (st.mode === 'custom') {
        body.zones = st.zones.map(function (z) { return { id: z.id, name: z.name, x: z.x, y: z.y, w: z.w, h: z.h, z: z.z || 0, fit: z.fit || 'contain', loopback: z.loopback, advertising: z.advertising, align: z.align, rotate: z.rotate || 0 }; });
      }
      saveBtn.disabled = true; say('Saving...');
      fetch(cfg.saveUrl, { method: 'PUT', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, credentials: 'same-origin', body: JSON.stringify(body) })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }, function () { return { ok: r.ok, body: {} }; }); })
        .then(function (res) {
          saveBtn.disabled = false;
          if (res.ok) {
            st.dirty = false;
            var empty = st.mode === 'custom' ? st.zones.filter(function (z) { return !(z.loopback || []).length && !(z.advertising || []).length; }).map(function (z) { return z.name; }) : [];
            var al = st.mode === 'custom' ? st.zones.filter(function (z) { return z.align && z.align.enabled; }).map(function (z) { return z.name; }) : [];
            var msg = 'Layout saved.' + (al.length ? ' Alignment on: ' + al.join(', ') + '.' : '') + (empty.length ? ' No playlist in: ' + empty.join(', ') + '.' : '');
            say(msg, empty.length > 0);
          } else { say((res.body && res.body.message) || 'The layout could not be saved.', true); }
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

  /* ---------- manual alignment: the box is a window onto the content; drag the content to choose what shows ---------- */
  // mediaProbe keeps each size probe referenced until it answers, so the browser cannot drop it mid-load.
  var mediaSize = {}, mediaProbe = {}, azDrag = null;
  function azZone() {
    if (st.mode !== 'custom') { return null; }
    var z = selZones()[0];
    if (!z && st.zones.length === 1) { z = st.zones[0]; }
    return z || null;
  }
  function setAlignEnabled(z, on) {
    if (readonly || !z) { return; }
    ensureAlign(z).enabled = !!on;
    if (on) { st.sel = [z.id]; }
    commit(); render();
  }
  function firstItem(z) {
    var ids = (z.loopback || []).concat(z.advertising || []);
    for (var i = 0; i < ids.length; i++) {
      var pl = plById[ids[i]]; if (!pl || !pl.items) { continue; }
      for (var j = 0; j < pl.items.length; j++) { if (pl.items[j].src) { return pl.items[j]; } }
    }
    return null;
  }
  var srcKey = 'le-az-src:' + cfg.saveUrl, srcErr = {};
  function getChoice() { try { return sessionStorage.getItem(srcKey) || 'auto'; } catch (e) { return 'auto'; } }
  function setChoice(v) { try { sessionStorage.setItem(srcKey, v); } catch (e) { /* ignore */ } }
  function playlistItems(z) {
    var out = [], ids = (z.loopback || []).concat(z.advertising || []);
    ids.forEach(function (id) { var pl = plById[id]; if (pl && pl.items) { pl.items.forEach(function (it) { if (it.src) { out.push(it); } }); } });
    return out;
  }
  /** The item shown in the editor: the picker choice, else the first video or image of the box's playlist, else the first file of the account. */
  function chosenItem(z) {
    var c = getChoice();
    if (c === 'sample') { return null; }
    if (c.indexOf('src:') === 0) {
      var s = c.slice(4), found = null;
      playlistItems(z).concat(cfg.files || []).forEach(function (it) { if (!found && it.src === s) { found = it; } });
      if (found) { return found; }
    }
    return firstItem(z) || (cfg.files && cfg.files[0]) || null;
  }
  /** Native size of the shown source (from loadedmetadata / naturalWidth), else the reference size. */
  function contentInfo(z) {
    var it = chosenItem(z), reason = '';
    if (it && srcErr[it.src]) { reason = srcErr[it.src]; it = null; }
    if (it) {
      var m = mediaSize[it.src];
      if (m === undefined) {
        mediaSize[it.src] = null;
        if (it.kind === 'image') { var im = new Image(); im.onload = function () { mediaSize[it.src] = { w: im.naturalWidth, h: im.naturalHeight }; render(); }; im.onerror = function () { srcErr[it.src] = 'the image could not be loaded'; render(); }; im.src = it.src; }
        else { var v = document.createElement('video'); mediaProbe[it.src] = v; v.preload = 'metadata'; v.muted = true; v.onloadedmetadata = function () { delete mediaProbe[it.src]; if (!mediaSize[it.src]) { mediaSize[it.src] = { w: v.videoWidth, h: v.videoHeight }; render(); } }; v.onerror = function () { delete mediaProbe[it.src]; if (!mediaSize[it.src]) { srcErr[it.src] = 'this browser cannot decode the video (codec or format)'; render(); } }; v.src = it.src; }
      } else if (m && m.w > 0 && m.h > 0) { return { w: m.w, h: m.h, item: it }; }
      // A video whose size is not known yet: show it anyway, so the alignment panel's own video starts loading;
      // whichever video answers first gives the size. The panel never waits on the hidden size probe alone.
      if (it.kind === 'video' && mediaSize[it.src] === null) {
        if (azVideo && azVideo.getAttribute('data-src') === it.src && azVideo.videoWidth > 0) {
          mediaSize[it.src] = { w: azVideo.videoWidth, h: azVideo.videoHeight };
          return { w: azVideo.videoWidth, h: azVideo.videoHeight, item: it };
        }
        return { w: st.refW, h: st.refH, item: it, pending: true };
      }
    }
    return { w: st.refW, h: st.refH, item: null, placeholder: true, reason: reason };
  }
  /** Flat sample frame or the real item, filling a w x h element (the element has the content's aspect ratio). */
  function buildContent(info) {
    var el = document.createElement('div'); el.className = 'le-src';
    if (info.item && info.item.kind === 'image' && info.item.src) { var im = document.createElement('img'); im.src = info.item.src; im.alt = ''; im.draggable = false; el.appendChild(im); return el; }
    if (info.item && info.item.kind === 'video' && info.item.src) { var v = document.createElement('video'); v.src = info.item.src + '#t=0.1'; v.muted = true; v.preload = 'metadata'; v.setAttribute('playsinline', ''); el.appendChild(v); return el; }
    el.classList.add('sample');
    fillSample(el, info);
    return el;
  }
  function fillSample(el, info) {
    el.textContent = '';
    for (var i = 1; i < 10; i++) {
      var gv = document.createElement('i'); gv.className = 'v'; gv.style.left = i * 10 + '%'; el.appendChild(gv);
      var gh = document.createElement('i'); gh.className = 'h'; gh.style.top = i * 10 + '%'; el.appendChild(gh);
    }
    var lb = document.createElement('b'); lb.textContent = info.w + ' x ' + info.h + ' sample frame'; el.appendChild(lb);
  }
  function zonePx(z) { return { w: z.w / 100 * st.W, h: z.h / 100 * st.H }; }
  function rectsFor(z) { var info = contentInfo(z), zp = zonePx(z); return { info: info, zp: zp, r: M.alignRects(info.w, info.h, zp.w, zp.h, ensureAlign(z)) }; }
  /**
   * A turned video is shown on a canvas that the video's frames are drawn onto, so the browser turns an ordinary
   * canvas and never a video element (some browsers keep a video's own layer unturned or drop it when it is turned).
   * The video stays in place, invisible, so it keeps decoding.
   */
  function mirrorTurnedVideo(holder, info, deg, cw, ch) {
    if (!deg || !info.item || info.item.kind !== 'video') { return; }
    var v = holder.querySelector('video'); if (!v) { return; }
    var cv = document.createElement('canvas'), dpr = window.devicePixelRatio || 1;
    cv.style.cssText = 'position:absolute;left:0;top:0;width:' + cw + 'px;height:' + ch + 'px;';
    cv.width = Math.max(1, Math.round(cw * dpr)); cv.height = Math.max(1, Math.round(ch * dpr));
    v.style.cssText = 'position:absolute;left:0;top:0;width:' + cw + 'px;height:' + ch + 'px;opacity:0;pointer-events:none;';
    holder.appendChild(cv);
    var ctx = cv.getContext('2d');
    function paint() { if (v.videoWidth && v.readyState >= 2) { ctx.drawImage(v, 0, 0, cv.width, cv.height); } }
    ['loadeddata', 'seeked', 'timeupdate'].forEach(function (ev) { v.addEventListener(ev, paint); });
    function loop() { paint(); if (!v.paused && !v.ended && cv.isConnected) { requestAnimationFrame(loop); } }
    v.addEventListener('play', loop);
    paint();
  }
  /** The cropped content inside a canvas box. */
  function appendCrop(box, z) {
    var o = rectsFor(z), k = (z.w / 100 * st.cw) / o.zp.w, deg = rotOf(z);
    var wrap = document.createElement('div'); wrap.className = 'le-crop';
    var c = buildContent(o.info);
    if (deg === 90 || deg === 270) {
      // A quarter turn: lay the content out in a frame the zone's height x width, centred on the box, then turn the frame.
      var cwPx = z.w / 100 * st.cw, chPx = z.h / 100 * st.ch;
      var rs = M.alignRects(o.info.w, o.info.h, o.zp.h, o.zp.w, ensureAlign(z));
      var frame = document.createElement('div');
      frame.style.position = 'absolute'; frame.style.width = o.zp.h * k + 'px'; frame.style.height = o.zp.w * k + 'px';
      frame.style.left = (cwPx - o.zp.h * k) / 2 + 'px'; frame.style.top = (chPx - o.zp.w * k) / 2 + 'px';
      frame.style.transform = 'rotate(' + deg + 'deg)';
      c.style.left = rs.draw.x * k + 'px'; c.style.top = rs.draw.y * k + 'px'; c.style.width = rs.draw.w * k + 'px'; c.style.height = rs.draw.h * k + 'px';
      mirrorTurnedVideo(c, o.info, deg, rs.draw.w * k, rs.draw.h * k);
      frame.appendChild(c); wrap.appendChild(frame);
    } else {
      c.style.left = o.r.draw.x * k + 'px'; c.style.top = o.r.draw.y * k + 'px'; c.style.width = o.r.draw.w * k + 'px'; c.style.height = o.r.draw.h * k + 'px';
      mirrorTurnedVideo(c, o.info, deg, o.r.draw.w * k, o.r.draw.h * k);
      if (deg === 180) { c.style.transform = 'rotate(180deg)'; }
      wrap.appendChild(c);
    }
    box.appendChild(wrap);
  }
  function syncAlignControls() {
    var z = azZone(), custom = st.mode === 'custom', on = !!(z && ensureAlign(z).enabled);
    var tg = $('le-align-toggle'), n = st.zones.filter(function (q) { return ensureAlign(q).enabled; }).length;
    tg.checked = custom && st.zones.length > 0 && n === st.zones.length; tg.indeterminate = custom && n > 0 && n < st.zones.length;
    tg.disabled = readonly || !custom || !st.zones.length;
    tg.title = custom ? 'Switch alignment on or off for every box' : 'Manual alignment is available for custom layouts';
    var ins = $('le-az-on'); if (ins) { ins.checked = on; ins.disabled = readonly || !custom || !z; }
  }
  var azVideo = $('le-az-video'), azImg = $('le-az-img'), azSample = $('le-az-sample'), azContent = $('le-az-content'), azWin = $('le-az-win'), azGuides = $('le-az-guides'), azStage = $('le-az-stage');
  // The panel's video knows its size as soon as its metadata loads: use it if the size probe has not answered.
  azVideo.addEventListener('loadedmetadata', function () {
    var s = azVideo.getAttribute('data-src');
    if (s && !mediaSize[s] && azVideo.videoWidth > 0) { mediaSize[s] = { w: azVideo.videoWidth, h: azVideo.videoHeight }; render(); }
  });
  // A turned preview video is painted onto a canvas inside the turned stage (the video itself stays invisible).
  var azCv = null;
  function azPaintNow() {
    if (!azCv || azCv.style.display === 'none') { return; }
    if (azVideo.videoWidth && azVideo.readyState >= 2) { azCv.getContext('2d').drawImage(azVideo, 0, 0, azCv.width, azCv.height); }
  }
  function azLoop() { azPaintNow(); if (!azVideo.paused && !azVideo.ended && azCv && azCv.style.display !== 'none') { requestAnimationFrame(azLoop); } }
  function azMirror(on, cw, ch) {
    if (on && !azCv) {
      azCv = document.createElement('canvas'); azCv.style.position = 'absolute'; azCv.style.left = '0'; azCv.style.top = '0';
      azContent.appendChild(azCv);
      ['loadeddata', 'seeked', 'timeupdate'].forEach(function (ev) { azVideo.addEventListener(ev, azPaintNow); });
      azVideo.addEventListener('play', azLoop);
    }
    if (!azCv) { return; }
    azCv.style.display = on ? '' : 'none';
    azVideo.style.opacity = on ? '0' : '';
    if (on) {
      var dpr = window.devicePixelRatio || 1;
      azCv.style.width = cw + 'px'; azCv.style.height = ch + 'px';
      azCv.width = Math.max(1, Math.round(cw * dpr)); azCv.height = Math.max(1, Math.round(ch * dpr));
      azPaintNow();
    }
  }
  function mmss(s) { s = Math.max(0, Math.floor(s || 0)); return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }
  function updateTime() {
    var d = azVideo.duration; if (!isFinite(d)) { d = 0; }
    $('le-az-time').textContent = mmss(azVideo.currentTime) + ' / ' + mmss(d);
    var sc = $('le-az-scrub'); sc.max = d || 1; if (!azScrubbing) { sc.value = azVideo.currentTime || 0; }
  }
  var azScrubbing = false;
  /** One persistent video element (never decoded twice): the dimmed outside and the bright window are the same pixels. */
  function showMedia(info) {
    var isV = !!(info.item && info.item.kind === 'video'), isI = !!(info.item && info.item.kind === 'image');
    azVideo.hidden = !isV; azImg.hidden = !isI; azSample.hidden = isV || isI;
    if (isV && azVideo.getAttribute('data-src') !== info.item.src) {
      azVideo.setAttribute('data-src', info.item.src); azVideo.src = info.item.src; azVideo.load();
      azVideo.addEventListener('loadedmetadata', function onMeta() { azVideo.removeEventListener('loadedmetadata', onMeta); try { azVideo.currentTime = 0.1; } catch (e) { /* ignore */ } }, false);
    }
    if (!isV && azVideo.getAttribute('data-src')) { azVideo.pause(); azVideo.removeAttribute('src'); azVideo.removeAttribute('data-src'); azVideo.load(); }
    if (isI && azImg.getAttribute('src') !== info.item.src) { azImg.src = info.item.src; }
    if (!isV && !isI) { fillSample(azSample, info); }
    $('le-az-player').hidden = !isV;
    var err = $('le-az-err');
    if (info.reason) { err.textContent = 'Cannot show this file: ' + info.reason + '. Showing the sample frame instead.'; err.hidden = false; } else { err.hidden = true; }
  }
  function fillSourcePicker(z) {
    var sel = $('le-az-source'), cur = getChoice(), q = ($('le-az-filter').value || '').toLowerCase();
    var sig = z.id + '|' + q + '|' + cur + '|' + playlistItems(z).length;
    if (sel._sig === sig) { return; } sel._sig = sig;
    sel.textContent = '';
    function opt(parent, val, label) { var o = document.createElement('option'); o.value = val; o.textContent = label; parent.appendChild(o); return o; }
    function size(n) { return n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; }
    opt(sel, 'auto', 'Automatic: first video or image of the box playlist');
    var pi = playlistItems(z);
    if (pi.length) { var g = document.createElement('optgroup'); g.label = 'Items of the box playlists'; pi.forEach(function (it) { opt(g, 'src:' + it.src, it.name + ' (' + it.kind + ')'); }); sel.appendChild(g); }
    var fl = (cfg.files || []).filter(function (f) { return !q || f.name.toLowerCase().indexOf(q) !== -1; });
    if (fl.length) { var g2 = document.createElement('optgroup'); g2.label = 'Files of this account'; fl.forEach(function (f) { opt(g2, 'src:' + f.src, f.name + ' (' + f.kind + ', ' + size(f.size) + ')'); }); sel.appendChild(g2); }
    opt(sel, 'sample', 'Sample frame (no file)');
    sel.value = cur; if (sel.value !== cur) { sel.value = 'auto'; }
  }
  function renderAlign() {
    var panel = $('le-align-panel'), z = azZone();
    if (!z || !ensureAlign(z).enabled) { panel.hidden = true; if (!azVideo.paused) { azVideo.pause(); } return; }
    panel.hidden = false;
    fillSourcePicker(z);
    // A turned box: lay the picture out in the box's swapped frame (height x width), then turn the stage like the box.
    var deg = rotOf(z), sw = deg === 90 || deg === 270;
    var o0 = rectsFor(z), o = o0;
    if (sw) { o = { info: o0.info, zp: { w: o0.zp.h, h: o0.zp.w }, r: M.alignRects(o0.info.w, o0.info.h, o0.zp.h, o0.zp.w, ensureAlign(z)) }; }
    var a = o.r, zw = o.zp.w, zh = o.zp.h, stage = azStage;
    showMedia(o.info);
    var th = $('le-az-thumb'); th.hidden = !o.info.item; if (o.info.item) { th.src = o.info.item.kind === 'image' ? o.info.item.src : ''; th.hidden = o.info.item.kind !== 'image'; }
    var wrapW = $('le-az-stagewrap').clientWidth || panel.clientWidth || 760;
    var maxW = Math.max(260, wrapW - 24), maxH = 480;
    // The stage is the window itself: only the selected part of the picture shows, the rest is clipped.
    var k = Math.min(maxW / zw, maxH / zh);
    var cwid = Math.round(zw * k), chei = Math.round(zh * k);
    stage.style.width = cwid + 'px'; stage.style.height = chei + 'px'; stage._k = k;
    // A turned box: the stage is laid out in the swapped frame and turned about its centre inside a box of the
    // turned footprint, so the preview takes the same room as the box and the crop window matches the player.
    var turn = $('le-az-turn');
    stage._deg = deg;
    if (sw) {
      turn.style.width = chei + 'px'; turn.style.height = cwid + 'px';
      stage.style.position = 'absolute'; stage.style.left = ((chei - cwid) / 2) + 'px'; stage.style.top = ((cwid - chei) / 2) + 'px';
      stage.style.maxWidth = 'none'; stage.style.transform = 'rotate(' + deg + 'deg)';
    } else {
      turn.style.width = ''; turn.style.height = '';
      stage.style.position = ''; stage.style.left = ''; stage.style.top = ''; stage.style.maxWidth = ''; stage.style.transform = deg === 180 ? 'rotate(180deg)' : '';
    }
    azMirror(!!deg && !!o.info.item && o.info.item.kind === 'video', a.draw.w * k, a.draw.h * k);
    // The picture sits at its offset inside the window; the stage clips whatever lies outside it.
    azContent.style.left = a.draw.x * k + 'px'; azContent.style.top = a.draw.y * k + 'px'; azContent.style.width = a.draw.w * k + 'px'; azContent.style.height = a.draw.h * k + 'px';
    azWin.style.left = '0px'; azWin.style.top = '0px'; azWin.style.width = cwid + 'px'; azWin.style.height = chei + 'px';
    stage.querySelectorAll('.le-shade').forEach(function (d) { d.style.display = 'none'; });
    azGuides.textContent = '';
    (st.azGuides || []).forEach(function (g) {
      var l = document.createElement('div'); l.className = 'le-guide ' + g;
      if (g === 'x') { l.style.left = (cwid / 2) + 'px'; } else { l.style.top = (chei / 2) + 'px'; }
      azGuides.appendChild(l);
    });
    $('le-az-zoom').value = a.zoom; $('le-az-zoomn').value = M.round(a.zoom, 2);
    $('le-az-cx').value = M.round(a.cx, 1); $('le-az-cy').value = M.round(a.cy, 1);
    var what = o.info.placeholder ? 'sample frame' : o.info.item.kind;
    $('le-az-info').textContent = 'Window ' + px(zw) + ' x ' + px(zh) + ' px, content ' + o.info.w + ' x ' + o.info.h + ' px (' + what + '), scale ' + M.round(a.scale, 3) + ', showing ' + px(a.source.w) + ' x ' + px(a.source.h) + ' px from ' + px(a.source.x) + ', ' + px(a.source.y);
    var rw = $('le-ref-wrap'); rw.hidden = !o.info.placeholder;
    var sel = $('le-ref-size'), key = st.refW + 'x' + st.refH; sel.value = ['1920x1080', '1280x720', '3840x2160'].indexOf(key) !== -1 ? key : 'custom';
    $('le-ref-w').value = st.refW; $('le-ref-h').value = st.refH;
    $('le-ref-w').disabled = $('le-ref-h').disabled = sel.value !== 'custom' || readonly;
    sel.disabled = readonly;
    updateTime();
  }
  function setAlign(z, patch, final) {
    var cur = ensureAlign(z), f = alignFrame(z);
    var next = Object.assign({}, cur, patch);
    var r = M.alignRects(f.info.w, f.info.h, f.zp.w, f.zp.h, next);
    z.align = { enabled: true, zoom: M.round(r.zoom, 3), cx: M.round(r.cx, 3), cy: M.round(r.cy, 3) };
    if (final) { commit(); render(); } else { renderAlign(); updateCrops(); }
  }
  function updateCrops() { st.zones.forEach(function (z) { var b = canvas.querySelector('.le-box[data-id="' + z.id + '"]'); if (!b || !z.align.enabled) { return; } var old = b.querySelector('.le-crop'); if (old) { old.remove(); } appendCrop(b, z); }); }
  /** The window the manual alignment works in: the box's frame, swapped for a quarter turn (as the player lays it out). */
  function alignFrame(z) {
    var deg = rotOf(z), o0 = rectsFor(z);
    if (deg !== 90 && deg !== 270) { return o0; }
    return { info: o0.info, zp: { w: o0.zp.h, h: o0.zp.w }, r: M.alignRects(o0.info.w, o0.info.h, o0.zp.h, o0.zp.w, ensureAlign(z)) };
  }
  /** Maps a screen vector onto the alignment stage's own axes (undoes the stage's turn). */
  function toStage(x, y) {
    var t = ((azStage._deg || 0) * Math.PI) / 180, c = Math.round(Math.cos(t) * 1e9) / 1e9, s = Math.round(Math.sin(t) * 1e9) / 1e9;
    return [x * c + y * s, -x * s + y * c];
  }
  (function bindAlign() {
    var stage = $('le-az-stage');
    stage.addEventListener('pointerdown', function (e) {
      var z = azZone(); if (!z || readonly) { return; }
      var o = alignFrame(z);
      azDrag = { x: e.clientX, y: e.clientY, draw: { x: o.r.draw.x, y: o.r.draw.y }, o: o, z: z, moved: false };
      try { stage.setPointerCapture(e.pointerId); } catch (err) { /* ignore */ }
      stage.classList.add('grabbing'); e.preventDefault(); stage.focus();
    });
    stage.addEventListener('pointermove', function (e) {
      if (!azDrag) { return; }
      var o = azDrag.o, k = stage._k, v = toStage(e.clientX - azDrag.x, e.clientY - azDrag.y);
      var dx = azDrag.draw.x + v[0] / k, dy = azDrag.draw.y + v[1] / k;
      var zw = o.zp.w, zh = o.zp.h, dw = o.r.draw.w, dh = o.r.draw.h;
      var cx = (zw / 2 - dx) / dw * 100, cy = (zh / 2 - dy) / dh * 100;
      st.azGuides = [];
      if ($('le-snap').checked && !e.altKey) {
        if (Math.abs(cx - 50) / 100 * dw * k < 6) { cx = 50; st.azGuides.push('x'); }
        if (Math.abs(cy - 50) / 100 * dh * k < 6) { cy = 50; st.azGuides.push('y'); }
      }
      azDrag.moved = true; setAlign(azDrag.z, { cx: cx, cy: cy }, false);
    });
    function end() { if (!azDrag) { return; } var m = azDrag.moved, z = azDrag.z; azDrag = null; st.azGuides = []; stage.classList.remove('grabbing'); if (m) { commit(); } render(); }
    stage.addEventListener('pointerup', end); stage.addEventListener('pointercancel', end);
    stage.addEventListener('wheel', function (e) {
      var z = azZone(); if (!z || readonly) { return; }
      e.preventDefault(); setAlign(z, { zoom: ensureAlign(z).zoom * Math.exp(-e.deltaY * 0.0015) }, false);
      clearTimeout(stage._t); stage._t = setTimeout(function () { commit(); render(); }, 250);
    }, { passive: false });
    stage.addEventListener('keydown', function (e) {
      var z = azZone(); if (!z || readonly) { return; }
      var d = { ArrowLeft: [-0.5, 0], ArrowRight: [0.5, 0], ArrowUp: [0, -0.5], ArrowDown: [0, 0.5] }[e.key]; if (!d) { return; }
      d = toStage(d[0], d[1]);
      e.preventDefault(); var a = ensureAlign(z); setAlign(z, { cx: a.cx + d[0], cy: a.cy + d[1] }, true); $('le-az-stage').focus();
    });
    function cur() { return azZone(); }
    $('le-az-zoom').addEventListener('input', function () { var z = cur(); if (z) { setAlign(z, { zoom: parseFloat($('le-az-zoom').value) }, false); } });
    $('le-az-zoom').addEventListener('change', function () { var z = cur(); if (z) { commit(); render(); } });
    $('le-az-zoomn').addEventListener('change', function () { var z = cur(); if (z) { setAlign(z, { zoom: parseFloat($('le-az-zoomn').value) || 1 }, true); } });
    $('le-az-cx').addEventListener('change', function () { var z = cur(); if (z) { setAlign(z, { cx: parseFloat($('le-az-cx').value) }, true); } });
    $('le-az-cy').addEventListener('change', function () { var z = cur(); if (z) { setAlign(z, { cy: parseFloat($('le-az-cy').value) }, true); } });
    $('le-az-center').addEventListener('click', function () { var z = cur(); if (z) { setAlign(z, { cx: 50, cy: 50 }, true); } });
    $('le-az-reset').addEventListener('click', function () { var z = cur(); if (z) { setAlign(z, { zoom: 1, cx: 50, cy: 50 }, true); } });
    $('le-az-fitw').addEventListener('click', function () { var z = cur(); if (!z) { return; } var i = contentInfo(z), zp = zonePx(z); setAlign(z, { zoom: M.fitWidthZoom(i.w, i.h, zp.w, zp.h) }, true); });
    $('le-align-toggle').addEventListener('change', function () {
      if (readonly || st.mode !== 'custom') { return; }
      var on = $('le-align-toggle').checked;
      st.zones.forEach(function (q) { ensureAlign(q).enabled = on; });
      if (on && !selZones().length && st.zones.length) { st.sel = [st.zones[0].id]; }
      commit(); render();
    });
    $('le-az-on').addEventListener('change', function () { var z = azZone(); if (z) { setAlignEnabled(z, $('le-az-on').checked); } });
    $('le-az-source').addEventListener('change', function () { setChoice($('le-az-source').value); render(); });
    $('le-az-filter').addEventListener('input', function () { var z = azZone(); if (z) { $('le-az-source')._sig = ''; renderAlign(); } });
    azVideo.addEventListener('error', function () { var s = azVideo.getAttribute('data-src'); if (s) { srcErr[s] = 'this browser cannot decode the video (codec or format)'; render(); } });
    azVideo.addEventListener('loadedmetadata', function () { var s = azVideo.getAttribute('data-src'); if (s && azVideo.videoWidth > 0) { var old = mediaSize[s]; mediaSize[s] = { w: azVideo.videoWidth, h: azVideo.videoHeight }; if (!old || old.w !== azVideo.videoWidth || old.h !== azVideo.videoHeight) { render(); } } updateTime(); });
    ['timeupdate', 'seeked', 'play', 'pause', 'durationchange'].forEach(function (ev) { azVideo.addEventListener(ev, updateTime); });
    azImg.addEventListener('load', function () { var s = azImg.getAttribute('src'); if (s && azImg.naturalWidth > 0) { var old = mediaSize[s]; mediaSize[s] = { w: azImg.naturalWidth, h: azImg.naturalHeight }; if (!old || old.w !== azImg.naturalWidth) { render(); } } });
    azImg.addEventListener('error', function () { var s = azImg.getAttribute('src'); if (s) { srcErr[s] = 'the image could not be loaded'; render(); } });
    $('le-az-play').addEventListener('click', function () { var p = azVideo.play(); if (p && p.catch) { p.catch(function () { /* autoplay refused */ }); } });
    $('le-az-pause').addEventListener('click', function () { azVideo.pause(); });
    $('le-az-scrub').addEventListener('input', function () { azScrubbing = true; azVideo.currentTime = parseFloat($('le-az-scrub').value) || 0; $('le-az-time').textContent = mmss(azVideo.currentTime) + ' / ' + mmss(azVideo.duration); });
    $('le-az-scrub').addEventListener('change', function () { azScrubbing = false; });
    $('le-ref-size').addEventListener('change', function () {
      var v = $('le-ref-size').value; if (v !== 'custom') { var p = v.split('x'); st.refW = +p[0]; st.refH = +p[1]; }
      commit(); render();
    });
    ['le-ref-w', 'le-ref-h'].forEach(function (id) { $(id).addEventListener('change', function () { st.refW = Math.max(cfg.min, Math.min(cfg.max, parseInt($('le-ref-w').value, 10) || st.refW)); st.refH = Math.max(cfg.min, Math.min(cfg.max, parseInt($('le-ref-h').value, 10) || st.refH)); commit(); render(); }); });
  })();

  /* ---------- preview playlists (memory only: never saved, never changes the table) ---------- */
  var previews = {}, pvTick = 0, pvTimer = null;
  function setPreview(zoneId, plId) { previews[zoneId] = plId; pvTick = 0; paintPreviews(); startPvTimer(); }
  function clearPreviews() { previews = {}; paintPreviews(); }
  function startPvTimer() {
    if (pvTimer || !Object.keys(previews).length) { return; }
    pvTimer = setInterval(function () {
      if (!Object.keys(previews).length) { clearInterval(pvTimer); pvTimer = null; return; }
      pvTick++; paintPreviews();
    }, 2500);
  }
  function paintPreviews() {
    canvas.querySelectorAll('.le-pvi, .le-pvl').forEach(function (e) { e.remove(); });
    Object.keys(previews).forEach(function (zid) {
      var box = canvas.querySelector('.le-box[data-id="' + zid + '"]'), pl = plById[previews[zid]], z = byId(parseInt(zid, 10));
      if (!box || !pl || !z) { return; }
      var items = pl.items && pl.items.length ? pl.items : [{ name: pl.name, kind: 'other', src: null }];
      var it = items[pvTick % items.length], el = document.createElement('div'); el.className = 'le-pvi';
      if (it.kind === 'image' && it.src) { var im = document.createElement('img'); im.src = it.src; im.alt = ''; el.appendChild(im); }
      else if (it.kind === 'video' && it.src) { var v = document.createElement('video'); v.src = it.src; v.muted = true; v.loop = true; v.autoplay = true; v.playsInline = true; el.appendChild(v); }
      var cap = document.createElement('span'); cap.className = 'le-pvc'; cap.textContent = it.name; el.appendChild(cap);
      box.appendChild(el);
      var real = (z.loopback || []).concat(z.advertising || []);
      if (real.indexOf(pl.id) === -1) { var lb = document.createElement('span'); lb.className = 'le-pvl'; lb.textContent = 'Preview, not saved'; box.appendChild(lb); }
    });
  }
  $('le-clear-pv').addEventListener('click', clearPreviews);

  /* ---------- start ---------- */
  buildChips();
  undoStack.push(snapshot());
  window.addEventListener('resize', render);
  render();
  window.signageLayoutEditor = { state: st, render: render };
})();
