<?php

namespace App\Http\Controllers;

use App\Models\Broadcast;
use App\Models\Device;
use App\Models\DeviceTask;
use App\Models\Playlist;
use App\Services\BroadcastDispatcher;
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
            DB::table('broadcast_zone_playlists')->where('broadcast_id', $broadcast->id)->where('zone', '>=', $count)->delete();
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
            DB::table('broadcast_zone_playlists')->where('broadcast_id', $broadcast->id)->delete();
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
