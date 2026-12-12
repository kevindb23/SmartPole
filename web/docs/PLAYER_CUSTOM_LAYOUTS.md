# Custom layouts: spec for the Android player

Status: web side done, player not changed yet. Read `DEVICE_API.md` ("Custom layouts") first; this file is the build spec.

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
  "fit": "contain",               // contain | cover | stretch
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
