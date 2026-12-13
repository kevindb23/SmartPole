# Build contract (shared by backend, frontend, QA)

Stack: Laravel 13, Blade, SQLite by default, no Tailwind/Vite/Node. Plain handwritten CSS in `public/css/app.css`, vanilla JS in `public/js/*.js`. No CDN assets. Routes are in `routes/web.php` and `routes/api.php` (DO NOT rename routes; if one must change, tell the lead). Schema is in `database/migrations`, models in `app/Models` (backend may ADD helpers/scopes and fix bugs there, not rename columns).

## Ownership
- Backend: `app/Http/**` (controllers, middleware, requests), `app/Services/**`, `database/seeders`, `docs/DEVICE_API.md`.
- Frontend: `resources/views/**`, `public/css`, `public/js`.
- QA: `tests/**`.
- Lead (me): routes, migrations, models, config, bootstrap.

## Conventions
- Account scoping: every query is scoped by `auth()->user()->accountId()` (`account_id` columns). Sub-users share the owner's data. Cross-account access returns 404 (use scoped lookups, not 403).
- Permissions: middleware alias `perm:<key>` (`RequirePermission`) 403s when `! $user->hasPermission($key)`. Keys in `User::PERMISSIONS`. Views hide buttons the user cannot use via `auth()->user()->hasPermission('x')`.
- Normal forms: classic POST/PUT/DELETE with `@csrf` + `@method`, validated server-side, redirect back with flash `status` (success text) or `error` (failure text); validation errors via `$errors`/`old()`. The layout shows flashes.
- JSON endpoints (fetch from vanilla JS, send `X-CSRF-TOKEN` header from `<meta name=csrf-token>`): `files.upload`, `files.picker`, `devices.activate`, `devices.activate.check`, `devices.poll`. Errors: HTTP 422 `{message, errors}`.
- Layout: `layouts.app` (sidebar + top bar, `@yield('title')`, `@yield('content')`, `@stack('scripts')`), `layouts.guest` for login/register. Sidebar order: Dashboard, Files, Loopback playlists, Advertising playlists, Apps, Devices, Broadcasts; footer: Profile, Sign out.
- Tabs are query-string driven so each is a normal server-rendered page: `?tab=...` (default first tab).
- Dates shown in the account timezone (`auth()->user()->timezone`). Weekdays bitmask: bit0=Mon .. bit6=Sun, 127 = every day. Byte sizes shown human-readable.
- Delete operations that cascade (file used in playlists, playlist used in broadcasts) need a confirm step in the UI (JS `confirm()` on the form is fine) and the controller must do the cascade safely and bump versions of affected playlists/broadcasts.

## Pages: view name, route, view variables (controller must pass exactly these)
| View | Route | Variables |
|---|---|---|
| `auth.login`, `auth.register` | login, register | none (register fields: name, email, company, password, password_confirmation) |
| `dashboard` | dashboard | `$counts` array: devices_total, devices_online, devices_playing, broadcasts_total, broadcasts_playing, broadcasts_attention (playing with offline/errored devices or no devices), disk_total, disk_used, disk_free (bytes); `$activeBroadcasts` collection of Broadcast (playing) with `devices_count`, `devices_online_count` |
| `profile.show` | profile | `$tab` (general\|profile\|users), `$user`, `$account`, `$usage` [files_bytes, files_count, devices_count], `$virtualUsers` (collection, owner only), `$permissions` (User::PERMISSIONS), `$timezones` (list). Sub-users see general+profile tabs only (no users tab). |
| `files.index` | files.index (`?folder=<id>&q=<search>`) | `$folder` (current or null), `$breadcrumbs` (collection of Folder root to current), `$folders` (children, with `files_count`), `$files` (MediaFile each with `playlists_used` int via withCount tracks, and `devices_count` int = distinct online/assigned devices of broadcasts using it), `$q`, `$usage` [used, quota], `$allowed` (config extensions), `$allFolders` (flat list [id,name path] for the move dialog) |
| `playlists.index` | playlists.index | `$kind`, `$playlists` (withCount tracks, plus `broadcasts_count`) |
| `playlists.show` | playlists.show (`?tab=info\|content\|properties`) | `$playlist` (with tracks.file, tracks.app), `$tab`, `$broadcasts` (using it) |
| `tracks.create` | tracks.create | `$playlist`, `$apps` (account WidgetApps), `$urlTypes` [video,audio,picture,web,youtube]. Staging happens in JS (see below) |
| `apps.index` | apps.index | `$apps` (withCount tracks), `$types` (WidgetApp::TYPES) |
| `apps.show` | apps.show | `$app`, `$types` |
| `devices.index` | devices.index (`?tab=devices\|settings`) | `$devices` (with `broadcast` relation first item, tasks count), `$tab`, `$defaults` (Device::DEFAULT_SETTINGS), `$deviceLimit`, `$deviceCount` |
| `devices.show` | devices.show (`?tab=device\|tasks\|manage`) | `$device`, `$broadcast` (or null), `$tab`, `$tasks` (latest 50 DeviceTask), `$commands` (latest 50 DeviceCommand), `$commandTypes` (DeviceCommand::TYPES), `$defaults` |
| `broadcasts.index` | broadcasts.index | `$broadcasts` (withCount devices; `devices_online_count`) |
| `broadcasts.show` | broadcasts.show (`?tab=status\|content\|properties\|devices\|history`) | `$broadcast`, `$tab`, `$layouts` (config), `$zones` (array index => ['rect'=>[x,y,w,h], 'loopback'=>Collection<Playlist>, 'advertising'=>Collection<Playlist>]), `$loopbackPlaylists`, `$advertisingPlaylists` (all account playlists for pickers), `$devices` (all account activated devices), `$assignedIds` (device ids in this broadcast), `$busyIds` (assigned to OTHER broadcasts), `$tasks` (latest 100 DeviceTask for this broadcast, with device), `$timezones` |

