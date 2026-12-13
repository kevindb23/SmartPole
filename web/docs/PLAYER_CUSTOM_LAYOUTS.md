# Custom layouts: spec for the Android player

See also `PLAYER_MEDIA_EDITS.md` for the optional per item and per box video and audio edits (mute, volume, clips, speed, fades, box audio).

## Message for the Android thread (manual alignment, added after v1.3.0)

Kevin wants a custom screen (for example 400 x 900) to act as a **window onto the content** (for example a 1920 x 1080 video), with the part that shows chosen by hand in the web editor. Implement exactly this, on top of the custom layout rendering you already have:

1. Read `zones[i].align` = `{enabled, zoom, cx, cy}`. Missing or `enabled:false` means "use `fit`" exactly as before.
2. When `enabled` is true, ignore `fit` for that zone and draw each item with the formulas in section 8 (cover scale times zoom, the content point cx/cy at the centre of the zone, clamped so the content always covers the zone, everything clipped to the zone rectangle).
3. It applies to pictures and videos (video: the decoded frame, after rotation metadata is applied). Web pages, widgets and text ignore `align`.
4. cx, cy and zoom are percentages/ratios, never pixels: every item uses its **own native size** with the same numbers (mixed playlists work; each item is re-computed when it starts).
5. The zone rectangle in pixels is the one you already compute (percent of the display, or the placed rectangle when a focus transform is active; see section 4).
6. Port the test vectors in section 9 as JVM unit tests next to `LayoutMathTest`.

Nothing else changes: the manifest keeps every earlier field, `version` changes whenever alignment changes, and older players simply ignore `align` and keep using `fit`.

Status: web side done (v1.3.1 work, not released yet); player alignment not implemented. Read `DEVICE_API.md` ("Custom layouts") first; this file is the build spec.

## 1. Manifest fields

`GET /api/device/manifest` -> `broadcast` now also carries:

```json
"layout": "custom",               // preset key, or "custom"
"layout_mode": "custom",          // "preset" | "custom"
"screen": {"width": 1920, "height": 1080},   // design canvas in px
"focus": {"zone": 1, "mode": "fit"},          // mode: none | fit | center, zone = id of a zone
"zones": [{
  "index": 1, "name": "Ticker",
  "rect": [30, 70, 40, 20],       // legacy [x,y,w,h], same numbers as x,y,w,h
  "x": 30, "y": 70, "w": 40, "h": 20,   // percent of the design canvas, floats
  "z": 1,                         // stacking order, higher is on top
  "fit": "contain",               // contain | cover | stretch (ignored when align.enabled)
  "align": {"enabled": true, "zoom": 1.8, "cx": 61.4, "cy": 50},   // manual alignment, see section 8
  "loopback": [PLAYLIST], "advertising": [PLAYLIST]
}]
```

Presets use the same fields: `layout_mode` is `preset`, `screen` is 1920x1080 unless the user changed it, `x,y,w,h` equal `rect`, `z` is 0 and `fit` is `contain`. A player can therefore render every broadcast through the new code path.

## 2. Percent to pixels

For a canvas of `W x H` pixels (the display itself when no focus is set):

```
px.x = x / 100 * W      px.w = w / 100 * W
px.y = y / 100 * H      px.h = h / 100 * H
```
Round x and y down and w and h so that `x + w` never passes the next box edge by more than 1 px (`right = round((x+w)/100*W)`, `w = right - left`). Clip every zone to its rectangle.

## 3. Z order and fit

Draw zones in ascending `z`; equal `z` keeps manifest order. Zones may overlap. `fit` applies to pictures and videos inside the zone: `contain` keeps the aspect ratio and shows all of it (letterbox), `cover` keeps the aspect ratio and fills the zone (crop), `stretch` fills ignoring aspect. Web pages, widgets and text always fill the zone.

## 4. Focus

When `focus.mode` is `none`, or `focus.zone` is null or not in `zones`, draw the whole design canvas stretched to the display: `scaleX = Dw / W`, `scaleY = Dh / H`. This is today's behaviour (percentages of the display).

Otherwise the design canvas is drawn at a uniform scale `s` and offset `(tx, ty)` and everything outside the display is clipped. A design pixel `(px, py)` lands at `(px*s + tx, py*s + ty)` on a display of `Dw x Dh`. Let `F` be the focus zone in design pixels (`fx, fy, fw, fh`) and `cx = fx + fw/2`, `cy = fy + fh/2`.

