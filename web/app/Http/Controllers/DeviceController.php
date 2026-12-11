<?php

namespace App\Http\Controllers;

use App\Models\Broadcast;
use App\Models\Device;
use App\Models\DeviceCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeviceController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $account = $user->accountId();
        $tab = $request->query('tab') === 'settings' ? 'settings' : 'devices';
        $devices = $this->listDevices($account);

        return view('devices.index', [
            'devices' => $devices,
            'tab' => $tab,
            'defaults' => Device::DEFAULT_SETTINGS,
            'deviceLimit' => (int) $user->account()->device_limit,
            'deviceCount' => $devices->count(),
        ]);
    }

    public function poll(Request $request)
    {
        $rows = $this->listDevices($request->user()->accountId())->map(fn (Device $d) => [
            'id' => $d->id,
            'name' => $d->name,
            'online' => $d->isOnline(),
            'state' => $d->state,
            'download_percent' => $d->download_percent,
            'now_playing' => $d->now_playing,
            'last_seen_at' => $d->last_seen_at?->toIso8601String(),
            'applied_version' => $d->applied_version,
            'broadcast' => $d->broadcast->first()?->only(['id', 'name', 'status']),
            'tasks_count' => $d->tasks_count,
        ])->values();

        return response()->json(['devices' => $rows, 'at' => now()->toIso8601String()]);
    }

    public function show(Request $request, int $device)
    {
        $device = $this->find($request, $device);
        $tab = in_array($request->query('tab'), ['device', 'tasks', 'manage'], true) ? $request->query('tab') : 'device';

        return view('devices.show', [
            'device' => $device,
            'broadcast' => $device->broadcast()->first(),
            'tab' => $tab,
            'tasks' => $device->tasks()->limit(50)->get(),
            'commands' => $device->commands()->limit(50)->get(),
            'commandTypes' => DeviceCommand::TYPES,
            'defaults' => Device::DEFAULT_SETTINGS,
        ]);
    }

    public function activate(Request $request)
    {
        $user = $request->user();
        $account = $user->accountId();
        $generic = fn () => response()->json(['message' => 'Code not found or expired', 'errors' => ['duid' => ['Code not found or expired']]], 422);

        $v = validator($request->all(), [
            'duid' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
            'name' => ['required', 'string', 'max:120'],
        ]);
        if ($v->fails()) {
            if ($v->errors()->has('name')) {
                return response()->json(['message' => $v->errors()->first('name'), 'errors' => ['name' => $v->errors()->get('name')]], 422);
            }

            return $generic();
        }
        $data = $v->validated();

        $result = DB::transaction(function () use ($data, $account, $user) {
            $device = Device::whereNull('account_id')->whereNull('activated_at')
                ->where('duid', $data['duid'])->where('duid_expires_at', '>', now())->lockForUpdate()->first();
            if (! $device) {
                return 'notfound';
            }
            $count = Device::where('account_id', $account)->whereNotNull('activated_at')->count();
            if ($count >= (int) $user->account()->device_limit) {
                return 'limit';
            }
            $device->forceFill([
                'account_id' => $account,
                'name' => $data['name'],
                'activated_at' => now(),
                'duid_expires_at' => null,
                'settings' => Device::DEFAULT_SETTINGS,
            ])->save();

            return $device;
        });

        if ($result === 'notfound') {
            return $generic();
        }
        if ($result === 'limit') {
            return response()->json(['message' => 'Device limit reached for this account.', 'errors' => ['duid' => ['Device limit reached for this account.']]], 422);
        }

        return response()->json(['activated' => true, 'device' => ['id' => $result->id, 'name' => $result->name, 'duid' => $result->duid]]);
    }

    public function activateCheck(Request $request)
    {
        $duid = (string) $request->query('duid', '');
        $device = preg_match('/^[0-9]{6}$/', $duid)
            ? Device::where('account_id', $request->user()->accountId())->where('duid', $duid)->whereNotNull('activated_at')->first()
            : null;

        return response()->json([
            'activated' => (bool) $device,
            'device_seen' => $device && $device->last_seen_at && $device->last_seen_at->gte($device->activated_at),
            'device_id' => $device?->id,
        ]);
    }

    public function update(Request $request, int $device)
    {
        $device = $this->find($request, $device);
        $data = $request->validate(['name' => ['required', 'string', 'max:120']] + $this->settingsRules());
        $device->update(['name' => $data['name'], 'settings' => $this->settingsFrom($request, $device->settings ?? [])]);

        return redirect()->route('devices.show', ['device' => $device, 'tab' => $request->input('tab', 'device')])->with('status', 'Device saved.');
    }

    public function updateAllSettings(Request $request)
    {
        $request->validate($this->settingsRules());
        $account = $request->user()->accountId();
        $n = 0;
        DB::transaction(function () use ($request, $account, &$n) {
            foreach (Device::where('account_id', $account)->whereNotNull('activated_at')->get() as $d) {
                $d->update(['settings' => $this->settingsFrom($request, $d->settings ?? [])]);
                $n++;
            }
        });

        return redirect()->route('devices.index', ['tab' => 'settings'])->with('status', 'Settings applied to '.$n.' device(s).');
    }

    public function destroy(Request $request, int $device)
    {
        $device = $this->find($request, $device);
        $id = $device->id;
        $device->delete();
        app(\App\Services\MediaStore::class)->deviceFilesDisk()->deleteDirectory('device-files/'.$id);

        return redirect()->route('devices.index')->with('status', 'Device deactivated and removed.');
    }

    public function destroyMany(Request $request)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);
        $devices = Device::where('account_id', $request->user()->accountId())->whereNotNull('activated_at')->whereIn('id', $data['ids'])->get();
        DB::transaction(function () use ($devices) {
            foreach ($devices as $device) {
                $id = $device->id;
                $device->delete(); // cascades broadcast_device, tasks, commands; the token then 401s and the player re-registers
                app(\App\Services\MediaStore::class)->deviceFilesDisk()->deleteDirectory('device-files/'.$id);
            }
        });

        return redirect()->route('devices.index')->with('status', $devices->count().' device(s) removed.');
    }

    public function command(Request $request, int $device)
    {
        $device = $this->find($request, $device);
        $data = $request->validate(['type' => ['required', 'in:'.implode(',', array_keys(DeviceCommand::TYPES))]]);
        DeviceCommand::create(['device_id' => $device->id, 'user_id' => $request->user()->id, 'type' => $data['type'], 'status' => 'new']);

        return redirect()->route('devices.show', ['device' => $device, 'tab' => 'manage'])
            ->with('status', DeviceCommand::TYPES[$data['type']].' queued; it runs on the next device check-in.');
    }

    public function commandFile(Request $request, int $device, int $command)
    {
        $device = $this->find($request, $device);
        $command = DeviceCommand::where('device_id', $device->id)->findOrFail($command);
        $rel = 'device-files/'.$device->id.'/'.$command->id;
        $disk = app(\App\Services\MediaStore::class)->deviceFilesDisk();
        abort_unless($disk->exists($rel), 404);
        $body = (string) $disk->get($rel); // screenshots and logs are capped at 10 MB on upload
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body) ?: 'application/octet-stream';
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"];

        if (in_array($mime, ['image/png', 'image/jpeg'], true) && $command->type === 'screenshot') {
            return response($body, 200, $headers + ['Content-Type' => $mime]);
        }

        return response()->streamDownload(
            fn () => print($body),
            $command->type.'-'.$command->id.'.'.($mime === 'text/plain' ? 'txt' : 'bin'),
            $headers + ['Content-Type' => $mime],
        );
    }

    // ---- helpers ----

    private function find(Request $request, int $id): Device
    {
        return Device::where('account_id', $request->user()->accountId())->whereNotNull('activated_at')->findOrFail($id);
    }

    private function listDevices(int $account)
    {
        $devices = Device::where('account_id', $account)->whereNotNull('activated_at')->withCount('tasks')->orderBy('name')->get();
        // Eager loading a limited belongsToMany would limit globally, so attach the broadcast manually.
        $map = DB::table('broadcast_device')->whereIn('device_id', $devices->pluck('id'))->pluck('broadcast_id', 'device_id');
        $broadcasts = Broadcast::whereIn('id', $map->values())->get()->keyBy('id');
        foreach ($devices as $d) {
            $b = isset($map[$d->id]) ? $broadcasts[$map[$d->id]] ?? null : null;
            $d->setRelation('broadcast', collect($b ? [$b] : []));
        }

        return $devices;
    }

    private function settingsRules(): array
    {
        return ['brightness' => ['nullable', 'integer', 'between:0,100']];
    }

    private function settingsFrom(Request $request, array $current): array
    {
        $out = array_merge(Device::DEFAULT_SETTINGS, $current);
        foreach (['start_on_boot', 'auto_restart', 'legacy_player', 'restart_network_on_error', 'max_volume'] as $k) {
            $out[$k] = $request->boolean($k);
        }
        if ($request->filled('brightness')) {
            $out['brightness'] = (int) $request->input('brightness');
        }

        return $out;
    }
}
