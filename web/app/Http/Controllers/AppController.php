<?php

namespace App\Http\Controllers;

use App\Models\Playlist;
use App\Models\WidgetApp;
use App\Services\BroadcastDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Widget apps. Form fields: name, type, and config[...] per type:
 *  scrolling_text:  text, speed(slow|normal|fast), font_size(8-400), text_color, background_color
 *  clock, compact_clock: format(12h|24h), timezone (IANA, optional), show_seconds, show_date, text_color, background_color
 *  weather, compact_weather: city, units(metric|imperial), text_color, background_color
 *  digital_board:   title, lines (one entry per line), text_color, background_color
 */
class AppController extends Controller
{
    public function __construct(private BroadcastDispatcher $dispatcher)
    {
    }

    public function index(Request $request)
    {
        return view('apps.index', [
            'apps' => WidgetApp::where('account_id', $request->user()->accountId())->withCount('tracks')->orderBy('name')->get(),
            'types' => WidgetApp::TYPES,
        ]);
    }

    public function show(Request $request, int $app)
    {
        return view('apps.show', ['app' => $this->find($request, $app), 'types' => WidgetApp::TYPES]);
    }

    public function store(Request $request)
    {
        $base = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(array_keys(WidgetApp::TYPES))],
        ]);
        $config = $this->config($request, $base['type']);
        $app = WidgetApp::create([
            'account_id' => $request->user()->accountId(),
            'name' => $base['name'],
            'type' => $base['type'],
            'config' => $config,
        ]);

        return redirect()->route('apps.show', $app)->with('status', 'App created.');
    }

    public function update(Request $request, int $app)
    {
        $app = $this->find($request, $app);
        $base = $request->validate(['name' => ['required', 'string', 'max:120']]);
        // Type is fixed after creation.
        $config = $this->config($request, $app->type);

        DB::transaction(function () use ($app, $base, $config) {
            $app->update(['name' => $base['name'], 'config' => $config]);
            $playlists = Playlist::whereIn('id', $app->tracks()->pluck('playlist_id')->unique())->get();
            foreach ($playlists as $p) {
                $this->dispatcher->playlistChanged($p);
            }
        });

        return redirect()->route('apps.show', $app)->with('status', 'App saved.');
    }

    public function destroy(Request $request, int $app)
    {
        $app = $this->find($request, $app);
        DB::transaction(function () use ($app) {
            $pids = $app->tracks()->pluck('playlist_id')->unique()->all();
            $app->tracks()->delete();
            $app->delete();
            foreach (Playlist::whereIn('id', $pids)->get() as $p) {
                $this->dispatcher->playlistChanged($p);
            }
        });

        return redirect()->route('apps.index')->with('status', 'App deleted.');
    }

    public function createPlaylist(Request $request, int $app)
    {
        $app = $this->find($request, $app);
        $data = $request->validate(['duration_sec' => ['nullable', 'integer', 'min:1', 'max:86400']]);

        $playlist = DB::transaction(function () use ($app, $data, $request) {
            $playlist = Playlist::create([
                'account_id' => $request->user()->accountId(),
                'kind' => Playlist::LOOPBACK,
                'name' => $app->name,
                'description' => 'Created from app: '.$app->name,
            ]);
            $playlist->tracks()->create([
                'source' => 'widget', 'app_id' => $app->id, 'name' => $app->name,
                'duration_sec' => $data['duration_sec'] ?? 30, 'position' => 0, 'weekdays' => 127,
            ]);

            return $playlist;
        });

        return redirect()->route('playlists.show', ['playlist' => $playlist, 'tab' => 'content'])->with('status', 'Playlist created from app.');
    }

    private function find(Request $request, int $id): WidgetApp
    {
        return WidgetApp::where('account_id', $request->user()->accountId())->findOrFail($id);
    }

    private function config(Request $request, string $type): array
    {
        $hex = ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'];
        $colors = ['text_color' => $hex, 'background_color' => $hex];
        $fmt = ['nullable', Rule::in(['12h', '24h'])];
        $tz = ['nullable', Rule::in(\DateTimeZone::listIdentifiers())];
        $rules = match ($type) {
            'scrolling_text' => [
                'text' => ['required', 'string', 'max:1000'],
                'speed' => ['nullable', Rule::in(['slow', 'normal', 'fast'])],
                'font_size' => ['nullable', 'integer', 'between:8,400'],
            ] + $colors,
            'clock' => ['format' => $fmt, 'timezone' => $tz, 'show_seconds' => ['nullable', 'boolean'], 'show_date' => ['nullable', 'boolean']] + $colors,
            'compact_clock' => ['format' => $fmt, 'timezone' => $tz, 'show_seconds' => ['nullable', 'boolean'], 'show_date' => ['nullable', 'boolean']] + $colors,
            'weather', 'compact_weather' => [
                'city' => ['required', 'string', 'max:120'],
                'units' => ['nullable', Rule::in(['metric', 'imperial'])],
            ] + $colors,
            'digital_board' => [
                'title' => ['nullable', 'string', 'max:190'],
                'lines' => ['required', 'string', 'max:4000'],
            ] + $colors,
        };

        // Accept 24/12 as well as 24h/12h for the clock format.
        $input = $request->input('config', []);
        if (is_array($input) && isset($input['format']) && in_array($input['format'], ['12', '24'], true)) {
            $input['format'] .= 'h';
        }
        $prefixed = [];
        foreach ($rules as $k => $r) {
            $prefixed['config.'.$k] = $r;
        }
        $validated = validator(['config' => is_array($input) ? $input : []], $prefixed)->validate()['config'] ?? [];

        $out = [];
        foreach (array_keys($rules) as $k) {
            $out[$k] = $validated[$k] ?? null;
        }
        foreach (['show_seconds', 'show_date'] as $b) {
            if (array_key_exists($b, $rules)) {
                $out[$b] = filter_var($validated[$b] ?? false, FILTER_VALIDATE_BOOLEAN);
            }
        }
        $defaults = ['speed' => 'normal', 'font_size' => 48, 'format' => '24h', 'units' => 'metric',
            'text_color' => '#ffffff', 'background_color' => '#000000'];
        foreach ($defaults as $k => $v) {
            if (array_key_exists($k, $out) && ($out[$k] === null || $out[$k] === '')) {
                $out[$k] = $v;
            }
        }
        if (isset($out['font_size'])) {
            $out['font_size'] = (int) $out['font_size'];
        }

        return array_filter($out, fn ($v) => $v !== null && $v !== '');
    }
}