- **fit**: `s = min(Dw / fw, Dh / fh)`. The focus zone is fully visible, as large as the display allows, and centred.
- **center**: `s = max(Dw / W, Dh / H)` (the design just covers the display). The focus zone keeps its relative size and is centred; the rest is clipped.

Both: `tx = Dw/2 - cx*s`, `ty = Dh/2 - cy*s`. The result is the same code for every zone: `rectOnDisplay = (px.x*s + tx, px.y*s + ty, px.w*s, px.h*s)`.

If the display has the same aspect ratio as `screen` and the mode is `center`, `s = Dw / W`, `tx = ty = 0` and the picture is the whole design, so nothing is lost. With `fit` the focus zone is magnified even then; that is intended.

### Worked example A: 480x800 display, 1920x1080 design, focus zone 30,30,40,40 %

Zone in design pixels: `fx=576, fy=324, fw=768, fh=432`, centre `(960, 540)`.

- fit: `s = min(480/768, 800/432) = 0.625`. `tx = 240 - 960*0.625 = -360`, `ty = 400 - 540*0.625 = 62.5`. The zone lands at x 0, y 265, 480 x 270. The surrounding boxes are clipped at the left and right edges.
- center: `s = max(480/1920, 800/1080) = 0.7407`. `tx = 240 - 960*0.7407 = -471.1`, `ty = 400 - 540*0.7407 = 0`. The zone is 568.9 x 320 px, centred (x -44.4 .. 524.4, y 240 .. 560), so a little of it is clipped left and right and the rest of the design fills above and below.

### Worked example B: focus fills a portrait phone

Design 1080x1920, focus zone 10,20,80,30 %: `fw=864, fh=576`. Display 480x800: fit gives `s = min(480/864, 800/576) = 0.5556`, the zone becomes 480x320 centred vertically.

## 5. Fallback rules

- No `screen`, `layout_mode` or `zones[].x`: older manifest. Use `rect` as percent of the display and ignore focus.
- Unknown `fit` value: treat as `contain`. Unknown `focus.mode`: treat as `none`. Missing `z`: 0.
- `screen.width` or `height` missing or below 1: stretch to the display.
- A zone with `w` or `h` <= 0: skip it. Never crash on an unknown field.
- Changing only the layout changes `version`, so the existing "re-apply on new version" logic is enough.

## 6. Test cases (JVM unit tests on the pure maths)

| Case | Input | Expect |
|---|---|---|
| none | W,H 1920x1080, display 960x540 | sx = sy = 0.5, tx = ty = 0 |
| fit portrait | A above | s 0.625, zone 480x270 at (0, 265) |
| center portrait | A above | s 0.7407, zone centred at (240, 400) |
| same aspect, center | 1920x1080 on 1280x720 | s 0.6667, tx = ty = 0 |
| off-centre zone | design 1000x1000, zone 0,0,20,20 %, display 300x200, fit | s 1.0, zone centre (150, 100) |
| z order | zones z 2, 0, 1 | draw order 0, 1, 2 |
| legacy manifest | zones with only `rect` | rendered as percent of the display, no focus |
| bad focus | focus.zone not in zones | whole canvas |
| tiny zone | w = 0 | skipped |

The same formulas are checked by `tests/Feature/CustomLayoutTest.php` (PHP) and `tests/js/layout-math.test.cjs` (JS), so the numbers in the table are reproducible.

## 8. Manual alignment (`zones[i].align`)

Fields: `enabled` (bool, default false), `zoom` (1.0 to 8.0), `cx` and `cy` (0 to 100, percent of the content width and height: the content point that sits at the centre of the zone). All three are resolution independent. Presets always send `{"enabled":false,"zoom":1,"cx":50,"cy":50}` (alignment is a custom layout feature).

Inputs for one item: native content size `cw x ch` px (picture size, or video frame size after rotation metadata: swap width and height for 90 and 270 degrees) and the zone size `zw x zh` px on the display.

```
cover  = max(zw / cw, zh / ch)            // scale at which the content just covers the zone
zoom   = clamp(zoom, 1, 8)
scale  = cover * zoom
dw     = cw * scale ;  dh = ch * scale     // content drawn size, always >= zone size
dx     = zw/2 - cx/100 * dw                // draw position of the content in zone coordinates
dy     = zh/2 - cy/100 * dh
dx     = min(0, max(zw - dw, dx))          // clamp: the content always covers the zone
dy     = min(0, max(zh - dh, dy))
source = ( -dx/scale, -dy/scale, zw/scale, zh/scale )   // visible part, in content pixels
```
Draw the whole content at `(dx, dy, dw, dh)` relative to the zone's top-left and clip to the zone rectangle. Never letterbox when `enabled`. `cx` and `cy` as stored may be outside the reachable range after the screen or content size changes; the clamp above is authoritative.

