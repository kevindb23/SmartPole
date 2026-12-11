# Frontend notes: decisions the backend must match

## 1. Broadcast zones form (`broadcasts.zones`, PUT) - RECONCILED WITH BACKEND
The backend validates only `zones[i][]` and the playlist kind identifies loopback vs advertising, so the UI sends BOTH kinds in `zones[i][]` (no `ads[]`). Two pickers per zone (loopback, advertising) both post `zones[i][]`; a hidden `zone_count` is also sent and may be ignored. Order within a zone = loopback ids first, then advertising ids (DOM order).

## 2. Other field names used by forms
- `broadcasts.layout`: `layout` (config key).
- `broadcasts.update`: `name`, `description`, `timezone`, `date_from`, `date_to`, `time_from`, `time_to`, `weekdays[]` (0..6, Mon=0). Empty strings mean null.
- `broadcasts.devices`: `device_ids[]` plus hidden `device_ids_present=1` (so an empty selection still sends a field). Busy devices are disabled in the UI.
- `broadcasts.store`: `name`, `description`, `devices` = all|none.
- `tracks.update`: `name`, `duration_sec`, `interval_min` (advertising only), `resume_after_interrupt` and `mute_other_zones` (hidden 0 then checkbox 1), `date_from`, `date_to`, `time_from`, `time_to`, `weekdays[]`.
- `playlists.update`: always sends `name`, `description` and `mix_tracks` (0/1) on every form, so all three can be required.
- `tracks.reorder`: `ids[]` in new order (normal form POST).
- `files.update`: `name`, `folder_id` (empty = top level). `files.folders.update`: `name` only. `files.folders.store`: `name`, `parent_id` (empty = top level). `files.destroy-many`: `ids[]`, `folder_ids[]`, optional `folder` (current folder, for redirect).
- `files.upload`: multipart `file`, `folder_id` (omitted at top level), XHR with `X-CSRF-TOKEN` and `Accept: application/json`.
- `apps.store` / `apps.update`: `name`, `type`, `config[...]` (only the selected type's fieldset is enabled). Keys per type:
  - scrolling_text: `text`, `speed` (slow|normal|fast), `font_size`, `text_color`, `background_color`
  - clock, compact_clock: `format` (24h|12h), `timezone`, `text_color`, `background_color`, `show_seconds` (0/1), `show_date` (0/1)
  - weather, compact_weather: `city`, `units` (metric|imperial)
  - digital_board: `title`, `lines` (newline separated), `text_color`, `background_color`
- `apps.playlist`: `name`, `duration_sec`. Should create a loopback playlist containing one widget track.
- `devices.update` and `devices.settings.all`: `settings[start_on_boot|auto_restart|legacy_player|restart_network_on_error|max_volume]` (0/1, hidden 0 sent first) and `settings[brightness]` (0..100); `devices.update` also sends `name`.
- `devices.command`: `type`.
- `profile.update`: `name`, `email`, `company`, `timezone`. `profile.password`: `current_password`, `password`, `password_confirmation`. `profile.users.store/update`: `name`, `email`, `password` (optional on update), `permissions[]`.
- `login.attempt`: `email`, `password`, `remember`.

## 3. JSON shapes the JS expects
- `devices.activate` POST JSON `{duid, name}`: any 2xx = accepted; 422 uses `{message, errors}`.
- `devices.activate.check`: `{activated, device_seen}`.
- `devices.poll`: optional `{devices:[{id,online,state,now_playing,download_percent,storage_free_bytes,last_seen_human}]}`; anything else is ignored.
- `files.picker`: as in the contract (`kind` shown as text; duration required in the staging table unless kind is video or audio).

## 4. Variable shapes assumed
- `$allFolders` entries: either `['id'=>, 'name'=>]` or `[id, name]`.
- `$layouts`: `config('signage.layouts')` shape (`key => ['name','zones'=>[[x,y,w,h]...]]`).
- `$zones[i]['rect']` percentages; `loopback`/`advertising` collections of Playlist.
- `$device->broadcast` is a collection (first item used); `$virtualUsers[i]->permissions` list of keys.
