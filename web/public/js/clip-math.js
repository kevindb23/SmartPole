/* Pure timeline maths for the video editor of the broadcast page. A clip is {file_id, start, end, speed, keep} in seconds
   of its source file. Works in the browser (window.ClipMath) and in node (module.exports) so it can be tested.
   The same rules are in app/Support/MediaEdits.php and docs/PLAYER_MEDIA_EDITS.md. */
(function (root) {
  'use strict';
  var SPEED_MIN = 0.25, SPEED_MAX = 4, MIN_LEN = 0.1;

  function clamp(v, a, b) { return Math.min(Math.max(v, a), b); }
  function round(v, n) { var f = Math.pow(10, n === undefined ? 3 : n); return Math.round(v * f) / f; }

  /** Speed of a clip: missing or not a number means 1, otherwise kept between 0.25 and 4 (as on the server). */
  function speedOf(c) { var v = c.speed === undefined || c.speed === null || c.speed === '' ? 1 : Number(c.speed); return clamp(isNaN(v) ? 1 : v, SPEED_MIN, SPEED_MAX); }

  /** Seconds a clip takes when played: length divided by speed. */
  function clipSeconds(c) { return Math.max(0, (c.end - c.start) / speedOf(c)); }

  /** Seconds of the kept clips. */
  function total(clips) {
    return round(clips.reduce(function (t, c) { return c.keep === false ? t : t + clipSeconds(c); }, 0));
  }

  /** Split clip i at source time t. Both halves keep file, speed and keep flag. Returns a new list, or the same list when t is too close to an edge. */
  function split(clips, i, t) {
    var c = clips[i];
    if (!c || t - c.start < MIN_LEN || c.end - t < MIN_LEN) { return clips; }
    var a = { file_id: c.file_id, start: c.start, end: round(t), speed: c.speed, keep: c.keep };
    var b = { file_id: c.file_id, start: round(t), end: c.end, speed: c.speed, keep: c.keep };
    return clips.slice(0, i).concat([a, b], clips.slice(i + 1));
  }

  /** Move clip i by delta places (-1 up, +1 down). */
  function move(clips, i, delta) {
    var j = i + delta;
    if (i < 0 || i >= clips.length || j < 0 || j >= clips.length) { return clips; }
    var out = clips.slice(); var tmp = out[i]; out[i] = out[j]; out[j] = tmp; return out;
  }

  /** Where a position on the edited timeline (seconds, kept clips only) falls: {index, source} or null past the end. */
  function locate(clips, pos) {
    var t = 0;
    for (var i = 0; i < clips.length; i++) {
      var c = clips[i];
      if (c.keep === false) { continue; }
      var len = clipSeconds(c);
      if (pos < t + len || (i === lastKept(clips) && pos <= t + len)) {
        return { index: i, source: round(c.start + (pos - t) * speedOf(c)) };
      }
      t += len;
    }
    return null;
  }
  function lastKept(clips) { for (var i = clips.length - 1; i >= 0; i--) { if (clips[i].keep !== false) { return i; } } return -1; }

  /** Start of clip i on the edited timeline, or null when the clip is removed. */
  function offsetOf(clips, i) {
    if (clips[i] && clips[i].keep === false) { return null; }
    var t = 0;
    for (var k = 0; k < i; k++) { if (clips[k].keep !== false) { t += clipSeconds(clips[k]); } }
    return round(t);
  }

  /** Gain 0 to 1 at position pos of a timeline of length len with the given fade in and out (seconds), linear. */
  function fadeGain(pos, len, fadeIn, fadeOut) {
    var g = 1;
    if (fadeIn > 0 && pos < fadeIn) { g = Math.min(g, pos / fadeIn); }
    if (fadeOut > 0 && pos > len - fadeOut) { g = Math.min(g, (len - pos) / fadeOut); }
    return round(clamp(g, 0, 1), 4);
  }

  /** Clean a clip the way the server does. Returns null when it is shorter than MIN_LEN. */
  function clean(c) {
    var start = round(clamp(Number(c.start) || 0, 0, 86400)), end = round(clamp(Number(c.end) || 0, 0, 86400));
    if (end - start < MIN_LEN) { return null; }
    return { file_id: c.file_id ? Number(c.file_id) : null, start: start, end: end, speed: round(speedOf(c)), keep: c.keep !== false };
  }

  /** The kept clips a player is given: start, end, speed (and the other file's id). */
  function kept(clips) {
    return clips.filter(function (c) { return c.keep !== false; });
  }

  var api = { SPEED_MIN: SPEED_MIN, SPEED_MAX: SPEED_MAX, MIN_LEN: MIN_LEN, clipSeconds: clipSeconds, total: total, split: split, move: move, locate: locate, offsetOf: offsetOf, fadeGain: fadeGain, clean: clean, kept: kept, clamp: clamp, round: round };
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; } else { root.ClipMath = api; }
})(typeof window !== 'undefined' ? window : this);
