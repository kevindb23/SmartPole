<?php

namespace App\Services;

use App\Models\Broadcast;
use App\Models\Device;
use App\Models\MediaFile;
use App\Models\Playlist;

class ManifestBuilder
{
    /** The broadcast currently playing for this device, or null. */
    public function playingBroadcast(Device $device): ?Broadcast
    {
        return Broadcast::query()
            ->where('status', 'playing')
            ->whereHas('devices', fn ($q) => $q->where('devices.id', $device->id))
            ->first();
    }

    /**
     * @return array{version:string,revision:int,action:string,broadcast:?array,files:array}
     */
    public function build(Device $device): array
    {
        $broadcast = $device->isActivated() ? $this->playingBroadcast($device) : null;
        if (! $broadcast) {
            return ['version' => $this->hash(['action' => 'stop']), 'revision' => 0, 'action' => 'stop', 'broadcast' => null, 'files' => []];
        }

        $layouts = config('signage.layouts');
        $layout = $layouts[$broadcast->layout] ?? $layouts['full'];

        $pivots = $broadcast->zonePlaylists()->with(['tracks.file', 'tracks.app'])->get()->groupBy(fn ($p) => $p->pivot->zone);

        $files = [];
        $zones = [];
        foreach ($layout['zones'] as $i => $rect) {
            $loop = [];
            $adv = [];
            foreach ($pivots->get($i, collect()) as $playlist) {
                $entry = $this->playlist($playlist, $files);
                if ($playlist->kind === Playlist::ADVERTISING) {
                    $adv[] = $entry;
                } else {
                    $loop[] = $entry;
                }
            }
            $zones[] = ['index' => $i, 'rect' => $rect, 'loopback' => $loop, 'advertising' => $adv];
        }

        $content = [
            'action' => 'play',
            'broadcast' => [
                'id' => $broadcast->id,
                'name' => $broadcast->name,
                'layout' => $broadcast->layout,
                'zones' => $zones,
                'schedule' => [
                    'date_from' => $broadcast->date_from?->format('Y-m-d'),
                    'date_to' => $broadcast->date_to?->format('Y-m-d'),
                    'time_from' => $this->hm($broadcast->time_from),
                    'time_to' => $this->hm($broadcast->time_to),
                    'weekdays' => (int) $broadcast->weekdays,
                    'timezone' => $broadcast->timezone,
                ],
            ],
            'files' => array_values($files),
        ];

        return ['version' => $this->hash($content), 'revision' => (int) $broadcast->version] + $content;
    }

    /** uuids of the files in this device's playing manifest. */
    public function allowedUuids(Device $device): array
    {
        return array_column($this->build($device)['files'], 'uuid');
    }

    private function playlist(Playlist $playlist, array &$files): array
    {
        $tracks = [];
        foreach ($playlist->tracks as $t) {
            $row = [
                'id' => $t->id,
                'source' => $t->source,
                'name' => $t->name,
                'type' => null,
                'duration' => $t->duration_sec,
                'resume' => (bool) $t->resume_after_interrupt,
                'mute_others' => (bool) $t->mute_other_zones,
                'interval_min' => $playlist->kind === Playlist::ADVERTISING ? $t->interval_min : null,
                'date_from' => $t->date_from?->format('Y-m-d'),
                'date_to' => $t->date_to?->format('Y-m-d'),
                'time_from' => $this->hm($t->time_from),
                'time_to' => $this->hm($t->time_to),
                'weekdays' => (int) $t->weekdays,
            ];
            if ($t->source === 'file') {
                $f = $t->file;
                if (! $f) {
                    continue;
                }
                $row['type'] = $f->kind === 'image' ? 'picture' : $f->kind;
                $row['uuid'] = $f->uuid;
                $row['duration'] = $t->duration_sec ?? $f->duration_sec;
                $files[$f->uuid] ??= $this->fileEntry($f);
            } elseif ($t->source === 'url') {
                $row['type'] = $t->url_type;
                $row['url'] = $t->url;
            } else {
                $a = $t->app;
                if (! $a) {
                    continue;
                }
                $row['type'] = 'widget';
                $row['widget'] = ['type' => $a->type, 'config' => (object) ($a->config ?? [])];
            }
            $tracks[] = $row;
        }

        return ['id' => $playlist->id, 'name' => $playlist->name, 'mix' => (bool) $playlist->mix_tracks, 'tracks' => $tracks];
    }

    private function fileEntry(MediaFile $f): array
    {
        return [
            'uuid' => $f->uuid,
            'size' => (int) $f->size,
            'sha256' => $f->sha256,
            'url' => url('/api/device/media/'.$f->uuid),
        ];
    }

    private function hm($t): ?string
    {
        return $t ? substr((string) $t, 0, 5) : null;
    }

    private function hash(array $content): string
    {
        return hash('sha256', json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }
}
