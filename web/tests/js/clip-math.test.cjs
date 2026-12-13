'use strict';
const fs = require('fs');
const path = require('path');
// public/js/clip-math.js is a plain browser script (the package is type module), so load it with a CommonJS shim.
const mod = { exports: {} };
new Function('module', fs.readFileSync(path.join(__dirname, '../../public/js/clip-math.js'), 'utf8'))(mod);
const M = mod.exports;
let n = 0;
function eq(a, b, label) {
  n++;
  if (JSON.stringify(a) !== JSON.stringify(b)) { console.error('FAIL ' + label + ': ' + JSON.stringify(a) + ' !== ' + JSON.stringify(b)); process.exit(1); }
}

const clips = [
  { file_id: null, start: 0, end: 4, speed: 1, keep: true },
  { file_id: null, start: 4, end: 8, speed: 2, keep: true },
  { file_id: 5, start: 0, end: 2, speed: 1, keep: false },
];
eq(M.clipSeconds(clips[1]), 2, 'clip seconds at double speed');
eq(M.total(clips), 6, 'removed clips do not count');
eq(M.clipSeconds({ start: 0, end: 1, speed: 0 }), 4, 'speed below the minimum is raised to 0.25');
eq(M.clipSeconds({ start: 0, end: 1, speed: 100 }), 0.25, 'speed above the maximum is lowered to 4');

// split
const s = M.split(clips, 0, 1.5);
eq(s.length, 4, 'split makes two clips');
eq([s[0].start, s[0].end, s[1].start, s[1].end], [0, 1.5, 1.5, 4], 'split halves');
eq(s[1].speed, 1, 'halves keep the speed');
eq(M.split(clips, 0, 0.05), clips, 'a split too close to the start is ignored');
eq(M.split(clips, 0, 3.95), clips, 'a split too close to the end is ignored');
eq(M.total(s), 6, 'splitting does not change the length');

// move
eq(M.move(clips, 0, 1).map(c => c.start), [4, 0, 0], 'move down');
eq(M.move(clips, 0, -1), clips, 'move up from the top does nothing');

// locate and offsets
eq(M.locate(clips, 1), { index: 0, source: 1 }, 'locate in the first clip');
eq(M.locate(clips, 4), { index: 1, source: 4 }, 'the start of clip 2');
eq(M.locate(clips, 5), { index: 1, source: 6 }, 'one second into a double speed clip is two source seconds');
eq(M.locate(clips, 6), { index: 1, source: 8 }, 'the very end belongs to the last kept clip');
eq(M.locate(clips, 6.5), null, 'past the end');
eq(M.offsetOf(clips, 1), 4, 'offset of clip 2');
eq(M.offsetOf(clips, 2), null, 'offset of a removed clip');

// fades
eq(M.fadeGain(0, 10, 2, 2), 0, 'fade in starts silent');
eq(M.fadeGain(1, 10, 2, 2), 0.5, 'half way through the fade in');
eq(M.fadeGain(5, 10, 2, 2), 1, 'full volume in the middle');
eq(M.fadeGain(9, 10, 2, 2), 0.5, 'half way through the fade out');
eq(M.fadeGain(10, 10, 2, 2), 0, 'fade out ends silent');
eq(M.fadeGain(3, 10, 0, 0), 1, 'no fades');

// clean
eq(M.clean({ start: 2, end: 2.05, speed: 1 }), null, 'too short');
eq(M.clean({ start: 1, end: 5, speed: 9, keep: false, file_id: '3' }), { file_id: 3, start: 1, end: 5, speed: 4, keep: false }, 'clean clamps and converts');
eq(M.kept(clips).length, 2, 'kept clips');

console.log('all checks passed (' + n + ')');
