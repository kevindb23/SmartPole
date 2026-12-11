<?php

namespace App\Services;

use App\Models\Broadcast;
use App\Models\DeviceTask;
use App\Models\Playlist;
use Illuminate\Support\Facades\DB;

/**
 * Version bumps and device task queueing for broadcasts.
 */
class BroadcastDispatcher
{
    /** Queue one task for one device, superseding older queued tasks of the same broadcast. */
    public function queue(Broadcast $broadcast, int $deviceId, string $action): DeviceTask
    {
        DeviceTask::where('device_id', $deviceId)
            ->where('broadcast_id', $broadcast->id)
            ->where('status', 'queued')
            ->update(['status' => 'superseded', 'finished_at' => now()]);

        return DeviceTask::create([
            'device_id' => $deviceId,
            'broadcast_id' => $broadcast->id,
            'broadcast_name' => $broadcast->name,
            'action' => $action,
            'status' => 'queued',
            'version' => $action === 'stop' ? null : $broadcast->version,
        ]);
    }

    /** Queue the same action to every attached device. */
    public function queueAll(Broadcast $broadcast, string $action): int
    {
        $ids = $broadcast->devices()->pluck('devices.id');
        foreach ($ids as $id) {
            $this->queue($broadcast, (int) $id, $action);
        }

        return $ids->count();
    }

    /** Bump version of a broadcast and queue update tasks, but only while it is playing. Returns true if it did. */
    public function bumpIfPlaying(Broadcast $broadcast): bool
    {
        if (! $broadcast->isPlaying()) {
            return false;
        }
        $broadcast->increment('version');
        $broadcast->refresh();
        $this->queueAll($broadcast, 'update');

        return true;
    }

    public function play(Broadcast $broadcast): int
    {
        return DB::transaction(function () use ($broadcast) {
            $broadcast->forceFill(['status' => 'playing'])->save();
            $broadcast->increment('version');
            $broadcast->refresh();

            return $this->queueAll($broadcast, 'play');
        });
    }

    public function stop(Broadcast $broadcast): int
    {
        return DB::transaction(function () use ($broadcast) {
            $broadcast->forceFill(['status' => 'stopped'])->save();

            return $this->queueAll($broadcast, 'stop');
        });
    }

    /** Bump a playlist and every PLAYING broadcast that uses it. */
    public function playlistChanged(Playlist $playlist): void
    {
        $playlist->touchVersion();
        $this->bumpBroadcastsUsing([$playlist->id]);
    }

    /** @param array<int> $playlistIds */
    public function bumpBroadcastsUsing(array $playlistIds): void
    {
        if (! $playlistIds) {
            return;
        }
        $ids = DB::table('broadcast_zone_playlists')->whereIn('playlist_id', $playlistIds)->pluck('broadcast_id')->unique();
        Broadcast::whereIn('id', $ids)->where('status', 'playing')->get()->each(fn ($b) => $this->bumpIfPlaying($b));
    }

    /** Queue stop tasks for a broadcast that is about to be deleted (tasks keep broadcast_name). */
    public function queueStopBeforeDelete(Broadcast $broadcast): void
    {
        if ($broadcast->isPlaying()) {
            $this->queueAll($broadcast, 'stop');
        }
    }
}
