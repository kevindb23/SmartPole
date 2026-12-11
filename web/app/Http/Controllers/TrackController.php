<?php

namespace App\Http\Controllers;

use App\Models\MediaFile;
use App\Models\Playlist;
use App\Models\PlaylistTrack;
use App\Models\WidgetApp;
use App\Services\BroadcastDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TrackController extends Controller
{
    public const URL_TYPES = ['video', 'audio', 'picture', 'web', 'youtube'];

    public function __construct(private BroadcastDispatcher $dispatcher)
    {
    }

    public function create(Request $request, int $playlist)
    {
        $playlist = $this->find($request, $playlist);

        return view('tracks.create', [
            'playlist' => $playlist,
            'apps' => WidgetApp::where('account_id', $playlist->account_id)->orderBy('name')->get(),
            'urlTypes' => self::URL_TYPES,
        ]);
    }

    public function store(Request $request, int $playlist)
    {
        $playlist = $this->find($request, $playlist);
        $account = $playlist->account_id;

        $data = $request->validate([
            'position' => ['required', Rule::in(['end', 'top'])],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.source' => ['required', Rule::in(['file', 'url', 'widget'])],
            'items.*.file_id' => ['nullable', 'integer'],
            'items.*.app_id' => ['nullable', 'integer'],
            'items.*.name' => ['nullable', 'string', 'max:190'],
            'items.*.url' => ['nullable', 'string', 'max:2048'],
            'items.*.url_type' => ['nullable', Rule::in(self::URL_TYPES)],
            'items.*.duration_sec' => ['nullable', 'integer', 'min:1', 'max:86400'],
        ]);

        $files = MediaFile::where('account_id', $account)->whereIn('id', collect($data['items'])->pluck('file_id')->filter())->get()->keyBy('id');
        $apps = WidgetApp::where('account_id', $account)->whereIn('id', collect($data['items'])->pluck('app_id')->filter())->get()->keyBy('id');

        $rows = [];
        $errors = [];
        foreach (array_values($data['items']) as $i => $it) {
            $label = 'items.'.$i;
            $dur = isset($it['duration_sec']) ? (int) $it['duration_sec'] : null;
            if ($it['source'] === 'file') {
                $f = $files[(int) ($it['file_id'] ?? 0)] ?? null;
                if (! $f) {
                    $errors[$label.'.file_id'] = 'Selected file was not found.';
                    continue;
                }
                if (in_array($f->kind, ['image', 'web'], true) && ! $dur) {
                    $errors[$label.'.duration_sec'] = 'Duration is required for "'.$f->name.'".';
                    continue;
                }
                $rows[] = ['source' => 'file', 'file_id' => $f->id, 'name' => $f->name, 'duration_sec' => in_array($f->kind, ['image', 'web'], true) ? $dur : ($dur ?: null)];
            } elseif ($it['source'] === 'url') {
                $url = (string) ($it['url'] ?? '');
                $type = $it['url_type'] ?? null;
                if (! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $url)) {
                    $errors[$label.'.url'] = 'Enter a valid http(s) URL.';
                    continue;
                }
                if (! $type) {
                    $errors[$label.'.url_type'] = 'Choose a type.';
                    continue;
                }
                if (in_array($type, ['picture', 'web', 'youtube'], true) && ! $dur) {
                    $errors[$label.'.duration_sec'] = 'Duration is required for '.$type.' items.';
                    continue;
                }
                $rows[] = ['source' => 'url', 'url' => $url, 'url_type' => $type, 'name' => trim((string) ($it['name'] ?? '')) ?: $url, 'duration_sec' => $dur];
            } else {
                $a = $apps[(int) ($it['app_id'] ?? 0)] ?? null;
                if (! $a) {
                    $errors[$label.'.app_id'] = 'Selected app was not found.';
                    continue;
                }
                if (! $dur) {
                    $errors[$label.'.duration_sec'] = 'Duration is required for widgets.';
                    continue;
                }
                $rows[] = ['source' => 'widget', 'app_id' => $a->id, 'name' => trim((string) ($it['name'] ?? '')) ?: $a->name, 'duration_sec' => $dur];
            }
        }
        if ($errors) {
            return back()->withErrors($errors)->withInput();
        }

        DB::transaction(function () use ($playlist, $rows, $data) {
            $n = count($rows);
            if ($data['position'] === 'top') {
                $playlist->tracks()->getQuery()->reorder()->increment('position', $n);
                $start = 0;
            } else {
                $start = (int) $playlist->tracks()->getQuery()->reorder()->max('position') + 1;
                if (! $playlist->tracks()->exists()) {
                    $start = 0;
                }
            }
            foreach ($rows as $k => $row) {
                $playlist->tracks()->create($row + ['position' => $start + $k, 'weekdays' => 127]);
            }
            $this->dispatcher->playlistChanged($playlist);
        });

        return redirect()->route('playlists.show', ['playlist' => $playlist, 'tab' => 'content'])
            ->with('status', count($rows).' track(s) added.');
    }

    public function update(Request $request, int $playlist, int $track)
    {
        $playlist = $this->find($request, $playlist);
        $track = $playlist->tracks()->getQuery()->reorder()->findOrFail($track);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:190'],
            'duration_sec' => ['nullable', 'integer', 'min:1', 'max:86400'],
            'interval_min' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'time_from' => ['nullable', 'date_format:H:i'],
            'time_to' => ['nullable', 'date_format:H:i'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'between:0,6'],
        ]);

        // Pictures, web pages, YouTube and widgets must keep a duration.
        $needsDuration = $track->source === 'widget'
            || ($track->source === 'url' && in_array($track->url_type, ['picture', 'web', 'youtube'], true))
            || ($track->source === 'file' && in_array($track->file?->kind, ['image', 'web'], true));
        if ($needsDuration && array_key_exists('duration_sec', $data) && empty($data['duration_sec'])) {
            return back()->withErrors(['duration_sec' => 'Duration is required for this track.'])->withInput();
        }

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

        $values = [
            'resume_after_interrupt' => $request->boolean('resume_after_interrupt'),
            'mute_other_zones' => $request->boolean('mute_other_zones'),
            'date_from' => $data['date_from'] ?? null,
            'date_to' => $data['date_to'] ?? null,
            'time_from' => $data['time_from'] ?? null,
            'time_to' => $data['time_to'] ?? null,
            'weekdays' => $mask,
        ];
        if (isset($data['name'])) {
            $values['name'] = $data['name'];
        }
        if ($request->exists('duration_sec')) {
            $values['duration_sec'] = $data['duration_sec'] ?? null;
        }
        if ($playlist->kind === Playlist::ADVERTISING && $request->exists('interval_min')) {
            $values['interval_min'] = $data['interval_min'] ?? null;
        }

        DB::transaction(function () use ($track, $values, $playlist) {
            $track->update($values);
            $this->dispatcher->playlistChanged($playlist);
        });

        return redirect()->route('playlists.show', ['playlist' => $playlist, 'tab' => 'content'])->with('status', 'Track saved.');
    }

    public function destroyMany(Request $request, int $playlist)
    {
        $playlist = $this->find($request, $playlist);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']]);
        $n = 0;
        DB::transaction(function () use ($playlist, $data, &$n) {
            $n = PlaylistTrack::where('playlist_id', $playlist->id)->whereIn('id', $data['ids'])->delete();
            $this->resequence($playlist);
            if ($n) {
                $this->dispatcher->playlistChanged($playlist);
            }
        });

        return redirect()->route('playlists.show', ['playlist' => $playlist, 'tab' => 'content'])->with('status', $n.' track(s) removed.');
    }

    public function reorder(Request $request, int $playlist)
    {
        $playlist = $this->find($request, $playlist);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']]);

        DB::transaction(function () use ($playlist, $data) {
            $own = PlaylistTrack::where('playlist_id', $playlist->id)->pluck('id')->all();
            $ordered = array_values(array_unique(array_intersect($data['ids'], $own)));
            $rest = array_values(array_diff($playlist->tracks()->getQuery()->pluck('id')->all(), $ordered));
            foreach (array_merge($ordered, $rest) as $pos => $id) {
                PlaylistTrack::where('id', $id)->update(['position' => $pos]);
            }
            $this->dispatcher->playlistChanged($playlist);
        });

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->route('playlists.show', ['playlist' => $playlist, 'tab' => 'content'])->with('status', 'Order saved.');
    }

    private function resequence(Playlist $playlist): void
    {
        foreach ($playlist->tracks()->getQuery()->pluck('id') as $pos => $id) {
            PlaylistTrack::where('id', $id)->update(['position' => $pos]);
        }
    }

    private function find(Request $request, int $id): Playlist
    {
        return Playlist::where('account_id', $request->user()->accountId())->findOrFail($id);
    }
}
