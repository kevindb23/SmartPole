# Device API (Android player protocol)

Base path: `/api/device`. All bodies and responses are JSON (`Content-Type: application/json`, send `Accept: application/json`) except media downloads and the optional file upload on command acks. Use HTTPS in production. Timestamps are ISO 8601.

## Overview and lifecycle

1. First launch: `POST /register` -> store `token` (secret, shown once) and the 6-digit `duid` (pairing code). Show the code on screen.
2. Poll `GET /status` every `poll_seconds` (4 s while unpaired). The user types the code into the web app ("Activate device"). When `activated` becomes true, switch to normal operation.
3. Normal operation: `POST /heartbeat` every `poll_seconds` (30 s). It returns pending **tasks** and **commands**. If `manifest_version` differs from the one you applied (or a task arrives), `GET /manifest`, download missing files, apply, then report `applied_version` on the next heartbeat and ack the task.
4. If any call (except register) returns **401**, the device was removed or the token is invalid: discard the token and start again from `register`.
5. The pairing code expires (default 15 min). While unactivated, `/status` silently returns a new `duid` and `expires_at` when the old one expired; re-display it. The token stays valid.

## Authentication

`Authorization: Bearer <token>` on everything except `register`. The server stores only `sha256(token)`. Missing/wrong token: `401 {"error":"unauthorized","message":"..."}`.

## Rate limits

`register`: 10/min per IP. Everything else: 240/min per token. Exceeded: `429` with `Retry-After`. Normal polling uses ~2/min.

## Endpoints

### POST /register  (no auth)
Request (all optional): `{"app_version":"1.2.0","android_version":"12"}`
`201`: `{"duid":"482913","token":"<40 chars>","expires_at":"2026-12-11T10:15:00+00:00","poll_seconds":4}`
Store the token in private app storage (not backed up/world readable).

### GET /status
Not activated: `{"activated":false,"expired":false,"duid":"482913","name":null,"expires_at":"...","poll_seconds":4}`
Activated: `{"activated":true,"expired":false,"duid":"482913","name":"Lobby screen","poll_seconds":30}`
`duid` can change while unactivated: always show the latest value. Calling this marks the device as seen.

### POST /heartbeat  (activated devices only)
Request (all optional but send what you know):
```json
{"app_version":"1.2.0","android_version":"12","state":"playing","download_percent":100,
 "now_playing":"sample.png","storage_free_bytes":8589934592,"applied_version":3,"ip":"192.168.1.20"}
```
`state` is one of `idle, waiting_to_play, downloading, ready_to_play, playing, error`. `download_percent` 0-100. `applied_version` is the integer **`revision`** of the manifest the device has applied (see below), 0 if none.
Response `200`:
```json
{"manifest_version":"<sha256>","revision":3,"poll_seconds":30,
 "settings":{"start_on_boot":true,"auto_restart":true,"legacy_player":false,"restart_network_on_error":false,"max_volume":false,"brightness":100},
 "tasks":[{"id":17,"action":"update","version":3}],
 "commands":[{"id":5,"type":"screenshot"}]}
```
Not activated: `409 {"error":"not_activated"}` (go back to `/status`).
Tasks and commands are marked `sent` when returned; they are returned **once**, so persist them locally until acked. `settings` are the desired device settings; apply them every heartbeat (brightness 0-100).

### GET /manifest  (activated devices only)
Returns what to play (`Cache-Control: no-store`):
```json
{"version":"<sha256 of content>","revision":3,"action":"play",
 "broadcast":{"id":1,"name":"Lobby","layout":"main_bottom",
   "zones":[{"index":0,"rect":[0,0,100,80],"loopback":[PLAYLIST],"advertising":[PLAYLIST]}],
   "schedule":{"date_from":null,"date_to":null,"time_from":null,"time_to":null,"weekdays":127,"timezone":"UTC"}},
 "files":[{"uuid":"...","size":80,"sha256":"...","url":"https://host/api/device/media/<uuid>"}]}
```
- `rect` = `[x,y,w,h]` in percent of the screen. Zone 0 is the main zone.
#### Custom layouts
`broadcast` also has `layout_mode` (`preset|custom`), `screen` (`{width,height}` design size in px), `focus` (`{zone,mode}`, mode `none|fit|center`) and, per zone, `name`, `x,y,w,h` (percent of the design screen, same numbers as `rect`), `z` (stacking, higher on top) and `fit` (`contain|cover|stretch`). For custom layouts `layout` is `"custom"` and `index` is the zone id (not necessarily 0..n-1). Presets send the same fields so a player can use one code path; old players keep reading `rect`.
```json
"broadcast":{"id":1,"name":"Kiosk","layout":"custom","layout_mode":"custom",
  "screen":{"width":1920,"height":1080},"focus":{"zone":1,"mode":"fit"},
  "zones":[{"index":0,"name":"Main","rect":[0,0,100,100],"x":0,"y":0,"w":100,"h":100,"z":0,"fit":"cover","loopback":[],"advertising":[]},
           {"index":1,"name":"Offer","rect":[30,30,40,40],"x":30,"y":30,"w":40,"h":40,"z":1,"fit":"contain","loopback":[PLAYLIST],"advertising":[]}]}
```
Manual alignment: each zone also has `align:{enabled,zoom,cx,cy}` (zoom 1 to 8, cx/cy percent of the content; draw rectangle = cover scale x zoom, content point cx/cy at the zone centre, clamped to cover); see PLAYER_CUSTOM_LAYOUTS.md section 8. `fit` is ignored while `align.enabled`. Rendering rules, focus scaling formulas and test cases: `docs/PLAYER_CUSTOM_LAYOUTS.md`. In short: pixels = percent / 100 x canvas; draw by ascending `z`; with focus `fit` the canvas is scaled by `min(Dw/fw, Dh/fh)`, with `center` by `max(Dw/W, Dh/H)`, and the focus zone is centred on the display.

