// Run with: node tests/js/layout-math.test.cjs (from the web folder)
const assert = require('assert');
const fs = require('fs');
const path = require('path');
// public/js/layout-math.js is a plain browser script (the package is type module), so load it with a CommonJS shim.
const mod = { exports: {} };
new Function('module', fs.readFileSync(path.join(__dirname, '../../public/js/layout-math.js'), 'utf8'))(mod);
const M = mod.exports;
const near = (a, b, e = 0.01) => assert.ok(Math.abs(a - b) <= e, a + ' is not near ' + b);

// fit keeps a box inside the screen with the minimum size
assert.deepStrictEqual(M.fit({ x: 90, y: -5, w: 30, h: 1 }), { x: 70, y: 0, w: 30, h: 2 });

// snap to the screen centre and edges
let r = M.snapMove({ x: 29.2, y: 10, w: 40, h: 40 }, [], 1, 1);
near(r.box.x, 30); assert.ok(r.guides.some((g) => g.axis === 'x' && g.pos === 50));
r = M.snapMove({ x: 0.5, y: 59.4, w: 20, h: 40 }, [], 1, 1);
near(r.box.x, 0); near(r.box.y, 60);
// no snap outside the tolerance
r = M.snapMove({ x: 12, y: 12, w: 20, h: 20 }, [], 1, 1);
assert.deepStrictEqual([r.box.x, r.box.y, r.guides.length], [12, 12, 0]);
// snap to another box's edge
r = M.snapMove({ x: 49, y: 5, w: 10, h: 10 }, [{ x: 10, y: 60, w: 40, h: 20 }], 1.5, 1.5);
near(r.box.x, 50 - 0); // box centre/edges: left 49 -> 50 (edge of other box at 50)
// snapped result never leaves the screen
r = M.snapMove({ x: 99, y: 99, w: 10, h: 10 }, [], 1, 1);
near(r.box.x, 90); near(r.box.y, 90);

// resize: handles, minimum size and screen bounds
assert.deepStrictEqual(M.resize({ x: 10, y: 10, w: 20, h: 20 }, 'se', 10, 5), { x: 10, y: 10, w: 30, h: 25 });
assert.deepStrictEqual(M.resize({ x: 10, y: 10, w: 20, h: 20 }, 'nw', 5, 5), { x: 15, y: 15, w: 15, h: 15 });
assert.deepStrictEqual(M.resize({ x: 10, y: 10, w: 20, h: 20 }, 'e', -50, 0), { x: 10, y: 10, w: 2, h: 20 });
assert.deepStrictEqual(M.resize({ x: 80, y: 10, w: 10, h: 10 }, 'e', 50, 0), { x: 80, y: 10, w: 20, h: 10 });
r = M.snapResize({ x: 10, y: 10, w: 39.5, h: 20 }, 'e', [], 1, 1);
near(r.box.w, 40); // right edge 49.5 -> centre line 50

// align one box to the screen, several to their bounds
assert.deepStrictEqual(M.align([{ x: 5, y: 5, w: 20, h: 10 }], 'center'), [{ x: 40, y: 45, w: 20, h: 10 }]);
assert.deepStrictEqual(M.align([{ x: 5, y: 5, w: 20, h: 10 }], 'right'), [{ x: 80, y: 5, w: 20, h: 10 }]);
assert.deepStrictEqual(M.align([{ x: 5, y: 5, w: 20, h: 10 }], 'bottom'), [{ x: 5, y: 90, w: 20, h: 10 }]);
let two = M.align([{ x: 10, y: 10, w: 20, h: 10 }, { x: 50, y: 40, w: 30, h: 20 }], 'left');
assert.deepStrictEqual([two[0].x, two[1].x], [10, 10]);
two = M.align([{ x: 10, y: 10, w: 20, h: 10 }, { x: 50, y: 40, w: 30, h: 20 }], 'vmiddle');
near(two[0].y, 30 + 0 - 0, 20); // both centred on the selection's vertical middle (35)
near(two[0].y + 5, two[1].y + 10);

