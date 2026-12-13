# Player contract: video and audio edits

Message for the Android player thread. The web app (the release after 1.3.4) lets a user edit the videos and add audio per box in the broadcast editor, Content tab, panel "Video and audio". The edits are **non-destructive**: the original files are never changed. The server only adds optional fields to the device manifest. Players that do not know them play the items as before.

Everything here is optional. If a field is missing, use the default. Unknown fields must be ignored.

## 1. Where the fields are

`GET /api/device/manifest` (same manifest as before). Two places:

| Place | Field | Type | Default when missing |
|---|---|---|---|
| `broadcast.zones[i]` | `audio` | object | the box has no extra audio track |
| `broadcast.zones[i].loopback[].tracks[]` and `advertising[]` | `muted`, `volume`, `fadeIn`, `fadeOut`, `clips`, `editedDuration` | see below | no edit |

Only items of type `video` can have `clips`. Items of type `video` and audio files can have `muted`, `volume`, `fadeIn`, `fadeOut`. Pictures, urls and widgets never get any of them. An item without edits has none of these keys, so the manifest and its `version` hash of an unedited broadcast are unchanged by this feature.

### 1.1 Item fields

```json
{ "id": 7, "type": "video", "uuid": "…", "duration": 10,
  "muted": true, "volume": 40, "fadeIn": 1.5, "fadeOut": 2,
  "clips": [ {"start": 0, "end": 4, "speed": 1}, {"start": 4, "end": 8, "speed": 2, "uuid": "…other video…"} ],
  "editedDuration": 6 }
```

- `muted` (bool, only present when true): play without sound.
- `volume` (int 0 to 100, only present when not 100): item volume, 100 is the file's own level. Linear: gain = volume / 100.
- `fadeIn`, `fadeOut` (seconds, 0.01 to 30, only present when above 0): fade of **picture and sound** at the start and end of the **edited** item (see 3).
- `clips` (list, only present for an edited video): the kept clips in play order. A clip is `start` and `end` in seconds of its source file, `speed` (0.25 to 4, 1 is normal) and an optional `uuid`. Without `uuid` the clip is part of the item's own file (`uuid` of the item). With `uuid` the clip is cut from another video of the same account. Its file is in the manifest `files` list like any other file, so the existing download and cache logic applies.
- `editedDuration` (seconds, present with `clips`): the length of the item as played, the sum over clips of `(end - start) / speed`. `duration` is unchanged and still describes the original file.

Rules the server guarantees: `0 <= start`, `end - start >= 0.1`, at least one clip, at most 60 clips. `end` may be larger than the real file length (the editor does not know the length of every file). Clamp it to the real length. A clip that ends up shorter than 0.1 s after clamping is skipped. If no clip is left, play the whole file as before.

### 1.2 Box audio (`zones[i].audio`)

```json
"audio": { "uuid": "…", "url": "https://…/api/device/media/<uuid>", "offset": 2.5, "volume": 60, "loop": true, "muteVideo": true }
```

One extra audio track per box, from the files library (mp3, m4a or wav). It is also in `files`, so it is downloaded like other media.

- `offset` (seconds, default 0): the track starts this long after the broadcast starts on the device. It is applied once, not on every restart of a playlist cycle. With `loop` false the track then plays once and stays silent.
- `volume` (0 to 100): linear gain.
- `loop` (bool): when the track ends, start it again from its beginning, until the broadcast stops.
- `muteVideo` (bool): when true, the **video items of this box play without their own sound** (as if `muted`). Pictures are not affected. The box audio is independent of the playlist items. It keeps playing while the items change.
- Interaction with the existing `mute_others` flag on an item: `mute_others` still silences the other boxes (and their box audio) while that item plays.
- The box audio follows the same advertising interrupt rules as the box: while an advertising item interrupts the box, pause the box audio and resume it at the same position afterwards.

## 2. How to play the clips

For an item with `clips`, play the clips one after the other as a single item:

1. For each clip in order: open the clip's file (own file, or the file with the clip's `uuid`), seek to `start`, play at `speed`, stop when the source position reaches `end`.
2. Go straight to the next clip. A short gap (one frame to 100 ms) between clips is acceptable, do not show a black frame if it can be avoided.
3. When the last clip ends, the item is finished. Items in a loopback list then continue with the next item, as usual.