- PLAYLIST = `{"id","name","mix":false,"tracks":[TRACK]}`; if `mix` is true shuffle track order per loop.
- TRACK = `{id, source: file|url|widget, name, type, duration, resume, mute_others, interval_min, date_from, date_to, time_from, time_to, weekdays, + uuid | url | widget}`.
  - `type`: `video, audio, picture, web, youtube` (source file/url) or `widget`. For `web` files (zip) download, unpack locally and open `index.html`; the server never unpacks.
  - `duration`: seconds to show pictures/web/youtube/widgets; for video/audio it is the file duration if known (play the media to its end regardless).
  - `weekdays`: bitmask, bit0 = Monday ... bit6 = Sunday, 127 = every day. Dates `YYYY-MM-DD`, times `HH:MM`, interpreted in the broadcast `schedule.timezone`. null = no restriction. A track plays only inside its own window; the broadcast schedule gates everything.
  - Advertising playlists: play each track every `interval_min` minutes, interrupting the loopback playlist of the zone; `resume` = continue the interrupted item afterwards; `mute_others` = mute other zones while it plays.
  - `widget`: `{"type":"scrolling_text|clock|compact_clock|weather|compact_weather|digital_board","config":{...}}`. Config keys: scrolling_text `text, speed(slow|normal|fast), font_size, text_color, background_color`; clocks `format(12h|24h), timezone, show_seconds, show_date, text_color, background_color`; weather `city, units(metric|imperial), text_color, background_color`; digital_board `title, lines (newline separated), text_color, background_color`. Missing keys: use defaults.
- No broadcast playing for this device: `{"version":"<sha256>","revision":0,"action":"stop","broadcast":null,"files":[]}`. Stop playback and delete cached media that is no longer listed.
- `version` is a content hash: equal version = nothing to do. `revision` is the integer counter that tasks carry (`task.version`) and that you report as `applied_version`.

### GET /media/{uuid}
Streams the file. Only files in the device's current playing manifest are served; anything else (including after the broadcast stopped or changed) is `404`. Sends `ETag: "<sha256>"`, `Accept-Ranges: bytes`, `Last-Modified`, `Cache-Control: private, no-store`.
**Resumable download rules**
- Download to `<uuid>.part`. If it exists with N bytes, send `Range: bytes=N-` (and `If-Range: "<sha256>"` using the ETag you saw earlier). `206` = append; `200` = server ignored the range or the file changed: restart from 0. `416` = your offset is past the end: delete the part file and restart.
- After completion verify `size` and `sha256` from the manifest; on mismatch delete and retry. Only then rename to the final name. Never play a partially downloaded file.
- Download files sequentially or max 2 in parallel; report `state:"downloading"` and `download_percent` (bytes done / total bytes of missing files) in heartbeats.
- Keep downloads independent from the heartbeat loop so progress reports continue.

### POST /tasks/{id}/ack
`{"status":"successful"|"failed","message":"optional, max 250 chars"}` -> `{"ok":true}`.
Task `action`: `play` (start broadcast), `update` (manifest changed: re-fetch and apply), `stop`, `remove`. A newer task for the same broadcast supersedes older unsent ones, so treat **every** play/update/stop task as "fetch /manifest and converge to it". Ack after the new manifest is applied (downloads complete, playing). Ack `failed` with a short message when it cannot be done.

### POST /commands/{id}/ack
JSON `{"status":"successful"|"failed","result":"optional text, max 2000"}` or `multipart/form-data` with the same fields plus `file` (screenshot PNG/JPEG or text log, max 10 MB; only for `screenshot` and `log` commands). `{"ok":true}`.
Command `type`: `screenshot, log, reset_broadcast (drop applied broadcast and re-sync), restart, refresh (re-fetch manifest now), clear_cache`. Execute and ack once.

## Account sign-up and sign-in from the player

