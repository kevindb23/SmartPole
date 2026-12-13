/* Video and audio editing per box on the broadcast Content tab. Non-destructive: the edit list is saved with the broadcast.
   Needs window.ClipMath (public/js/clip-math.js). Edit list shape: see app/Support/MediaEdits.php. */
(function () {
  'use strict';
  var root = document.getElementById('media-editor');
  var cfgEl = document.getElementById('me-config');
  if (!root || !cfgEl || !window.ClipMath) { return; }
  var M = window.ClipMath;
  var cfg = JSON.parse(cfgEl.textContent);
  var readonly = root.hasAttribute('data-readonly');
  var L = cfg.limits;
  var edits = {};
  Object.keys(cfg.edits || {}).forEach(function (k) { edits[k] = JSON.parse(JSON.stringify(cfg.edits[k])); });
  var dirty = false;

  var zonesEl = document.getElementById('me-zones');
  var msgEl = document.getElementById('me-msg');
  var saveBtn = document.getElementById('me-save');

  function el(tag, attrs, kids) {
    var e = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') { e.textContent = attrs[k]; } else if (k === 'class') { e.className = attrs[k]; } else if (attrs[k] === true) { e.setAttribute(k, ''); } else if (attrs[k] !== false && attrs[k] !== null && attrs[k] !== undefined) { e.setAttribute(k, attrs[k]); }
    });
    (kids || []).forEach(function (c) { if (c) { e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
    return e;
  }
  function icon(path) { var s = document.createElementNS('http://www.w3.org/2000/svg', 'svg'); s.setAttribute('class', 'btn-icon'); s.setAttribute('width', '16'); s.setAttribute('height', '16'); s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('fill', 'none'); s.setAttribute('stroke', 'currentColor'); s.setAttribute('stroke-width', '2'); s.setAttribute('aria-hidden', 'true'); s.innerHTML = path; return s; }
  var ICON = { trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>', refresh: '<path d="M20 11a8 8 0 0 0-14-4L4 9M4 4v5h5M4 13a8 8 0 0 0 14 4l2-2M20 20v-5h-5"/>', play: '<path d="M7 4l13 8-13 8z"/>', pause: '<path d="M7 4v16M17 4v16"/>', pencil: '<path d="M4 20h4L19 9l-4-4L4 16v4zM13.5 6.5l4 4"/>', up: '<path d="M12 19V5M6 11l6-6 6 6"/>', down: '<path d="M12 5v14M6 13l6 6 6-6"/>' };
  function byId(list, id) { for (var i = 0; i < list.length; i++) { if (list[i].id === id) { return list[i]; } } return null; }
  function fmt(s) { s = Math.max(0, s || 0); return s.toFixed(1); }
  function num(v, d) { var n = parseFloat(v); return isNaN(n) ? d : n; }

  function say(text, bad) { msgEl.textContent = text || ''; msgEl.className = 'le-msg' + (text ? (bad ? ' bad' : ' ok') : ''); }
  function markDirty() { dirty = true; say('Unsaved changes.'); }

  function zoneEdit(key, create) {
    if (!edits[key] && create) { edits[key] = { audio: null, items: {} }; }
    return edits[key];
  }
  function cleanup(key) {
    var z = edits[key];
    if (z && !z.audio && !Object.keys(z.items || {}).length) { delete edits[key]; }
  }
  function itemEdit(key, id) { var z = edits[key]; return z && z.items ? z.items[String(id)] : null; }
  function isDefault(e) { return !e.removed && !e.muted && e.volume === 100 && !e.fade_in && !e.fade_out && !(e.clips && e.clips.length); }

  function summary(e) {
    if (!e) { return 'No edits'; }
    var p = [];
    if (e.removed) { p.push('Not played in this box'); }
    if (e.muted) { p.push('Muted'); } else if (e.volume !== 100) { p.push('Volume ' + e.volume); }
    if (e.clips && e.clips.length) {
      var kept = M.kept(e.clips);
      p.push(kept.length + (kept.length === 1 ? ' clip' : ' clips') + ', ' + fmt(M.total(e.clips)) + ' s');
      if (kept.some(function (c) { return c.speed !== 1; })) { p.push('speed changed'); }
    }
    if (e.fade_in) { p.push('fade in ' + e.fade_in + ' s'); }
    if (e.fade_out) { p.push('fade out ' + e.fade_out + ' s'); }
    return p.length ? p.join(', ') : 'No edits';
  }

  /* Remove or restore one item in one box. Nothing else changes: the playlist, other boxes and its other edits stay. */
  function setRemoved(key, id, removed) {
    var z = zoneEdit(key, true);
    var e = z.items[String(id)] || { muted: false, volume: 100, fade_in: 0, fade_out: 0, clips: [] };
    e.removed = removed;
    if (isDefault(e)) { delete z.items[String(id)]; } else { z.items[String(id)] = e; }
    cleanup(key);
    render(); markDirty();
  }

  function emptyBoxes() {
    return cfg.zones.filter(function (z) {
      return z.items.length > 0 && !(z.others > 0) && z.items.every(function (it) { var x = itemEdit(String(z.key), it.id); return x && x.removed; });
    }).map(function (z) { return z.name; });
  }

  var KINDS = { video: 'Video', audio: 'Audio', picture: 'Picture', url: 'Web page', widget: 'Widget' };

  /* ---------- the boxes ---------- */
  function render() {
    zonesEl.textContent = '';
    cfg.zones.forEach(function (z) {
      var key = String(z.key);
      var box = el('div', { class: 'me-zone' });
      box.appendChild(el('h3', { text: z.name }));
      box.appendChild(audioRow(key));
      var gone = z.items.length > 0 && z.items.every(function (it) { var x = itemEdit(key, it.id); return x && x.removed; });
      var empty = gone && !(z.others > 0);
      if (!z.items.length) {
        box.appendChild(el('p', { class: 'muted', text: 'No videos or audio files in this box. Add playlists in the table above.' }));
      } else {
        var tb = el('tbody');
        z.items.forEach(function (it) {
          var e = itemEdit(key, it.id);
          var off = !!(e && e.removed);
          var acts = [];
          if (it.kind === 'video' || it.kind === 'audio') {
            var btn = el('button', { type: 'button', class: 'btn secondary small', 'data-edit': it.id }, [icon(ICON.pencil), readonly ? 'View' : 'Edit']);
            btn.addEventListener('click', function () { openDialog(key, it); });
            acts.push(btn);
          }
          if (!readonly) {
            var rm = el('button', { type: 'button', class: 'btn secondary small', 'data-remove': it.id }, [icon(off ? ICON.refresh : ICON.trash), off ? 'Restore' : 'Remove']);
            rm.addEventListener('click', function () { setRemoved(key, it.id, !off); });
            acts.push(rm);
          }
          var nameCell = el('td', {}, [it.name, off ? el('span', { class: 'badge neutral me-removed', text: 'Removed' }) : null]);
          tb.appendChild(el('tr', { class: off ? 'me-off' : '' }, [nameCell, el('td', { text: it.playlist }), el('td', { text: KINDS[it.kind] || it.kind }), el('td', { class: 'me-sum', text: summary(e) }), el('td', { class: 'actions-col' }, [el('div', { class: 'actions' }, acts)])]));
        });
        box.appendChild(el('div', { class: 'table-wrap' }, [el('table', {}, [el('thead', {}, [el('tr', {}, [el('th', { text: 'Item' }), el('th', { text: 'Playlist' }), el('th', { text: 'Type' }), el('th', { text: 'Edits' }), el('th', { class: 'actions-col' })])]), tb])]));
        if (empty) { box.appendChild(el('p', { class: 'me-warn', role: 'status', text: 'Warning: every item of this box is removed, so this box will play nothing.' })); }
      }
      zonesEl.appendChild(box);
    });
  }

  function audioRow(key) {
    var z = edits[key];
    var a = z && z.audio ? z.audio : null;
    var wrap = el('div', { class: 'me-audio' });
    var sel = el('select', { 'aria-label': 'Audio track', disabled: readonly }, [el('option', { value: '', text: 'No audio track' })]);
    cfg.audios.forEach(function (f) { sel.appendChild(el('option', { value: f.id, text: f.name })); });
    sel.value = a ? String(a.file_id) : '';
    if (a && sel.value !== String(a.file_id)) { sel.appendChild(el('option', { value: a.file_id, text: 'Missing file' })); sel.value = String(a.file_id); }
    var off = el('input', { type: 'number', min: 0, max: L.offsetMax, step: 0.5, value: a ? a.offset : 0, 'aria-label': 'Start offset in seconds', disabled: readonly || !a });
    var vol = el('input', { type: 'number', min: 0, max: 100, step: 1, value: a ? a.volume : 100, 'aria-label': 'Audio volume', disabled: readonly || !a });
    var loop = el('input', { type: 'checkbox', disabled: readonly || !a }); loop.checked = !!(a && a.loop);
    var mute = el('input', { type: 'checkbox', disabled: readonly || !a }); mute.checked = !!(a && a.mute_video);
    var prev = el('audio', { controls: true, preload: 'none', hidden: !a });
    if (a) { var f = byId(cfg.audios, a.file_id); if (f) { prev.src = f.src; } }

    function write() {
      if (!sel.value) {
        var ze = zoneEdit(key, false);
        if (ze) { ze.audio = null; cleanup(key); }
      } else {
        zoneEdit(key, true).audio = { file_id: parseInt(sel.value, 10), offset: M.round(M.clamp(num(off.value, 0), 0, L.offsetMax)), volume: Math.round(M.clamp(num(vol.value, 100), 0, 100)), loop: loop.checked, mute_video: mute.checked };
      }
      markDirty();
    }
    sel.addEventListener('change', function () { write(); render(); });
    [off, vol, loop, mute].forEach(function (i) { i.addEventListener('change', write); });
    wrap.appendChild(el('div', { class: 'me-audio-grid' }, [
      el('div', { class: 'field' }, [el('label', { text: 'Audio track for this box' }), sel]),
      el('div', { class: 'field le-num' }, [el('label', { text: 'Start offset (s)' }), off]),
      el('div', { class: 'field le-num' }, [el('label', { text: 'Volume (0 to 100)' }), vol]),
      el('label', { class: 'le-check' }, [loop, ' Loop']),
      el('label', { class: 'le-check' }, [mute, " Mute the videos' own sound"]),
    ]));
    wrap.appendChild(prev);
    return wrap;
  }

  /* ---------- the video dialog ---------- */
  var dlg = document.getElementById('me-dlg');
  var video = document.getElementById('me-video');
  var tl = document.getElementById('me-tl');
  var timeEl = document.getElementById('me-time');
  var playBtn = document.getElementById('me-play');
  var errEl = document.getElementById('me-err');
  var rowsEl = document.getElementById('me-clip-rows');
  var totalEl = document.getElementById('me-total');
  var f = { muted: document.getElementById('me-muted'), vol: document.getElementById('me-vol'), volN: document.getElementById('me-vol-n'), fin: document.getElementById('me-fin'), fout: document.getElementById('me-fout') };
  var cur = null; // {key, item, e, sel, pos, playing, loaded}
  var raf = 0;

  function sourceOf(c) {
    if (c.file_id) { var v = byId(cfg.videos, c.file_id); return v ? { name: v.name, src: v.src, duration: v.duration } : { name: 'Missing file', src: '', duration: null }; }
    return { name: cur.item.name, src: cur.item.src, duration: cur.item.duration };
  }

  function openDialog(key, item) {
    var e = itemEdit(key, item.id);
    e = e ? JSON.parse(JSON.stringify(e)) : { muted: false, volume: 100, fade_in: 0, fade_out: 0, clips: [] };
    cur = { key: key, item: item, e: e, sel: 0, pos: 0, playing: false, shown: null };
    var isVideo = item.kind === 'video';
    document.getElementById('me-dlg-title').textContent = (isVideo ? 'Edit video: ' : 'Edit audio: ') + item.name;
    document.getElementById('me-stage-wrap').hidden = false;
    video.hidden = !isVideo;
    document.getElementById('me-clips-wrap').hidden = !isVideo;
    var sp = document.getElementById('me-split'); if (sp) { sp.hidden = !isVideo; }
    tl.hidden = !isVideo;
    if (isVideo && !e.clips.length) { e.clips = [{ file_id: null, start: 0, end: item.duration || 0, speed: 1, keep: true }]; }
    f.muted.checked = !!e.muted; f.vol.value = f.volN.value = e.volume; f.fin.value = e.fade_in; f.fout.value = e.fade_out;
    [f.muted, f.vol, f.volN, f.fin, f.fout].forEach(function (i) { i.disabled = readonly; });
    var sel = document.getElementById('me-join-sel');
    if (sel) { sel.textContent = ''; sel.appendChild(el('option', { value: '', text: 'Join another video' })); cfg.videos.forEach(function (v) { sel.appendChild(el('option', { value: v.id, text: v.name })); }); }
    errEl.hidden = true;
    if (!isVideo) { video.removeAttribute('src'); } else { showClip(0, 0); }
    drawAll();
    if (!dlg.open) { dlg.showModal(); }
  }

  function closeDialog() { stop(); video.removeAttribute('src'); video.load(); cur = null; if (dlg.open) { dlg.close(); } }

  function kept() { return M.kept(cur.e.clips); }
  function totalLen() { return M.total(cur.e.clips); }

  /** Make the video element show clip i of the edit list, at source time t. */
  function showClip(i, t) {
    var c = cur.e.clips[i]; if (!c) { return; }
    var s = sourceOf(c);
    cur.sel = i;
    var apply = function () { try { video.currentTime = t === undefined ? c.start : t; } catch (x) { /* not seekable yet */ } };
    if (cur.shown !== s.src) {
      cur.shown = s.src;
      errEl.hidden = true;
      video.onloadedmetadata = function () {
        // a video without a known duration gets its real one now
        var d = video.duration;
        if (isFinite(d) && d > 0) {
          cur.e.clips.forEach(function (k) { if (!k.file_id && cur.item.kind === 'video' && !k.end) { k.end = M.round(d); } });
          if (c.file_id && !c.end) { c.end = M.round(d); }
          drawAll();
        }
        apply();
      };
      video.onerror = function () { errEl.textContent = 'This video cannot be played in the browser. You can still edit the times by hand.'; errEl.hidden = false; };
      video.src = s.src;
    } else { apply(); }
    video.playbackRate = c.speed;
    drawTimeline();
  }

  function stop() { cur && (cur.playing = false); cancelAnimationFrame(raf); if (video) { video.pause(); } playBtn.textContent = ''; playBtn.appendChild(icon(ICON.play)); playBtn.appendChild(document.createTextNode('Play')); }
  function play() {
    if (!cur || cur.item.kind !== 'video') { return; }
    if (!kept().length) { return; }
    if (cur.pos >= totalLen() - 0.05) { seek(0); }
    cur.playing = true;
    playBtn.textContent = ''; playBtn.appendChild(icon(ICON.pause)); playBtn.appendChild(document.createTextNode('Pause'));
    video.play().catch(function () { stop(); });
    tick();
  }

  function tick() {
    if (!cur || !cur.playing) { return; }
    var c = cur.e.clips[cur.sel];
    if (c && c.keep !== false) {
      var local = (video.currentTime - c.start) / c.speed;
      cur.pos = M.round((M.offsetOf(cur.e.clips, cur.sel) || 0) + Math.max(0, local));
      if (video.currentTime >= c.end - 0.03 || video.ended) {
        var next = nextKept(cur.sel);
        if (next < 0) { cur.pos = totalLen(); updateUi(); stop(); return; }
        showClip(next); video.play().catch(function () {});
      }
    } else {
      var n = nextKept(cur.sel);
      if (n < 0) { stop(); return; }
      showClip(n);
    }
    updateUi();
    raf = requestAnimationFrame(tick);
  }
  function nextKept(i) { for (var k = i + 1; k < cur.e.clips.length; k++) { if (cur.e.clips[k].keep !== false) { return k; } } return -1; }

  function seek(pos) {
    if (!cur) { return; }
    var len = totalLen();
    pos = M.clamp(pos, 0, len);
    cur.pos = pos;
    var at = M.locate(cur.e.clips, pos);
    if (at) { showClip(at.index, at.source); }
    updateUi();
  }

  function updateUi() {
    if (!cur) { return; }
    var len = totalLen();
    timeEl.textContent = fmt(cur.pos) + ' / ' + fmt(len) + ' s';
    var ph = tl.querySelector('.me-ph'); if (ph) { ph.style.left = (len ? (cur.pos / len * 100) : 0) + '%'; }
    tl.setAttribute('aria-valuenow', String(Math.round(cur.pos * 10) / 10)); tl.setAttribute('aria-valuemax', String(len));
    // fades are shown while previewing: picture and sound follow the same curve
    var g = M.fadeGain(cur.pos, len, num(f.fin.value, 0), num(f.fout.value, 0));
    video.style.opacity = String(0.15 + 0.85 * g);
    var vol = f.muted.checked ? 0 : M.clamp(num(f.volN.value, 100), 0, 100) / 100 * g;
    video.volume = M.clamp(vol, 0, 1);
  }

  function drawTimeline() {
    var len = totalLen();
    tl.textContent = '';
    cur.e.clips.forEach(function (c, i) {
      if (c.keep === false) { return; }
      var s = el('div', { class: 'me-seg' + (i === cur.sel ? ' sel' : ''), text: '#' + (i + 1) + (c.speed !== 1 ? ' ' + c.speed + 'x' : '') });
      s.style.flexGrow = String(Math.max(0.01, M.clipSeconds(c)));
      tl.appendChild(s);
    });
    tl.appendChild(el('div', { class: 'me-ph' }));
    updateUi();
  }

  function drawClips() {
    rowsEl.textContent = '';
    cur.e.clips.forEach(function (c, i) {
      var s = sourceOf(c);
      var st = el('input', { type: 'number', min: 0, step: 0.1, value: c.start, 'aria-label': 'Clip ' + (i + 1) + ' start', disabled: readonly });
      var en = el('input', { type: 'number', min: 0, step: 0.1, value: c.end, 'aria-label': 'Clip ' + (i + 1) + ' end', disabled: readonly });
      var sp = el('input', { type: 'number', min: L.speedMin, max: L.speedMax, step: 0.05, value: c.speed, 'aria-label': 'Clip ' + (i + 1) + ' speed', disabled: readonly });
      var kp = el('input', { type: 'checkbox', 'aria-label': 'Keep clip ' + (i + 1), disabled: readonly }); kp.checked = c.keep !== false;
      var up = el('button', { type: 'button', class: 'btn secondary small', 'aria-label': 'Move clip ' + (i + 1) + ' up', disabled: readonly || i === 0 }, [icon(ICON.up)]);
      var dn = el('button', { type: 'button', class: 'btn secondary small', 'aria-label': 'Move clip ' + (i + 1) + ' down', disabled: readonly || i === cur.e.clips.length - 1 }, [icon(ICON.down)]);
      var rm = el('button', { type: 'button', class: 'btn danger small', 'aria-label': 'Remove clip ' + (i + 1), disabled: readonly || cur.e.clips.length < 2 }, ['Remove']);
      function commit() {
        c.start = M.round(Math.max(0, num(st.value, 0)));
        c.end = M.round(Math.max(c.start + M.MIN_LEN, num(en.value, c.end)));
        c.speed = M.round(M.clamp(num(sp.value, 1), L.speedMin, L.speedMax));
        c.keep = kp.checked;
        if (!kept().length) { c.keep = true; kp.checked = true; }
        drawAll(); seek(Math.min(cur.pos, totalLen()));
      }
      [st, en, sp, kp].forEach(function (x) { x.addEventListener('change', commit); });
      up.addEventListener('click', function () { cur.e.clips = M.move(cur.e.clips, i, -1); cur.sel = i - 1; drawAll(); });
      dn.addEventListener('click', function () { cur.e.clips = M.move(cur.e.clips, i, 1); cur.sel = i + 1; drawAll(); });
      rm.addEventListener('click', function () { cur.e.clips.splice(i, 1); cur.sel = Math.min(cur.sel, cur.e.clips.length - 1); if (!kept().length) { cur.e.clips[0].keep = true; } drawAll(); seek(0); });
      var tr = el('tr', { class: c.keep === false ? 'me-off' : '' }, [el('td', { text: String(i + 1) }), el('td', { text: s.name }), el('td', {}, [st]), el('td', {}, [en]), el('td', {}, [sp]), el('td', {}, [kp]), el('td', { class: 'actions-col' }, [el('div', { class: 'actions' }, [up, dn, rm])])]);
      tr.addEventListener('click', function (ev) { if (ev.target.tagName === 'TR' || ev.target.tagName === 'TD') { seek(M.offsetOf(cur.e.clips, i) || 0); } });
      rowsEl.appendChild(tr);
    });
    totalEl.textContent = 'Edited length: ' + fmt(totalLen()) + ' s, ' + kept().length + ' of ' + cur.e.clips.length + ' clips kept.';
  }
  function drawAll() { if (cur.item.kind === 'video') { drawClips(); drawTimeline(); } updateUi(); }

  /* ---------- dialog controls ---------- */
  playBtn.addEventListener('click', function () { if (cur && cur.playing) { stop(); } else { play(); } });
  var splitBtn = document.getElementById('me-split');
  if (splitBtn) {
    splitBtn.addEventListener('click', function () {
      if (!cur) { return; }
      var at = M.locate(cur.e.clips, cur.pos);
      if (!at) { return; }
      var before = cur.e.clips.length;
      if (before >= L.maxClips) { errEl.textContent = 'A video can have at most ' + L.maxClips + ' clips.'; errEl.hidden = false; return; }
      cur.e.clips = M.split(cur.e.clips, at.index, at.source);
      if (cur.e.clips.length === before) { errEl.textContent = 'Move the playhead away from the edge of a clip to split it.'; errEl.hidden = false; return; }
      errEl.hidden = true;
      cur.sel = at.index + 1;
      drawAll();
    });
  }
  tl.addEventListener('click', function (ev) {
    if (!cur) { return; }
    var r = tl.getBoundingClientRect();
    stop(); seek((ev.clientX - r.left) / r.width * totalLen());
  });
  tl.addEventListener('keydown', function (ev) {
    if (!cur) { return; }
    if (ev.key === 'ArrowLeft') { ev.preventDefault(); stop(); seek(cur.pos - 0.5); }
    if (ev.key === 'ArrowRight') { ev.preventDefault(); stop(); seek(cur.pos + 0.5); }
  });
  var joinBtn = document.getElementById('me-join');
  if (joinBtn) {
    joinBtn.addEventListener('click', function () {
      var id = parseInt(document.getElementById('me-join-sel').value, 10);
      var v = id ? byId(cfg.videos, id) : null;
      if (!v || cur.e.clips.length >= L.maxClips) { return; }
      var add = function (d) {
        cur.e.clips.push({ file_id: id, start: 0, end: M.round(d), speed: 1, keep: true });
        cur.sel = cur.e.clips.length - 1; drawAll();
      };
      if (v.duration) { add(v.duration); return; }
      // unknown length: read it from the file
      var probe = document.createElement('video'); probe.preload = 'metadata';
      probe.onloadedmetadata = function () { add(isFinite(probe.duration) ? probe.duration : 1); };
      probe.onerror = function () { errEl.textContent = 'This video could not be read.'; errEl.hidden = false; };
      probe.src = v.src;
    });
  }
  function soundChanged() { cur.e.muted = f.muted.checked; cur.e.volume = Math.round(M.clamp(num(f.volN.value, 100), 0, 100)); cur.e.fade_in = M.round(M.clamp(num(f.fin.value, 0), 0, L.fadeMax), 2); cur.e.fade_out = M.round(M.clamp(num(f.fout.value, 0), 0, L.fadeMax), 2); updateUi(); }
  f.vol.addEventListener('input', function () { f.volN.value = f.vol.value; soundChanged(); });
  f.volN.addEventListener('input', function () { f.vol.value = f.volN.value; soundChanged(); });
  [f.muted, f.fin, f.fout].forEach(function (i) { i.addEventListener('input', soundChanged); i.addEventListener('change', soundChanged); });
  document.getElementById('me-cancel').addEventListener('click', closeDialog);
  dlg.addEventListener('cancel', function () { stop(); });
  document.getElementById('me-reset').addEventListener('click', function () {
    if (!cur) { return; }
    cur.e = { muted: false, volume: 100, fade_in: 0, fade_out: 0, clips: cur.item.kind === 'video' ? [{ file_id: null, start: 0, end: cur.item.duration || 0, speed: 1, keep: true }] : [] };
    f.muted.checked = false; f.vol.value = f.volN.value = 100; f.fin.value = f.fout.value = 0;
    cur.sel = 0; cur.pos = 0; cur.shown = null;
    if (cur.item.kind === 'video') { showClip(0, 0); }
    drawAll();
  });
  var applyBtn = document.getElementById('me-apply');
  if (applyBtn) {
    applyBtn.addEventListener('click', function () {
      if (!cur) { return; }
      soundChanged();
      var e = cur.e;
      if (cur.item.kind === 'video') {
        e.clips = e.clips.map(M.clean).filter(Boolean);
        // one whole, untouched clip is the same as no edit at all
        if (e.clips.length === 1 && !e.clips[0].file_id && e.clips[0].start === 0 && e.clips[0].speed === 1 && e.clips[0].keep && (!cur.item.duration || e.clips[0].end >= cur.item.duration - 0.05)) { e.clips = []; }
      } else { e.clips = []; }
      var z = zoneEdit(cur.key, true);
      var was = itemEdit(cur.key, cur.item.id);
      e.removed = !!(was && was.removed);
      if (isDefault(e)) { delete z.items[String(cur.item.id)]; } else { z.items[String(cur.item.id)] = e; }
      cleanup(cur.key);
      closeDialog(); render(); markDirty();
    });
  }

  /* ---------- save ---------- */
  if (saveBtn) {
    saveBtn.addEventListener('click', function () {
      var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
      saveBtn.disabled = true; say('Saving...');
      fetch(cfg.saveUrl, { method: 'PUT', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, credentials: 'same-origin', body: JSON.stringify({ zones: edits }) })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
        .then(function (r) {
          saveBtn.disabled = false;
          if (r.ok) {
            dirty = false;
            var empties = emptyBoxes();
            say((r.j.message || 'Saved.') + (empties.length ? ' Warning: ' + empties.join(', ') + (empties.length === 1 ? ' will' : ' will') + ' play nothing because all its items are removed.' : ''), empties.length > 0);
          } else { say((r.j && r.j.message) || 'Could not save.', true); }
        })
        .catch(function () { saveBtn.disabled = false; say('Could not save. Check the connection.', true); });
    });
  }
  window.addEventListener('beforeunload', function (ev) { if (dirty) { ev.preventDefault(); ev.returnValue = ''; } });

  render();
})();
