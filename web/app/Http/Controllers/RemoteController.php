<?php

namespace App\Http\Controllers;

use App\Models\Broadcast;
use App\Models\Device;
use App\Models\DeviceCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Remote: live status, the latest snapshot and simple commands for each screen. Commands reuse the device queue. */
class RemoteController extends Controller
{
    public function index(Request $request)
    {
        $account = $request->user()->accountId();
        $devices = Device::where('account_id', $account)->whereNotNull('activated_at')->orderBy('name')->get();
        $map = DB::table('broadcast_device')->whereIn('device_id', $devices->pluck('id'))->pluck('broadcast_id', 'device_id');
        $broadcasts = Broadcast::whereIn('id', $map->values())->get()->keyBy('id');
        foreach ($devices as $d) {
            $d->setAttribute('current_broadcast', isset($map[$d->id]) ? $broadcasts[$map[$d->id]] ?? null : null);
        }

        return view('remote.index', [
            'devices' => $devices,
            'commandTypes' => DeviceCommand::REMOTE_TYPES,
            'manage' => $request->user()->hasPermission('devices.manage'),
        ]);
    }

    public function command(Request $request, int $device)
    {
        $device = Device::where('account_id', $request->user()->accountId())->whereNotNull('activated_at')->findOrFail($device);
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', array_keys(DeviceCommand::REMOTE_TYPES))],
            'text' => ['required_if:type,message', 'nullable', 'string', 'max:200'],
        ]);
        DeviceCommand::create([
            'device_id' => $device->id,
            'user_id' => $request->user()->id,
            'type' => $data['type'],
            'payload' => $data['type'] === 'message' ? trim($data['text']) : null,
            'status' => 'new',
        ]);

        return redirect()->route('remote.index')
            ->with('status', DeviceCommand::REMOTE_TYPES[$data['type']].' sent to '.$device->name.'. It runs on the next check-in.');
    }

    public function snapshot(Request $request, int $device)
    {
        $device = Device::where('account_id', $request->user()->accountId())->whereNotNull('activated_at')->findOrFail($device);
        $rel = 'device-snapshots/'.$device->id.'.jpg';
        abort_unless($device->snapshot_at && Storage::disk('local')->exists($rel), 404);

        $response = response()->file(Storage::disk('local')->path($rel), [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
