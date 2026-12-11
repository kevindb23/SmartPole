<?php

namespace App\Http\Controllers;

use App\Models\Broadcast;
use App\Models\Device;
use App\Models\MediaFile;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $account = $request->user()->accountId();
        $cut = now()->subSeconds(Device::ONLINE_WINDOW_SECONDS);

        $devices = Device::where('account_id', $account)->whereNotNull('activated_at')->get();
        $online = fn (Device $d) => $d->last_seen_at && $d->last_seen_at->gt($cut);

        $broadcasts = Broadcast::where('account_id', $account)
            ->withCount(['devices', 'devices as devices_online_count' => fn ($q) => $q->where('last_seen_at', '>', $cut)])
            ->get();
        $playing = $broadcasts->where('status', 'playing')->values();

        // Needs attention: playing, but no devices, any offline device, or any device in error.
        $attention = 0;
        foreach ($playing as $b) {
            $bad = $b->devices_count === 0 || $b->devices_online_count < $b->devices_count
                || $b->devices()->where('state', 'error')->exists();
            $attention += $bad ? 1 : 0;
        }

        $total = @disk_total_space(storage_path()) ?: 0;
        $free = @disk_free_space(storage_path()) ?: 0;

        $counts = [
            'devices_total' => $devices->count(),
            'devices_online' => $devices->filter($online)->count(),
            'devices_playing' => $devices->filter(fn ($d) => $online($d) && $d->state === 'playing')->count(),
            'broadcasts_total' => $broadcasts->count(),
            'broadcasts_playing' => $playing->count(),
            'broadcasts_attention' => $attention,
            'disk_total' => (int) $total,
            'disk_used' => (int) MediaFile::where('account_id', $account)->sum('size'),
            'disk_free' => (int) $free,
        ];

        return view('dashboard', ['counts' => $counts, 'activeBroadcasts' => $playing]);
    }
}