## Add track staging (tracks.create)
Page is `Add tracks` with a source dropdown: cloud drive / external source / widget. Everything stays in a JS staging table until the user presses **Add to end** or **Add to top** (nothing saved before). **Cancel** returns to playlists.show. Cloud drive source opens a modal listing `files.picker` JSON (`GET ?folder=<id>` -> `{folder, breadcrumbs, folders:[{id,name}], files:[{id,name,kind,size,duration_sec}]}`) with folders navigable and tick boxes; Select adds rows. External source: name, URL, type (video/audio/picture/web/youtube). Widget: pick from `$apps`. Commit = POST `tracks.store` with `position` (end|top) and `items[i][source|file_id|app_id|name|url|url_type|duration_sec]`. Duration is required (seconds) for picture/web/youtube/widget items; videos/audio use file duration.

## Track properties (tracks.update; shown in a "Properties" dialog per track on the content tab)
`resume_after_interrupt`, `mute_other_zones` (checkbox), `interval_min` (advertising playlists only), `date_from`, `date_to`, `time_from`, `time_to`, `weekdays[]` (array of 0..6 -> bitmask), `duration_sec`, `name`.

## Broadcast / device behaviour (backend must implement)
- Creating a broadcast with `devices=all` attaches all activated devices of the account that are not already in another broadcast (skip busy ones, report count in flash).
- A device is in at most one broadcast (`broadcast_device.device_id` unique). `broadcasts.devices` rejects (422/flash error) devices that belong to another broadcast.
- `play`: status=playing, version++, a `DeviceTask(action=play, status=queued)` per attached device; `stop`: status=stopped, task `stop` per device; `push` (Update on devices): version++, task `update` per device if playing. Editing content/layout/zones/schedule/devices/playlists of a PLAYING broadcast bumps `version` and queues `update` tasks automatically. Removing a device from a playing broadcast queues a `stop` task for it. Deleting a playing broadcast queues `stop` tasks first (task rows keep `broadcast_name`). Deleting a playlist removes it from broadcast zones (broadcast keeps existing); the UI warns about the broadcasts that use it.
- `updateAll` (list page): push every playing broadcast.
- Devices must always have status for the dashboard: device `state` is device-reported; dashboard counts "playing" devices from `state=playing` and online.
- Device deactivate (`devices.destroy`): delete the row (cascade removes from broadcasts, queues nothing); the device's token then 401s and it re-registers.
- Device limit: `users.device_limit` of the owner caps activated devices. Storage quota: `users.quota_bytes` of the owner caps total file size; upload over quota -> 422.
- Activation: `devices.activate` POST `{duid, name}`: code must match an UNACTIVATED device with unexpired `duid_expires_at`; sets account_id, name, activated_at, default settings, clears expiry; throttle + generic error message "Code not found or expired" (no distinction). `devices.activate.check?duid=` returns `{activated: bool, device_seen: bool}`: `device_seen` is true once the device has called `/api/device/status` after activation (set a `last_seen_at` bump there).
- File upload (`files.upload`): multipart `file` (+ optional `folder_id`), validated by extension AND detected MIME (mp4/avi, mp3/wav, jpg/jpeg/png/gif, zip with `index.html` at its root), max `config('signage.max_upload_kb')`. Stored under disk `media` as `<account_id>/<uuid>` with no extension. Compute sha256, size, kind, duration when possible (image -> null; best effort for others, e.g. parse mp4 `mvhd`; null if unknown). Returns JSON of the file. Original name is sanitised for display only.
- Zip (web) files: stored as-is; the player downloads and unpacks. The server must never extract or serve zip contents itself.
- Folders: nested, rename; deleting a folder deletes its files (and cascades to tracks), all inside a transaction, and removes disk files.