These endpoints let a person create an account and sign the TV in without using the dashboard. They use the normal device `Authorization: Bearer <device token>` header, and the device may still be unactivated. The app **stores no password and no user token**: a successful login simply activates this device, and from then on only the device token is used. A **401 always means the device token is invalid** (re-register the device); a **422 is a user error** to show on screen. Send these requests over HTTPS only, never log or persist the password, and clear it from memory after the call.

Accounts created here are normal self-registered owners (the first account ever on an empty server becomes the administrator and needs no verification). Verification rules are the same as on the web: code of 6 digits, valid 15 minutes, 5 wrong attempts invalidate it, the email also contains a link valid for 60 minutes.

### POST /api/device/account/register
Request: `{"name":"Ann","email":"ann@example.com","password":"...","password_confirmation":"..."}`  
`201` `{"email":"ann@example.com","verification_required":true,"code_ttl_seconds":900,"resend_after_seconds":60}`  
`422` Laravel validation shape `{"message","errors":{"email":["The email has already been taken."]}}` (email unique ignoring case, password at least 8 characters). No token is returned and the device is **not** activated or attached.

### POST /api/device/account/verify
Request: `{"email":"ann@example.com","code":"123456"}`

| Status | Body |
|---|---|
| 200 | `{"verified":true}` |
| 422 | `{"error":"invalid_code","attempts_left":4}` (an unknown email, nothing pending or a malformed code answers `attempts_left: 0`) |
| 410 | `{"error":"code_expired"}` |
| 423 | `{"error":"too_many_attempts"}` (the code is invalidated; call resend) |

### POST /api/device/account/resend
Request: `{"email":"ann@example.com"}`  
`200` `{"resend_after_seconds":60}`, identical whether or not the email exists or is already verified (a mail is sent only when the account exists and is unverified).  
`429` `{"error":"too_many_requests"}` with a `Retry-After` header: at most one per 60 seconds and 5 per hour per email address, plus per device and IP limits. A new code replaces the previous one.

### POST /api/device/account/login
Request: `{"email":"ann@example.com","password":"...","device_name":"Lobby TV"}`

Checks the credentials and, if they are right and the email is verified, activates **this device** in the user's account exactly like "Activate device" in the dashboard: the account is the user's account (team members and admin-created users claim into their owner's or the administrator's account), the user needs the `devices.manage` permission, the account's device limit applies, and the pairing code expiry is cleared.

| Status | Body |
|---|---|
| 200 | `{"activated":true,"name":"Lobby TV"}` |
| 403 | `{"error":"email_not_verified"}` (only after the password was correct) |
| 409 | `{"error":"already_activated"}` (this device is already activated) |
| 422 | `{"message":"These credentials do not match our records.","errors":{"email":["These credentials do not match our records."]}}` for wrong password, unknown email, suspended user and missing permission alike |
| 422 | `{"message":"Device limit reached for this account.","errors":{"device":["Device limit reached for this account."]}}` |
| 429 | `{"error":"too_many_attempts"}` with `Retry-After`: 5 failures per 15 minutes per email and IP, and about 10 requests per minute per device and IP |

Typical flow: register, then verify with the emailed code (or open the link on any device), then login. The 6 digit pairing code in the dashboard keeps working as an alternative.

## Errors

| Status | Meaning |
|---|---|
| 401 | invalid/removed token: re-register |
| 404 | unknown task/command or media not allowed right now |
| 409 | `not_activated` |
| 422 | validation: `{"message","errors":{field:[..]}}` |
| 429 | rate limited, honour `Retry-After` |
| 5xx | server problem: retry with backoff |

## Retry and backoff guidance
- Network error/5xx: retry with exponential backoff 2 s, 4 s, ... capped at 60 s, plus random jitter of up to 25 %. Reset on success. Keep playing the last applied content while offline.
- Do not treat 404 on media as transient: re-fetch the manifest (the broadcast probably changed).
- Persist: token, applied manifest + files, pending task/command ids, so the player resumes after reboot with no network.
- Clock: use device time with the broadcast timezone for schedules.

## Security notes
- Token is a bearer secret: HTTPS only, private storage, never log it. The server keeps only its SHA-256.
- The pairing code is short-lived and only identifies the device during activation.
- Never execute downloaded content as native code; web zips run inside a WebView with file access to their own folder only, JavaScript allowed, no access to the token.
- Verify `sha256` of every downloaded file.
- Do not follow redirects to other hosts for `/media` and API calls.

### POST /snapshot  (activated devices only, multipart)

The player sends a small JPEG of its own view about once a minute (no screen-capture permission needed).
Field `file`: `image/jpeg`, at most 512 KB. Stored as the latest snapshot for the Remote page. Returns `{"ok": true}`.
Anything other than a JPEG returns 422.

### Commands with a payload

Heartbeat `commands[]` items are `{id, type, payload}`. `payload` is only set for `message`: the text (at most 200 characters) to show full screen on the TV. The player shows it until it is tapped or for 5 minutes, then acks it as `successful`. A `screenshot` command that acks a JPEG also updates the latest snapshot.