Speed: play audio and video at `speed` (pitch kept, `preservesPitch`). Below 0.5 or above 2 audio quality depends on the device. If the player cannot change the speed, play the clip at 1x for its whole source range (it will take longer) and log it. Do not skip it.

Android hint: `ExoPlayer` with a `ConcatenatingMediaSource2` or a playlist of `MediaItem` with `ClippingConfiguration(startPositionMs, endPositionMs)` and `PlaybackParameters(speed)` per item gives exactly this.

## 3. Fades

`fadeIn` and `fadeOut` work on the **edited item timeline**, a time `p` in seconds from the start of the item as played, `0 <= p <= L`, where `L` is `editedDuration` (or the real duration when there are no clips). The gain `g(p)` is linear:

```
g = 1
if fadeIn  > 0 and p < fadeIn:      g = min(g, p / fadeIn)
if fadeOut > 0 and p > L - fadeOut: g = min(g, (L - p) / fadeOut)
g = clamp(g, 0, 1)
```

- Sound: the item's volume is `volume / 100 * g`.
- Picture: draw the video with opacity `g` over the box background (the box's empty colour). A fade in therefore goes from the background to the picture, a fade out back to it.
- With clips the fade is over the whole edited item, not per clip.
- If `fadeIn + fadeOut > L`, apply both. The formula handles it (the lower value wins).
- A muted item still fades the picture.

## 4. Order of precedence for sound

1. `muted` true: silence, whatever `volume` is.
2. Box audio `muteVideo` true: silence for the box's video items.
3. Otherwise `volume / 100 * g`.

Box audio itself: `audio.volume / 100`, it is not affected by item fades.

## 5. Test vectors

Same numbers as `tests/js/clip-math.test.cjs` and `tests/Feature/MediaEditsTest.php`.

| Clips (start, end, speed) | editedDuration |
|---|---|
| (0, 4, 1) and (4, 8, 2) | 6 |
| (0, 3, 1) and other video (5, 9, 0.5) | 11 |
| (0, 1, 0.01) | 4 (speed raised to 0.25) |

Timeline position to source position, clips (0, 4, 1) and (4, 8, 2): position 1 is source 1 of clip 1. Position 4 is source 4 of clip 2. Position 5 is source 6 of clip 2 (one second at double speed is two source seconds). Position 6 is the end.

Fade gain with `L = 10`, `fadeIn = 2`, `fadeOut = 2`: `p = 0 -> 0`, `p = 1 -> 0.5`, `p = 5 -> 1`, `p = 9 -> 0.5`, `p = 10 -> 0`.

## 6. Unclear or open points for the player thread

- Joined clips from a second video need that file downloaded before the item can start. Treat a missing file like a missing item file (skip the item, as today).
- `editedDuration` is rounded to milliseconds, it can differ from the real playback length by a few frames. Use the real end of the last clip to finish the item.
- Seeking in `avi` is imprecise on some devices. The editor accepts mp4 and avi, clips on avi are best effort.
- The editor stores edits per box and per playlist item **in the broadcast**, not in the playlist, so the same playlist can play differently in two broadcasts.

## 7. Server side, for reference

- Table column `broadcasts.media_edits` (json). Endpoint `PUT /broadcasts/{id}/media-edits` (permission `broadcasts.manage`), body `{"zones": {"<zone key>": {"audio": {...}|null, "items": {"<track id>": {...}}}}}`. The zone key is the value used in `broadcast_zone_playlists.zone` (box id, plus 100 for custom layouts).
- `App\Support\MediaEdits` cleans and clamps; `App\Services\ManifestBuilder` writes the manifest fields; `public/js/clip-math.js` is the editor's twin of the maths.
- Saving bumps the broadcast version when it is playing, so devices pick the edits up like any other change.

## Removed items

In the editor any item of a box (video, audio, picture, web page, widget) can be removed from one box of one broadcast (and restored). The playlist is not changed and other boxes and broadcasts are not affected. It is stored as `"removed": true` on the item edit in `media_edits`; for videos and audio the other edits of the item are kept so Restore brings them back.

**Players need no change.** The manifest builder leaves a removed item out of that box's playlist, so it simply does not appear in `tracks`. A box whose items are all removed gets an empty (or shorter) track list, exactly like an empty playlist. A broadcast with nothing removed has an identical manifest and version hash.
