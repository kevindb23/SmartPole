<?php

namespace App\Http\Controllers;

use App\Models\Broadcast;
use App\Models\Device;
use App\Models\DeviceTask;
use App\Models\Playlist;
use App\Services\BroadcastDispatcher;
use App\Services\ManifestBuilder;
use App\Support\MediaEdits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BroadcastController extends Controller
{
    public function __construct(private BroadcastDispatcher $dispatcher)
    {
    }

    public function index(Request $request)
    {
        $cut = now()->subSeconds(Device::ONLINE_WINDOW_SECONDS);
        $broadcasts = Broadcast::where('account_id', $request->user()->accountId())
            ->withCount(['devices', 'devices as devices_online_count' => fn ($q) => $q->where('last_seen_at', '>', $cut)])
            ->orderBy('name')->get();

        return view('broadcasts.index', ['broadcasts' => $broadcasts]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'devices' => ['nullable', Rule::in(['all', 'none'])],
        ]);
        $account = $user->accountId();

        $attached = 0;
        $skipped = 0;
        $broadcast = DB::transaction(function () use ($data, $account, $user, &$attached, &$skipped) {
            $b = Broadcast::create([
                'account_id' => $account,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'timezone' => $user->timezone ?: 'UTC',
            ]);
            if (($data['devices'] ?? 'none') === 'all') {
                $all = Device::where('account_id', $account)->whereNotNull('activated_at')->pluck('id');
                $busy = DB::table('broadcast_device')->whereIn('device_id', $all)->pluck('device_id');
                $free = $all->diff($busy);
                $b->devices()->attach($free->all());
                $attached = $free->count();
                $skipped = $busy->count();
            }

            return $b;
        });

        $msg = 'Broadcast created.';
        if (($data['devices'] ?? 'none') === 'all') {
            $msg .= " {$attached} device(s) attached".($skipped ? ", {$skipped} skipped because they belong to another broadcast" : '').'.';
        }

        return redirect()->route('broadcasts.show', $broadcast)->with('status', $msg);
    }

    public function show(Request $request, int $broadcast)
    {
        $broadcast = $this->find($request, $broadcast);
        $account = $broadcast->account_id;
        $tab = in_array($request->query('tab'), ['status', 'content', 'properties', 'devices', 'history'], true) ? $request->query('tab') : 'status';
        $layouts = config('signage.layouts');
        $layout = $layouts[$broadcast->layout] ?? $layouts['full'];

        $by = $broadcast->zonePlaylists()->get()->groupBy(fn ($p) => $p->pivot->zone);
        $zones = [];
        foreach ($layout['zones'] as $i => $rect) {
            $list = $by->get($i, collect());
            $zones[$i] = [
                'rect' => $rect,
                'loopback' => $list->where('kind', Playlist::LOOPBACK)->values(),
                'advertising' => $list->where('kind', Playlist::ADVERTISING)->values(),
            ];
        }

        $playlists = Playlist::where('account_id', $account)->orderBy('name')->get();
        $broadcast->loadCount(['devices', 'devices as devices_online_count' => fn ($q) => $q->where('last_seen_at', '>', now()->subSeconds(Device::ONLINE_WINDOW_SECONDS))]);
        $broadcast->load('devices');

        return view('broadcasts.show', [
            'broadcast' => $broadcast,
            'tab' => $tab,
            'layouts' => $layouts,
            'zones' => $zones,
            'editor' => $this->editorData($broadcast, $playlists),
            'mediaEditor' => $tab === 'content' ? $this->mediaEditorData($broadcast) : null,
            'screenPresets' => config('signage.screen_presets'),
            'loopbackPlaylists' => $playlists->where('kind', Playlist::LOOPBACK)->values(),
            'advertisingPlaylists' => $playlists->where('kind', Playlist::ADVERTISING)->values(),
            'devices' => Device::where('account_id', $account)->whereNotNull('activated_at')->orderBy('name')->get(),
            'assignedIds' => $broadcast->devices->pluck('id')->all(),
            'busyIds' => DB::table('broadcast_device')->where('broadcast_id', '!=', $broadcast->id)->pluck('device_id')->all(),
            'tasks' => DeviceTask::with('device')->where('broadcast_id', $broadcast->id)->latest('id')->limit(100)->get(),
            'timezones' => \DateTimeZone::listIdentifiers(),
        ]);
    }

    public function update(Request $request, int $broadcast)
    {
        $broadcast = $this->find($request, $broadcast);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'timezone' => ['nullable', Rule::in(\DateTimeZone::listIdentifiers())],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'time_from' => ['nullable', 'date_format:H:i'],
            'time_to' => ['nullable', 'date_format:H:i'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'between:0,6'],
        ]);

        $mask = 127;
        if ($request->exists('weekdays')) {
            $mask = 0;
            foreach (array_unique($data['weekdays'] ?? []) as $d) {
                $mask |= 1 << (int) $d;
            }
            if ($mask === 0) {
                return back()->withErrors(['weekdays' => 'Pick at least one weekday.'])->withInput();
            }
        }

        DB::transaction(function () use ($broadcast, $data, $mask) {
            $broadcast->update([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'timezone' => $data['timezone'] ?? $broadcast->timezone,
                'date_from' => $data['date_from'] ?? null,
                'date_to' => $data['date_to'] ?? null,
                'time_from' => $data['time_from'] ?? null,
                'time_to' => $data['time_to'] ?? null,
                'weekdays' => $mask,
            ]);
            $this->dispatcher->bumpIfPlaying($broadcast);
        });

        return redirect()->route('broadcasts.show', ['broadcast' => $broadcast, 'tab' => 'properties'])->with('status', 'Broadcast saved.');
    }

    public function layout(Request $request, int $broadcast)
    {
        $broadcast = $this->find($request, $broadcast);
        $layouts = config('signage.layouts');
        $data = $request->validate(['layout' => ['required', Rule::in(array_keys($layouts))]]);
        $count = count($layouts[$data['layout']]['zones']);

        DB::transaction(function () use ($broadcast, $data, $count) {
            $broadcast->update(['layout' => $data['layout']]);
            DB::table('broadcast_zone_playlists')->where('broadcast_id', $broadcast->id)->where('zone', '>=', $count)->where('zone', '<', Broadcast::CUSTOM_ZONE_OFFSET)->delete();
            $this->dispatcher->bumpIfPlaying($broadcast);
        });

        return redirect()->route('broadcasts.show', ['broadcast' => $broadcast, 'tab' => 'content'])->with('status', 'Layout changed.');
    }

    public function zones(Request $request, int $broadcast)
    {
        $broadcast = $this->find($request, $broadcast);
        $layouts = config('signage.layouts');
        $count = count(($layouts[$broadcast->layout] ?? $layouts['full'])['zones']);
        $data = $request->validate([
            'zones' => ['nullable', 'array'],
            'zones.*' => ['nullable', 'array'],
            'zones.*.*' => ['integer'],
        ]);
        $zones = $data['zones'] ?? [];
        foreach (array_keys($zones) as $z) {
            if (! is_numeric($z) || (int) $z < 0 || (int) $z >= $count) {
                return back()->with('error', 'Unknown zone.');
            }
        }
        $allIds = collect($zones)->flatten()->unique()->values();
        $valid = Playlist::where('account_id', $broadcast->account_id)->whereIn('id', $allIds)->pluck('id');
        if ($valid->count() !== $allIds->count()) {
            return back()->with('error', 'One or more playlists were not found.');
        }

        DB::transaction(function () use ($broadcast, $zones) {
            DB::table('broadcast_zone_playlists')->where('broadcast_id', $broadcast->id)->where('zone', '<', Broadcast::CUSTOM_ZONE_OFFSET)->delete();
            $rows = [];
            foreach ($zones as $z => $ids) {
                foreach (array_values(array_unique((array) $ids)) as $pos => $pid) {
                    $rows[] = ['broadcast_id' => $broadcast->id, 'zone' => (int) $z, 'playlist_id' => (int) $pid, 'position' => $pos];
                }
            }
            if ($rows) {
                DB::table('broadcast_zone_playlists')->insert($rows);
            }
            $this->dispatcher->bumpIfPlaying($broadcast);
        });

        return redirect()->route('broadcasts.show', ['broadcast' => $broadcast, 'tab' => 'content'])->with('status', 'Content saved.');
    }

    /** Screen size, layout mode, custom zones, content and focus box, saved together by the layout editor (JSON or form). */
    public function screen(Request $request, int $broadcast)
    {
        $broadcast = $this->find($request, $broadcast);
        $presets = config('signage.screen_presets');
        $min = (int) config('signage.screen_min');
        $max = (int) config('signage.screen_max');
        $maxZones = (int) config('signage.max_custom_zones');

        $v = validator($request->all(), [
            'layout_mode' => ['required', Rule::in(['preset', 'custom'])],
            'screen_preset' => ['required', Rule::in(array_merge(array_keys($presets), ['custom']))],
            'screen_width' => ['nullable', 'integer', "between:$min,$max"],
            'screen_height' => ['nullable', 'integer', "between:$min,$max"],
            'orientation' => ['nullable', Rule::in(['landscape', 'portrait'])],
            'preset_rotations' => ['nullable', 'array', 'max:64'],
            'preset_rotations.*' => ['nullable', Rule::in([0, 90, 180, 270])],
            'focus_mode' => ['nullable', Rule::in(['none', 'fit', 'center'])],
            'focus_zone' => ['nullable', 'integer', 'between:0,63'],
            'zones' => ['nullable', 'array', "max:$maxZones"],
            'zones.*.id' => ['required', 'integer', 'between:0,63', 'distinct'],
            'zones.*.name' => ['required', 'string', 'min:1', 'max:40', 'regex:/^[^\x00-\x1f<>]+$/u'],
            'zones.*.x' => ['required', 'numeric', 'between:0,100'],
            'zones.*.y' => ['required', 'numeric', 'between:0,100'],
            'zones.*.w' => ['required', 'numeric', 'between:2,100'],
            'zones.*.h' => ['required', 'numeric', 'between:2,100'],
            'zones.*.z' => ['nullable', 'integer', 'between:0,99'],
            'zones.*.fit' => ['nullable', Rule::in(['contain', 'cover', 'stretch'])],
            'zones.*.rotate' => ['nullable', Rule::in([0, 90, 180, 270])],
            'zones.*.align' => ['nullable', 'array'],
            'zones.*.align.enabled' => ['nullable', 'boolean'],
            'zones.*.align.zoom' => ['nullable', 'numeric', 'between:1,8'],
            'zones.*.align.cx' => ['nullable', 'numeric', 'between:0,100'],
            'zones.*.align.cy' => ['nullable', 'numeric', 'between:0,100'],
            'reference_width' => ['nullable', 'integer', "between:$min,$max"],
            'reference_height' => ['nullable', 'integer', "between:$min,$max"],
            'zones.*.loopback' => ['nullable', 'array'],
            'zones.*.loopback.*' => ['integer'],
            'zones.*.advertising' => ['nullable', 'array'],
            'zones.*.advertising.*' => ['integer'],
        ]);
        $v->after(function ($v) use ($request, $presets) {
            if ($request->input('screen_preset') === 'custom' && (! $request->filled('screen_width') || ! $request->filled('screen_height'))) {
                $v->errors()->add('screen_width', 'Enter a width and a height for a custom screen.');
            }
            foreach ((array) $request->input('zones', []) as $i => $z) {
                if (is_array($z) && isset($z['x'], $z['w'], $z['y'], $z['h']) && is_numeric($z['x']) && is_numeric($z['w']) && is_numeric($z['y']) && is_numeric($z['h'])) {
                    if ((float) $z['x'] + (float) $z['w'] > 100.0001) {
                        $v->errors()->add("zones.$i.w", 'A box must stay inside the screen (x plus width is over 100 percent).');
                    }
                    if ((float) $z['y'] + (float) $z['h'] > 100.0001) {
                        $v->errors()->add("zones.$i.h", 'A box must stay inside the screen (y plus height is over 100 percent).');
                    }
                }
            }
            if ($request->input('layout_mode') === 'custom' && count((array) $request->input('zones', [])) < 1) {
                $v->errors()->add('zones', 'Add at least one box.');
            }
        });
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }
        $d = $v->validated();

        $preset = $d['screen_preset'];
        $w = $preset === 'custom' ? (int) $d['screen_width'] : (int) $presets[$preset]['w'];
        $h = $preset === 'custom' ? (int) $d['screen_height'] : (int) $presets[$preset]['h'];
        $orient = $d['orientation'] ?? ($broadcast->orientation ?: 'landscape');
        // A named orientation always fits the preset. Without one, a portrait broadcast stays tall; a landscape one keeps the size as given.
        if ($preset !== 'custom' && (isset($d['orientation']) || $orient === 'portrait')) {
            [$w, $h] = $this->fitOrientation($w, $h, $orient);
        }
        $mode = $d['layout_mode'];
        // Preset box rotations: only the boxes of this preset layout are kept, each 0, 90, 180 or 270.
        $presetZoneIds = array_keys(config('signage.layouts')[$broadcast->layout]['zones'] ?? config('signage.layouts')['full']['zones']);
        $presetRot = [];
        foreach (($d['preset_rotations'] ?? []) as $zid => $deg) {
            if (in_array((int) $zid, $presetZoneIds, true) && (int) $deg !== 0) {
                $presetRot[(int) $zid] = (int) $deg;
            }
        }
        $zones = [];
        $assign = [];
        foreach (($mode === 'custom' ? ($d['zones'] ?? []) : []) as $z) {
            $zones[] = [
                'id' => (int) $z['id'], 'name' => trim($z['name']),
                'x' => round((float) $z['x'], 3), 'y' => round((float) $z['y'], 3), 'w' => round((float) $z['w'], 3), 'h' => round((float) $z['h'], 3),
                'z' => (int) ($z['z'] ?? 0), 'fit' => $z['fit'] ?? 'contain', 'rotate' => (int) ($z['rotate'] ?? 0),
                'align' => [
                    'enabled' => (bool) ($z['align']['enabled'] ?? false),
                    'zoom' => round((float) ($z['align']['zoom'] ?? 1), 3),
                    'cx' => round((float) ($z['align']['cx'] ?? 50), 3),
                    'cy' => round((float) ($z['align']['cy'] ?? 50), 3),
                ],
            ];
            foreach (['loopback', 'advertising'] as $kind) {
                foreach (array_values(array_unique($z[$kind] ?? [])) as $pid) {
                    $assign[] = [(int) $z['id'], (int) $pid, $kind];
                }
            }
        }
        $ids = collect($assign)->pluck(1)->unique()->values();
        $found = Playlist::where('account_id', $broadcast->account_id)->whereIn('id', $ids)->get()->keyBy('id');
        if ($found->count() !== $ids->count()) {
            return response()->json(['message' => 'One or more playlists were not found.'], 422);
        }
        foreach ($assign as [, $pid, $kind]) {
            if ($found[$pid]->kind !== ($kind === 'advertising' ? Playlist::ADVERTISING : Playlist::LOOPBACK)) {
                return response()->json(['message' => 'A playlist is in the wrong list (loopback or advertising).'], 422);
            }
        }

        $focusMode = $d['focus_mode'] ?? 'none';
        $focusZone = $d['focus_zone'] ?? null;
        $zoneIds = $mode === 'custom'
            ? collect($zones)->pluck('id')->all()
            : array_keys(($layouts = config('signage.layouts'))[$broadcast->layout]['zones'] ?? $layouts['full']['zones']);
        if ($focusMode !== 'none' && ($focusZone === null || ! in_array((int) $focusZone, $zoneIds, true))) {
            return response()->json(['message' => 'The focus box must be one of the boxes of this layout.'], 422);
        }
        if ($focusMode === 'none') {
            $focusZone = null;
        }

        $refW = (int) ($d['reference_width'] ?? ($broadcast->reference_width ?: 1920));
        $refH = (int) ($d['reference_height'] ?? ($broadcast->reference_height ?: 1080));

        DB::transaction(function () use ($broadcast, $mode, $preset, $w, $h, $orient, $zones, $assign, $found, $focusMode, $focusZone, $refW, $refH, $presetRot) {
            $broadcast->update([
                'layout_mode' => $mode, 'screen_preset' => $preset, 'screen_width' => $w, 'screen_height' => $h, 'orientation' => $orient, 'preset_rotations' => $presetRot,
                'focus_mode' => $focusMode, 'focus_zone' => $focusZone,
                'reference_width' => $refW,
                'reference_height' => $refH,
            ] + ($mode === 'custom' ? ['custom_zones' => $zones] : []));
            if ($mode === 'custom') {
                $off = Broadcast::CUSTOM_ZONE_OFFSET;
                DB::table('broadcast_zone_playlists')->where('broadcast_id', $broadcast->id)->where('zone', '>=', $off)->delete();
                $rows = [];
                $pos = [];
                foreach ($assign as [$zid, $pid]) {
                    $pos[$zid] = $pos[$zid] ?? 0;
                    $rows[] = ['broadcast_id' => $broadcast->id, 'zone' => Broadcast::zoneKey($zid, true), 'playlist_id' => $pid, 'position' => $pos[$zid]++];
                }
                if ($rows) {
                    DB::table('broadcast_zone_playlists')->insert($rows);
                }
            }
            $this->dispatcher->bumpIfPlaying($broadcast);
        });

        return response()->json(['saved' => true, 'message' => 'Layout saved.', 'version' => (int) $broadcast->fresh()->version]);
    }

    /**
     * Saves the non-destructive edit list: box audio, and per item mute, volume, fades and clips.
     * Body: {zones: {"<zone key>": {audio: {...}|null, items: {"<track id>": {...}}}}}. Keys are broadcast_zone_playlists.zone values.
     */
    public function mediaEdits(Request $request, int $broadcast)
    {
        $broadcast = $this->find($request, $broadcast);
        $in = $request->input('zones');
        if (! is_array($in) || count($in) > 64) {
            return response()->json(['message' => 'The edit list is not valid.'], 422);
        }

        $custom = $broadcast->layout_mode === 'custom';
        $keys = collect(app(ManifestBuilder::class)->zoneDefs($broadcast))->mapWithKeys(fn ($d) => [(string) Broadcast::zoneKey($d['id'], $custom) => $d['id']]);
        // tracks that can be edited: video and audio files in the playlists of each box
        $tracks = [];
        foreach ($broadcast->zonePlaylists()->with('tracks.file', 'tracks.app')->get() as $p) {
            foreach ($p->tracks as $t) {
                // every track can be removed from a box; only video and audio have more edits
                $kind = $this->mediaItemKind($t);
                if ($kind !== null) {
                    $tracks[(string) $p->pivot->zone][(string) $t->id] = $kind;
                }
            }
        }
        $own = fn (array $ids, string $kind) => \App\Models\MediaFile::where('account_id', $broadcast->account_id)->where('kind', $kind)->whereIn('id', $ids)->pluck('id')->all();

        $out = [];
        $audioIds = [];
        $clipIds = [];
        foreach ($in as $key => $z) {
            if (! $keys->has((string) $key) || ! is_array($z)) {
                continue; // a box that is no longer in the layout
            }
            $row = ['audio' => MediaEdits::audio($z['audio'] ?? null), 'items' => []];
            if ($row['audio']) {
                $audioIds[] = $row['audio']['file_id'];
            }
            foreach (array_slice((array) ($z['items'] ?? []), 0, 300, true) as $tid => $item) {
                if (! isset($tracks[(string) $key][(string) $tid])) {
                    continue; // an item that is no longer in the box
                }
                $e = MediaEdits::item($item);
                if ($e['clips'] && ! collect($e['clips'])->contains(fn ($c) => $c['keep'])) {
                    return response()->json(['message' => 'Keep at least one clip in every edited video.'], 422);
                }
                if ($tracks[(string) $key][(string) $tid] !== 'video') {
                    $e['clips'] = [];
                }
                if (! in_array($tracks[(string) $key][(string) $tid], ['video', 'audio'], true)) {
                    $e = MediaEdits::item(['removed' => $e['removed']]); // pictures, pages and widgets: only removal
                }
                foreach ($e['clips'] as $c) {
                    if ($c['file_id'] !== null) {
                        $clipIds[] = $c['file_id'];
                    }
                }
                if (! MediaEdits::itemIsDefault($e)) {
                    $row['items'][(string) $tid] = $e;
                }
            }
            if ($row['audio'] || $row['items']) {
                $out[(string) $key] = $row;
            }
        }
        if (array_diff($audioIds, $own(array_unique($audioIds), 'audio'))) {
            return response()->json(['message' => 'The audio track must be an audio file from your Files library.'], 422);
        }
        if (array_diff($clipIds, $own(array_unique($clipIds), 'video'))) {
            return response()->json(['message' => 'Clips can only join videos from your Files library.'], 422);
        }

        DB::transaction(function () use ($broadcast, $out) {
            $new = $out ? ['zones' => $out] : null;
            // saving what is already saved must not make playing screens reload
            if (json_encode($new) !== json_encode($broadcast->media_edits)) {
                $broadcast->update(['media_edits' => $new]);
                $this->dispatcher->bumpIfPlaying($broadcast);
            }
        });

        return response()->json(['saved' => true, 'message' => 'Video and audio edits saved.', 'version' => (int) $broadcast->fresh()->version]);
    }

    /** The kind of a track as the editor knows it: video, audio, picture, url or widget. Null when the track has nothing to play. */
    private function mediaItemKind(\App\Models\PlaylistTrack $t): ?string
    {
        if ($t->source === 'file') {
            return $t->file ? ($t->file->kind === 'image' ? 'picture' : $t->file->kind) : null;
        }
        if ($t->source === 'url') {
            return 'url';
        }

        return $t->app ? 'widget' : null;
    }

    /** What the video and audio editor shows: boxes, their video and audio items, the library, and the saved edits. */
    private function mediaEditorData(Broadcast $broadcast): array
    {
        $custom = $broadcast->layout_mode === 'custom';
        $defs = app(ManifestBuilder::class)->zoneDefs($broadcast);
        $by = $broadcast->zonePlaylists()->with('tracks.file', 'tracks.app')->get()->groupBy(fn ($p) => $p->pivot->zone);
        $zones = [];
        foreach ($defs as $d) {
            $key = Broadcast::zoneKey($d['id'], $custom);
            $items = [];
            foreach ($by->get($key, collect()) as $p) {
                foreach ($p->tracks as $t) {
                    $kind = $this->mediaItemKind($t);
                    if ($kind === 'video' || $kind === 'audio') {
                        $items[] = [
                            'id' => $t->id, 'name' => $t->name ?: $t->file->name, 'playlist' => $p->name, 'kind' => $kind,
                            'file_id' => $t->file->id, 'duration' => $t->file->duration_sec ? (float) $t->file->duration_sec : null,
                            'src' => route('files.preview', $t->file->id),
                        ];
                    } elseif ($kind !== null) {
                        $items[] = ['id' => $t->id, 'name' => $t->name ?: ($t->file?->name ?? $t->url ?? $t->app?->name ?? 'Item'), 'playlist' => $p->name, 'kind' => $kind];
                    }
                }
            }
            $zones[] = ['key' => $key, 'name' => $d['name'], 'items' => $items, 'others' => 0];
        }
        $lib = fn (string $kind) => \App\Models\MediaFile::where('account_id', $broadcast->account_id)->where('kind', $kind)->orderBy('name')->limit(300)->get()
            ->map(fn ($f) => ['id' => $f->id, 'name' => $f->name, 'duration' => $f->duration_sec ? (float) $f->duration_sec : null, 'src' => route('files.preview', $f->id)])->values()->all();

        return [
            'zones' => $zones,
            'videos' => $lib('video'),
            'audios' => $lib('audio'),
            'edits' => (object) ($broadcast->media_edits['zones'] ?? []),
            'saveUrl' => route('broadcasts.media-edits', $broadcast),
            'limits' => ['speedMin' => MediaEdits::SPEED_MIN, 'speedMax' => MediaEdits::SPEED_MAX, 'fadeMax' => MediaEdits::FADE_MAX, 'offsetMax' => MediaEdits::OFFSET_MAX, 'maxClips' => MediaEdits::MAX_CLIPS],
        ];
    }

    /** Puts a width and height in the chosen orientation: landscape is wide, portrait is tall. */
    private function fitOrientation(int $w, int $h, string $orientation): array
    {
        $long = max($w, $h);
        $short = min($w, $h);

        return $orientation === 'portrait' ? [$short, $long] : [$long, $short];
    }

    /** Data the layout editor needs: both layout kinds as percentage zones plus the content assigned to each. */
    private function editorData(Broadcast $broadcast, $playlists): array
    {
        $manifest = app(ManifestBuilder::class);
        $by = $broadcast->zonePlaylists()->get()->groupBy(fn ($p) => $p->pivot->zone);
        $custom = [];
        foreach ((array) $broadcast->custom_zones as $z) {
            $rows = $by->get(Broadcast::zoneKey($z['id'], true), collect());
            $custom[] = $z + ['align' => \App\Support\LayoutMath::defaultAlign()] + ['loopback' => $rows->where('kind', Playlist::LOOPBACK)->pluck('id')->values()->all(), 'advertising' => $rows->where('kind', Playlist::ADVERTISING)->pluck('id')->values()->all()];
        }
        $presetZones = [];
        $layouts = config('signage.layouts');
        $layout = $layouts[$broadcast->layout] ?? $layouts['full'];
        foreach ($layout['zones'] as $i => $r) {
            $rows = $by->get($i, collect());
            $presetZones[] = ['id' => $i, 'name' => 'Zone '.($i + 1), 'x' => (float) $r[0], 'y' => (float) $r[1], 'w' => (float) $r[2], 'h' => (float) $r[3], 'z' => 0, 'fit' => 'contain', 'rotate' => (int) ($broadcast->preset_rotations[$i] ?? 0),
                'loopback' => $rows->where('kind', Playlist::LOOPBACK)->pluck('id')->values()->all(), 'advertising' => $rows->where('kind', Playlist::ADVERTISING)->pluck('id')->values()->all()];
        }

        return [
            'mode' => $broadcast->layout_mode,
            'orientation' => $broadcast->orientation ?: 'landscape',
            'preset' => $broadcast->screen_preset,
            'width' => (int) $broadcast->screen_width,
            'height' => (int) $broadcast->screen_height,
            'focusMode' => $broadcast->focus_mode,
            'focusZone' => $broadcast->focus_zone,
            'refW' => (int) ($broadcast->reference_width ?: 1920),
            'refH' => (int) ($broadcast->reference_height ?: 1080),
            'customZones' => $custom,
            'presetRotations' => (object) array_map('intval', (array) $broadcast->preset_rotations),
            'presetZones' => $presetZones,
            'files' => \App\Models\MediaFile::where('account_id', $broadcast->account_id)->whereIn('kind', ['image', 'video'])->orderBy('name')->limit(300)->get()->map(fn ($f) => [
                'id' => $f->id, 'name' => $f->name, 'kind' => $f->kind, 'size' => (int) $f->size, 'src' => route('files.preview', $f->id),
            ])->values()->all(),
            'playlists' => $playlists->load('tracks.file')->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'kind' => $p->kind,
                // first items only, used by the editor's preview aid (never saved)
                'items' => $p->tracks->take(6)->map(fn ($t) => [
                    'name' => $t->name ?: ($t->file?->name ?? 'Item'),
                    'kind' => $t->source === 'file' && $t->file ? ($t->file->kind === 'image' ? 'image' : ($t->file->kind === 'video' ? 'video' : 'other')) : 'other',
                    'src' => $t->source === 'file' && $t->file && in_array($t->file->kind, ['image', 'video'], true) ? route('files.preview', $t->file->id) : null,
                ])->values()->all(),
            ])->values()->all(),
            'maxZones' => (int) config('signage.max_custom_zones'),
            'min' => (int) config('signage.screen_min'),
            'max' => (int) config('signage.screen_max'),
            'screenPresets' => collect(config('signage.screen_presets'))->map(fn ($p, $k) => ['key' => $k, 'label' => $p['label'], 'w' => $p['w'], 'h' => $p['h']])->values()->all(),
            'saveUrl' => route('broadcasts.screen', $broadcast),
        ];
    }

    public function devices(Request $request, int $broadcast)
    {
        $broadcast = $this->find($request, $broadcast);
        $data = $request->validate(['device_ids' => ['nullable', 'array'], 'device_ids.*' => ['integer']]);
        $ids = collect($data['device_ids'] ?? [])->map(fn ($i) => (int) $i)->unique()->values();

        $owned = Device::where('account_id', $broadcast->account_id)->whereNotNull('activated_at')->whereIn('id', $ids)->pluck('id');
        if ($owned->count() !== $ids->count()) {
            return $this->reject($request, 'One or more devices were not found.');
        }
        $busy = DB::table('broadcast_device')->where('broadcast_id', '!=', $broadcast->id)->whereIn('device_id', $ids)->exists();
        if ($busy) {
            return $this->reject($request, 'One or more devices already belong to another broadcast.');
        }

        DB::transaction(function () use ($broadcast, $ids) {
            $before = $broadcast->devices()->pluck('devices.id');
            $broadcast->devices()->sync($ids->all());
            if ($broadcast->isPlaying()) {
                $broadcast->increment('version');
                $broadcast->refresh();
                foreach ($before->diff($ids) as $id) {
                    $this->dispatcher->queue($broadcast, (int) $id, 'stop');
                }
                foreach ($ids as $id) {
                    $this->dispatcher->queue($broadcast, (int) $id, $before->contains($id) ? 'update' : 'play');
                }
            }
        });

        return redirect()->route('broadcasts.show', ['broadcast' => $broadcast, 'tab' => 'devices'])->with('status', 'Devices saved.');
    }

    public function play(Request $request, int $broadcast)
    {
        $broadcast = $this->find($request, $broadcast);
        $n = $this->dispatcher->play($broadcast);

        return back()->with('status', $n ? "Playing on {$n} device(s)." : 'Broadcast is playing, but no devices are attached yet.');
    }

    public function stop(Request $request, int $broadcast)
    {
        $broadcast = $this->find($request, $broadcast);
        $this->dispatcher->stop($broadcast);

        return back()->with('status', 'Broadcast stopped.');
    }

    public function push(Request $request, int $broadcast)
    {
        $broadcast = $this->find($request, $broadcast);
        if (! $broadcast->isPlaying()) {
            return back()->with('error', 'Only a playing broadcast can be updated on its devices.');
        }
        DB::transaction(fn () => $this->dispatcher->bumpIfPlaying($broadcast));

        return back()->with('status', 'Update queued for the devices.');
    }

    public function updateAll(Request $request)
    {
        $n = 0;
        DB::transaction(function () use ($request, &$n) {
            foreach (Broadcast::where('account_id', $request->user()->accountId())->where('status', 'playing')->get() as $b) {
                $this->dispatcher->bumpIfPlaying($b);
                $n++;
            }
        });

        return back()->with($n ? 'status' : 'error', $n ? "Update queued for {$n} playing broadcast(s)." : 'No broadcasts are playing.');
    }

    public function destroy(Request $request, int $broadcast)
    {
        $broadcast = $this->find($request, $broadcast);
        $this->remove([$broadcast]);

        return redirect()->route('broadcasts.index')->with('status', 'Broadcast deleted.');
    }

    public function destroyMany(Request $request)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']]);
        $list = Broadcast::where('account_id', $request->user()->accountId())->whereIn('id', $data['ids'])->get();
        $this->remove($list->all());

        return back()->with('status', $list->count().' broadcast(s) deleted.');
    }

    private function remove(array $broadcasts): void
    {
        DB::transaction(function () use ($broadcasts) {
            foreach ($broadcasts as $b) {
                $this->dispatcher->queueStopBeforeDelete($b);
                // Keep the task history rows (broadcast_name is stored on them).
                DeviceTask::where('broadcast_id', $b->id)->update(['broadcast_id' => null]);
                DB::table('broadcast_device')->where('broadcast_id', $b->id)->delete();
                DB::table('broadcast_zone_playlists')->where('broadcast_id', $b->id)->delete();
                $b->delete();
            }
        });
    }

    private function reject(Request $request, string $msg)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $msg, 'errors' => ['device_ids' => [$msg]]], 422);
        }

        return back()->with('error', $msg);
    }

    private function find(Request $request, int $id): Broadcast
    {
        return Broadcast::where('account_id', $request->user()->accountId())->findOrFail($id);
    }
}
