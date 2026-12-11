# Signage system plan: Laravel Blade dashboard + Android player (APK)

An original system that reuses the *general approach* found in the earlier study (pairing code, polling heartbeat, playlists, schedules, offline cached playback). No code, assets or branding from the decompiled app. Working name: **Signage** (rename freely).

## Assumptions (tell me if any is wrong)
- Laravel 12 (PHP 8.3+), Blade + Tailwind (CDN for MVP), MySQL/SQLite, Laravel Breeze (Blade stack) for login.
- Android player: Kotlin, minSdk 24, ExoPlayer (Media3), WorkManager, plain HTTPS polling. No FCM in v1.
- Full-screen single zone per screen (no multi-region layouts) in the MVP. Content = videos and images.
- Files on local disk (`storage/app/private/media`), served by Laravel with Range support. S3/CDN later.
- Players are trusted kiosk devices (TV boxes/tablets you control), sideloaded APK, no Play Store.

## Architecture
```
Dashboard (Blade) -> Laravel (DB + private storage) <-HTTPS poll- Android player
upload media, build playlists,    /api/device/*           register -> show code
schedule per screen, pair code    manifest = versioned     heartbeat every 30s
                                  JSON of schedules+files  download to disk, verify sha256, play offline
```

## Data model (implemented in the migration)
| Table | Key columns |
|---|---|
| users | Laravel default (Breeze) |
| screens | user_id (null until paired), name, pair_code, pair_expires_at, token_hash, last_seen_at, state, now_playing, download_percent, storage_free_bytes, manifest_version, timezone |
| media | user_id, name, type (video/image), path, mime, size, sha256 |
| playlists / playlist_items | playlist_id, media_id, position, duration_sec (images) |
| schedules | screen_id, playlist_id, starts_on, ends_on, start_time, end_time, weekdays bitmask, priority |
| screen_commands | screen_id, type (refresh/restart/clear_cache), status (new/sent/done/failed) |

## Device API (`/api/device/*`, JSON, bearer token)
| Call | Purpose |
|---|---|
| `POST register` (no auth, throttled) | Returns `pair_code` (6 digits, 15 min), and a secret `token` the device stores. |
| `GET status` | Device polls every 3-5 s while the code is on screen; `paired: true` moves it to the player. If `expired`, call register again. |
| `POST heartbeat` | Sends app/os version, free storage, state, download %, now_playing, applied `manifest_version`. Returns current `manifest_version`, `poll_seconds`, pending `commands`. |
| `GET manifest` | Schedules (dates, times, weekdays, priority) with playlist items, plus `files[]` with `url`, `sha256`, `size`. `version` = hash of content, so the device refetches only when it changes. |
| `GET media/{id}` | File download, supports HTTP Range so downloads resume. |
| `POST commands/{id}/ack` | `done` or `failed`. |

Security basics built in: token stored hashed, pairing code expires, `register` and API throttled, media only served to the owning account's screens, all dashboard routes ownership-checked. Use HTTPS only; set `usesCleartextTraffic=false` in the app.

## Dashboard pages (Blade)
- **Screens**: list with online/offline (seen in last 90 s), pair form (enter code + name). **Screen detail**: status, schedules (add/remove), commands (refresh, restart, clear cache), unpair.
- **Media**: upload, list, delete. **Playlists**: create, add/remove items (image duration). Next: drag-reorder, thumbnails.

## Android player design
- **Modules/packages**: `data` (Retrofit API, DataStore for token and manifest), `sync` (WorkManager + downloader), `player` (Media3 ExoPlayer, image slideshow), `ui` (pairing screen, player activity), `system` (boot receiver, kiosk).
- **Flow**: launch -> no token? `register`, show code full-screen, poll `status` -> paired -> `PlayerActivity`.
- **Sync**: a foreground service loop (or expedited WorkManager periodic fallback) calls heartbeat every `poll_seconds`. If `manifest_version` differs, fetch manifest, download missing files to `filesDir/media/<id>` via `.part` + Range resume, verify sha256, then atomically swap the stored manifest. Delete files no longer referenced.
- **Playback**: pick the active schedule *locally* (device clock + manifest timezone, highest priority wins) so it keeps working offline. Build a looping playlist; videos via ExoPlayer from local file, images via `ImageView` with a timer. Re-evaluate every 30 s and at item boundaries.
- **Kiosk**: `RECEIVE_BOOT_COMPLETED` receiver launches the activity, `FLAG_KEEP_SCREEN_ON`, immersive mode, `WAKE_LOCK`. Optional lock-task mode when device-owner.
- **Commands**: `refresh` forces manifest fetch, `clear_cache` wipes media dir, `restart` relaunches the activity.
- **Config**: server base URL entered once on first run (or baked in via BuildConfig). **Updates**: sideload for MVP; self-update later with signature check.

## Build order
1. **Phase 1, backend MVP** (scaffolded here): auth, migrations, media upload, playlists, pair + heartbeat + manifest + download API, dashboard pages.
2. **Phase 2, Android MVP**: pairing screen, heartbeat, manifest sync, downloader, ExoPlayer loop with a single always-on playlist. Test on an emulator against `php artisan serve` (`10.0.2.2:8000`).
3. **Phase 3**: schedules evaluated on device, boot start, kiosk polish, commands, offline test.
4. **Phase 4**: thumbnails and drag-reorder, device groups, screenshots, play logs, roles/teams, S3 storage, FCM for instant refresh, signed self-update, multi-zone layouts and widgets (clock/weather/ticker).

**MVP = phases 1-3.**

## Open choices for you
1. Auth: just you (Breeze, single tenant) or multiple accounts/teams? (Scaffold is multi-account by `user_id` already.)
2. Hosting target (shared PHP host, VPS, Docker)? Affects upload size limits and HTTPS.
3. Do you want me to write the Android project next?
