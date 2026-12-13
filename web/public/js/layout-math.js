/* Pure layout geometry for the broadcast layout editor. Boxes are {x, y, w, h} in percent of the screen (0 to 100).
   Works in the browser (window.LayoutMath) and in node (module.exports) so it can be tested without a browser.
   The focus formulas match app/Support/LayoutMath.php and docs/PLAYER_CUSTOM_LAYOUTS.md. */
(function (root) {
  'use strict';
  var MIN = 2;

  function clamp(v, a, b) { return Math.min(Math.max(v, a), b); }
  function round(v, n) { var f = Math.pow(10, n === undefined ? 3 : n); return Math.round(v * f) / f; }

  /** Keep a box inside the screen with at least MIN percent width and height. */
  function fit(b) {
    var w = clamp(b.w, MIN, 100), h = clamp(b.h, MIN, 100);
    return { x: round(clamp(b.x, 0, 100 - w)), y: round(clamp(b.y, 0, 100 - h)), w: round(w), h: round(h) };
  }

  /** Lines a moving box can snap to: screen edges and centre, plus edges and centres of the other boxes. */
  function lines(others) {
    var xs = [0, 50, 100], ys = [0, 50, 100];
    others.forEach(function (o) {
      xs.push(o.x, o.x + o.w / 2, o.x + o.w);
      ys.push(o.y, o.y + o.h / 2, o.y + o.h);
    });
    return { xs: xs, ys: ys };
  }

  /** Nearest snap for a set of positions on one axis. Returns {delta, line} or null. */
  function nearest(points, targets, tol) {
    var best = null;
    points.forEach(function (p) {
      targets.forEach(function (t) {
        var d = t - p;
        if (Math.abs(d) <= tol && (best === null || Math.abs(d) < Math.abs(best.delta))) { best = { delta: d, line: t }; }
      });
    });
    return best;
  }

  /** Snap a box that is being moved. tolX and tolY are tolerances in percent. Returns the box and the guides to draw. */
  function snapMove(b, others, tolX, tolY) {
    var L = lines(others), guides = [];
    var sx = nearest([b.x, b.x + b.w / 2, b.x + b.w], L.xs, tolX);
    var sy = nearest([b.y, b.y + b.h / 2, b.y + b.h], L.ys, tolY);
    var out = { x: b.x, y: b.y, w: b.w, h: b.h };
    if (sx) { out.x += sx.delta; guides.push({ axis: 'x', pos: sx.line }); }
    if (sy) { out.y += sy.delta; guides.push({ axis: 'y', pos: sy.line }); }
    var f = fit(out);
    return { box: f, guides: guides };
  }

  /** Resize by dragging a handle (n, s, e, w, ne, nw, se, sw) by dx, dy percent from the start box. */
  function resize(b, handle, dx, dy) {
    var x1 = b.x, y1 = b.y, x2 = b.x + b.w, y2 = b.y + b.h;
    if (handle.indexOf('w') !== -1) { x1 = clamp(b.x + dx, 0, x2 - MIN); }
    if (handle.indexOf('e') !== -1) { x2 = clamp(b.x + b.w + dx, x1 + MIN, 100); }
    if (handle.indexOf('n') !== -1) { y1 = clamp(b.y + dy, 0, y2 - MIN); }
    if (handle.indexOf('s') !== -1) { y2 = clamp(b.y + b.h + dy, y1 + MIN, 100); }
    return { x: round(x1), y: round(y1), w: round(x2 - x1), h: round(y2 - y1) };
  }

  /** Snap the edges that move during a resize. */
  function snapResize(b, handle, others, tolX, tolY) {
    var L = lines(others), guides = [];
    var x1 = b.x, y1 = b.y, x2 = b.x + b.w, y2 = b.y + b.h;
    var s;
    if (handle.indexOf('w') !== -1 && (s = nearest([x1], L.xs, tolX))) { x1 += s.delta; guides.push({ axis: 'x', pos: s.line }); }
    if (handle.indexOf('e') !== -1 && (s = nearest([x2], L.xs, tolX))) { x2 += s.delta; guides.push({ axis: 'x', pos: s.line }); }
    if (handle.indexOf('n') !== -1 && (s = nearest([y1], L.ys, tolY))) { y1 += s.delta; guides.push({ axis: 'y', pos: s.line }); }
    if (handle.indexOf('s') !== -1 && (s = nearest([y2], L.ys, tolY))) { y2 += s.delta; guides.push({ axis: 'y', pos: s.line }); }
    return { box: fit({ x: x1, y: y1, w: x2 - x1, h: y2 - y1 }), guides: guides };
  }

  /** Align boxes. One box aligns to the screen, several align to the bounds of the selection.
      mode: left, hcenter, right, top, vmiddle, bottom, center (both centres). Returns new boxes in the same order. */
  function align(boxes, mode) {
    var b = { x: 0, y: 0, w: 100, h: 100 };
    if (boxes.length > 1) {
      var x1 = Math.min.apply(null, boxes.map(function (o) { return o.x; }));
      var y1 = Math.min.apply(null, boxes.map(function (o) { return o.y; }));
      var x2 = Math.max.apply(null, boxes.map(function (o) { return o.x + o.w; }));
      var y2 = Math.max.apply(null, boxes.map(function (o) { return o.y + o.h; }));
      b = { x: x1, y: y1, w: x2 - x1, h: y2 - y1 };
    }
    return boxes.map(function (o) {
      var n = { x: o.x, y: o.y, w: o.w, h: o.h };
      if (mode === 'left') { n.x = b.x; }
      if (mode === 'right') { n.x = b.x + b.w - o.w; }
      if (mode === 'hcenter' || mode === 'center') { n.x = b.x + (b.w - o.w) / 2; }
      if (mode === 'top') { n.y = b.y; }
      if (mode === 'bottom') { n.y = b.y + b.h - o.h; }
      if (mode === 'vmiddle' || mode === 'center') { n.y = b.y + (b.h - o.h) / 2; }
      return fit(n);
    });
  }

  /** Percent rectangle to pixels of a W x H screen. */
  function toPixels(z, W, H) { return { x: z.x / 100 * W, y: z.y / 100 * H, w: z.w / 100 * W, h: z.h / 100 * H }; }

  /** Where the design canvas lands on a display (see docs): a design point (px, py) is drawn at (px*sx+tx, py*sy+ty). */
  function focusTransform(W, H, zone, Dw, Dh, mode) {
    if (mode === 'none' || !zone) { return { mode: 'none', s: Dw / W, sx: Dw / W, sy: Dh / H, tx: 0, ty: 0 }; }
    var p = toPixels(zone, W, H), cx = p.x + p.w / 2, cy = p.y + p.h / 2;
    var s = mode === 'fit' ? Math.min(Dw / p.w, Dh / p.h) : Math.max(Dw / W, Dh / H);
    return { mode: mode, s: s, sx: s, sy: s, tx: Dw / 2 - cx * s, ty: Dh / 2 - cy * s };
  }

  function placeZone(zone, W, H, t) {
    var p = toPixels(zone, W, H);
    return { x: p.x * t.sx + t.tx, y: p.y * t.sy + t.ty, w: p.w * t.sx, h: p.h * t.sy };
  }


  /* ---- Manual alignment (content panned and zoomed inside a zone). Same formulas as app/Support/LayoutMath.php ---- */
  var ZOOM_MIN = 1, ZOOM_MAX = 8;
  /** Content cw x ch px, zone zw x zh px, align {zoom, cx, cy} (percent of the content). cx and cy are clamped so the content covers the zone. */
  function alignRects(cw, ch, zw, zh, a) {
    var zoom = clamp(a.zoom === undefined ? 1 : a.zoom, ZOOM_MIN, ZOOM_MAX);
    var cover = Math.max(zw / cw, zh / ch), s = cover * zoom, dw = cw * s, dh = ch * s;
    var cx = a.cx === undefined ? 50 : a.cx, cy = a.cy === undefined ? 50 : a.cy;
    var dx = Math.min(0, Math.max(zw - dw, zw / 2 - cx / 100 * dw));
    var dy = Math.min(0, Math.max(zh - dh, zh / 2 - cy / 100 * dh));
    return {
      scale: s, zoom: zoom, cx: (zw / 2 - dx) / dw * 100, cy: (zh / 2 - dy) / dh * 100,
      draw: { x: dx, y: dy, w: dw, h: dh }, source: { x: -dx / s, y: -dy / s, w: zw / s, h: zh / s }
    };
  }
  function fitWidthZoom(cw, ch, zw, zh) { var cover = Math.max(zw / cw, zh / ch); return clamp((zw / cw) / cover, ZOOM_MIN, ZOOM_MAX); }
  var api = { MIN: MIN, clamp: clamp, round: round, fit: fit, snapMove: snapMove, snapResize: snapResize, resize: resize, align: align, toPixels: toPixels, focusTransform: focusTransform, placeZone: placeZone, alignRects: alignRects, fitWidthZoom: fitWidthZoom, ZOOM_MIN: ZOOM_MIN, ZOOM_MAX: ZOOM_MAX };
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; } else { root.LayoutMath = api; }
})(typeof window !== 'undefined' ? window : this);