// focus: design 1920x1080, zone 40x40 percent centred, display 480x800
const zone = { x: 30, y: 30, w: 40, h: 40 };
let t = M.focusTransform(1920, 1080, zone, 480, 800, 'fit');
near(t.s, 0.625); near(t.tx, -360); near(t.ty, 62.5);
let p = M.placeZone(zone, 1920, 1080, t);
near(p.x, 0); near(p.w, 480); near(p.h, 270); near(p.y, 265);
t = M.focusTransform(1920, 1080, zone, 480, 800, 'center');
near(t.s, 800 / 1080); near(t.tx, 240 - 960 * t.s); near(t.ty, 400 - 540 * t.s);
p = M.placeZone(zone, 1920, 1080, t);
near(p.x + p.w / 2, 240); near(p.y + p.h / 2, 400);
// none stretches to the display
t = M.focusTransform(1920, 1080, zone, 960, 540, 'none');
near(t.sx, 0.5); near(t.sy, 0.5);
// a zone that is not centred still ends up centred on the display
t = M.focusTransform(1000, 1000, { x: 0, y: 0, w: 20, h: 20 }, 300, 200, 'fit');
p = M.placeZone({ x: 0, y: 0, w: 20, h: 20 }, 1000, 1000, t);
near(p.x + p.w / 2, 150); near(p.y + p.h / 2, 100); near(p.h, 200);
// ---- manual alignment: 1920x1080 content in a 400x900 zone (vectors shared with the PHP tests and the player spec)
let a = M.alignRects(1920, 1080, 400, 900, { zoom: 1, cx: 50, cy: 50 });
near(a.scale, 0.8333, 0.0001); near(a.draw.w, 1600); near(a.draw.h, 900); near(a.draw.x, -600); near(a.draw.y, 0);
near(a.source.x, 720); near(a.source.w, 480); near(a.source.h, 1080); near(a.cx, 50);
a = M.alignRects(1920, 1080, 400, 900, { zoom: 1, cx: 0, cy: 50 });      // left edge: clamped
near(a.draw.x, 0); near(a.source.x, 0); near(a.cx, 12.5);
a = M.alignRects(1920, 1080, 400, 900, { zoom: 1, cx: 100, cy: 50 });    // right edge: clamped
near(a.draw.x, -1200); near(a.source.x, 1440); near(a.cx, 87.5);
a = M.alignRects(1920, 1080, 400, 900, { zoom: 2, cx: 50, cy: 50 });
near(a.scale, 1.6667, 0.0001); near(a.draw.w, 3200); near(a.draw.h, 1800); near(a.draw.x, -1400); near(a.draw.y, -450);
near(a.source.x, 840); near(a.source.y, 270); near(a.source.w, 240); near(a.source.h, 540);
a = M.alignRects(1920, 1080, 400, 900, { zoom: 20, cx: 50, cy: 50 });   // zoom is limited to 8
near(a.zoom, 8);
a = M.alignRects(1920, 1080, 400, 900, { zoom: 0.2, cx: 50, cy: 50 });  // and never below 1 (always covers)
near(a.zoom, 1);
// other aspect ratios: 4:3 picture in a wide zone, covering by width
a = M.alignRects(1600, 1200, 1000, 400, { zoom: 1, cx: 50, cy: 0 });
near(a.scale, 0.625); near(a.draw.w, 1000); near(a.draw.h, 750); near(a.draw.y, 0); near(a.source.h, 640);
a = M.alignRects(1600, 1200, 1000, 400, { zoom: 1, cx: 50, cy: 100 });
near(a.draw.y, -350); near(a.source.y, 560);
// fit width: only 1 is possible when the zone is covered by height, and never below 1
near(M.fitWidthZoom(1920, 1080, 400, 900), 1); near(M.fitWidthZoom(1600, 1200, 1000, 400), 1);
console.log('manual alignment: all checks passed');
console.log('layout-math: all checks passed');