Mixed content sizes: the same `align` is applied to every item and each item is computed with its own `cw x ch`. A 1280 x 720 picture and a 1920 x 1080 video in a 400 x 900 zone both show the same relative part of the picture. Pictures behave like video.

Screens that differ from the design size: `zw x zh` is the zone as it is on the real display (percentage of the display, or the placed rectangle `w*s x h*s` when a focus transform is active, section 4). The alignment itself never scales with the design size.

Rotation: if the player rotates the whole canvas (display rotation), compute `zw x zh` in the rotated canvas, as for everything else. Video rotation metadata only changes `cw x ch` (swap for 90 and 270).

### Worked example 1: 1920x1080 video in a 400x900 screen (one zone filling the screen)

`cover = max(400/1920, 900/1080) = 0.8333`, zoom 1: content drawn `1600 x 900`, the window shows 400 of the 1600 px width (25 percent).
- cx 50: `dx = 200 - 800 = -600`; visible source x 720 to 1200 of 1920 (the middle).
- cx 0: `dx = 200`, clamped to 0; visible source x 0 to 480 (left edge). Reported cx becomes 12.5.
- cx 100: `dx = 200 - 1600 = -1400`, clamped to -1200; visible source x 1440 to 1920 (right edge). Reported cx 87.5.
- zoom 2, cx 50, cy 50: scale 1.6667, drawn 3200 x 1800, `dx = -1400`, `dy = -450`; visible source x 840, y 270, 240 x 540.

### Worked example 2: 4:3 picture in a wide zone

Picture 1600 x 1200 in a 1000 x 400 zone: `cover = max(0.625, 0.333) = 0.625`, drawn 1000 x 750 (covers by width), so only the vertical position matters: cy 0 shows source y 0 to 640, cy 100 shows y 560 to 1200.

### Worked example 3: mixed sizes

Zone 400 x 900, align `{zoom 1, cx 61.4, cy 50}`. Video 1920x1080: drawn 1600 x 900, `dx = 200 - 982.4 = -782.4`. Picture 1280x720: `cover = 1.25`, drawn 1600 x 900, the same `dx`. Both show the same part.

## 9. Test vectors (zone zw x zh, content cw x ch, align -> expected)

| # | Content | Zone | align (zoom, cx, cy) | draw x, y, w, h | source x, y, w, h | reported cx |
|---|---|---|---|---|---|---|
| 1 | 1920x1080 | 400x900 | 1, 50, 50 | -600, 0, 1600, 900 | 720, 0, 480, 1080 | 50 |
| 2 | 1920x1080 | 400x900 | 1, 0, 50 | 0, 0, 1600, 900 | 0, 0, 480, 1080 | 12.5 |
| 3 | 1920x1080 | 400x900 | 1, 100, 50 | -1200, 0, 1600, 900 | 1440, 0, 480, 1080 | 87.5 |
| 4 | 1920x1080 | 400x900 | 2, 50, 50 | -1400, -450, 3200, 1800 | 840, 270, 240, 540 | 50 |
| 5 | 1920x1080 | 400x900 | 20, 50, 50 | zoom clamped to 8 | | |
| 6 | 1920x1080 | 400x900 | 0.2, 50, 50 | zoom clamped to 1 (same as 1) | | |
| 7 | 1600x1200 | 1000x400 | 1, 50, 0 | 0, 0, 1000, 750 | 0, 0, 1600, 640 | |
| 8 | 1600x1200 | 1000x400 | 1, 50, 100 | 0, -350, 1000, 750 | 0, 560, 1600, 640 | |
| 9 | 1280x720 | 400x900 | 1, 50, 50 | -600, 0, 1600, 900 | 480, 0, 320, 720 | 50 |
| 10 | 1080x1920 (rotated 90 from 1920x1080 metadata) | 400x900 | 1, 50, 50 | cover = max(0.370, 0.469) = 0.469, drawn 506.2 x 900, dx -53.1 | | |

The same vectors (1 to 6, 7, 8, 9) are asserted by `tests/Feature/CustomLayoutTest.php` (PHP, `App\Support\LayoutMath::alignRects`) and `tests/js/layout-math.test.cjs` (JS, the editor preview), so the editor shows exactly what the player must draw.