## Device API (`/api/device/*`), details in `docs/DEVICE_API.md` (backend writes it)
- `POST register` -> `{duid, token, expires_at, poll_seconds}`; body optional `{app_version, android_version}`. Token is random 40 chars shown once, only sha256 stored. Unique 6-digit duid, expires after `pair_code_ttl_minutes` if never activated.
- Bearer `Authorization: Bearer <token>` on the rest; middleware alias `device` loads `$request->attributes->get('device')`. Wrong/missing token 401 JSON.
- `GET status` -> `{activated, expired, duid, name, poll_seconds}`. If not activated and expired, server rotates the duid and expiry itself and returns the new one (device keeps its token).
- `POST heartbeat` body: `{app_version, android_version, state, download_percent, now_playing, storage_free_bytes, applied_version, ip?, settings_applied?}` -> `{manifest_version, poll_seconds, settings, tasks:[{id,action,version}], commands:[{id,type}]}`; marks tasks `sent` and commands `sent`. Only for activated devices (409 `not_activated` otherwise).
- `GET manifest` -> `{version, action:'play'|'stop', broadcast:{id,name,layout,zones:[{index,rect:[x,y,w,h],loopback:[playlist],advertising:[playlist]}],schedule:{date_from,date_to,time_from,time_to,weekdays,timezone}}, files:[{uuid,size,sha256,url}]}` where playlist = `{id,name,mix,tracks:[{id,source,name,type,uuid|url|widget,duration,resume,mute_others,interval_min,date_from,date_to,time_from,time_to,weekdays}]}`; widgets inline `{type,config}`. `version` = sha256 of the canonical JSON content. When no broadcast is playing for that device: `action:'stop'`, `broadcast:null`, `files:[]`.
- Custom layouts: `broadcast` also has `layout_mode`, `screen:{width,height}`, `focus:{zone,mode}` and per zone `name,x,y,w,h,z,fit` (percent of the design screen; same as `rect`). Custom zone ids are stored in `broadcast_zone_playlists.zone` as id + 100 (`Broadcast::CUSTOM_ZONE_OFFSET`), so preset content is never lost when switching. Manual alignment: zone `align` {enabled, zoom 1..8, cx 0..100, cy 0..100} is stored in `custom_zones` JSON and sent in the manifest; broadcasts also store `reference_width/height` (editor preview only). Editor save: `PUT /broadcasts/{id}/screen` (JSON: layout_mode, screen_preset, screen_width/height 160..7680, focus_mode/focus_zone, zones[{id,name,x,y,w>=2,h>=2,z,fit,loopback[],advertising[]}], max 12). Details in docs/DEVICE_API.md and docs/PLAYER_CUSTOM_LAYOUTS.md.
- `GET media/{uuid}` -> bytes, supports `Range` (206) and `If-Range`/ETag; only files referenced by the device's currently playing broadcast manifest. 404 otherwise. Never cache publicly, `Content-Disposition` not needed, `X-Content-Type-Options: nosniff`.
- `POST commands/{id}/ack` `{status: successful|failed, result?}` (+ optional multipart `file` for screenshot/log, stored privately, size-limited). `POST tasks/{id}/ack` `{status: successful|failed, message?}`.
- Rate limiters `device-register` and `device-api` must be defined in `AppServiceProvider` (register: 10/min per IP; api: 240/min per device token/IP).
