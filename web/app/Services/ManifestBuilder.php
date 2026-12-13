<?php

namespace App\Services;

use App\Models\Broadcast;
use App\Models\Device;
use App\Models\MediaFile;
use App\Models\Playlist;
use App\Support\LayoutMath;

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

        $custom = $broadcast->layout_mode === 'custom';
        $defs = $this->zoneDefs($broadcast);
        $offset = $custom ? Broadcast::CUSTOM_ZONE_OFFSET : 0;

        $pivots = $broadcast->zonePlaylists()->with(['tracks.file', 'tracks.app'])->get()->groupBy(fn ($p) => $p->pivot->zone);

        $files = [];
        $zones = [];
        foreach ($defs as $d) {
            $loop = [];
            $adv = [];
            foreach ($pivots->get($d['id'] + $offset, collect()) as $playlist) {
                $entry = $this->playlist($playlist, $files);
                if ($playlist->kind === Playlist::ADVERTISING) {
                    $adv[] = $entry;
                } else {
                    $loop[] = $entry;
                }
            }
            // rect, loopback and advertising are the fields older players read. The rest describes custom layouts.
            $zones[] = [
                'index' => $d['id'],
                'rect' => [$d['x'], $d['y'], $d['w'], $d['h']],
                'name' => $d['name'],
                'x' => $d['x'], 'y' => $d['y'], 'w' => $d['w'], 'h' => $d['h'],
                'z' => $d['z'],
                'fit' => $d['fit'],
                'align' => $d['align'],
                'loopback' => $loop,
                'advertising' => $adv,
            ];
        }

        $focusMode = in_array($broadcast->focus_mode, ['fit', 'center'], true) && $broadcast->focus_zone !== null
            && collect($defs)->contains(fn ($d) => $d['id'] === (int) $broadcast->focus_zone) ? $broadcast->focus_mode : 'none';

        $content = [
            'action' => 'play',
            'broadcast' => [
                'id' => $broadcast->id,
                'name' => $broadcast->name,
                'layout' => $custom ? 'custom' : $broadcast->layout,
                'layout_mode' => $custom ? 'custom' : 'preset',
                'screen' => ['width' => (int) $broadcast->screen_width, 'height' => (int) $broadcast->screen_height],
                'focus' => ['zone' => $focusMode === 'none' ? null : (int) $broadcast->focus_zone, 'mode' => $focusMode],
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

    /**
     * The zones of a broadcast as percentage rectangles with the same fields for presets and custom layouts.
     *
     * @return list<array{id:int,name:string,x:float,y:float,w:float,h:float,z:int,fit:string}>
     */
    public function zoneDefs(Broadcast $broadcast): array
    {
        if ($broadcast->layout_mode === 'custom') {
            $out = [];
            foreach ((array) $broadcast->custom_zones as $z) {
                $out[] = [
                    'id' => (int) $z['id'], 'name' => (string) ($z['name'] ?? 'Zone'),
                    'x' => round((float) $z['x'], 3), 'y' => round((float) $z['y'], 3), 'w' => round((float) $z['w'], 3), 'h' => round((float) $z['h'], 3),
                    'z' => (int) ($z['z'] ?? 0), 'fit' => (string) ($z['fit'] ?? 'contain'),
                    'align' => $this->align($z['align'] ?? null),
                ];
            }

            return $out;
        }
        $layouts = config('signage.layouts');
        $layout = $layouts[$broadcast->layout] ?? $layouts['full'];
        $out = [];
        foreach ($layout['zones'] as $i => $r) {
            $out[] = ['id' => $i, 'name' => 'Zone '.($i + 1), 'x' => (float) $r[0], 'y' => (float) $r[1], 'w' => (float) $r[2], 'h' => (float) $r[3], 'z' => 0, 'fit' => 'contain', 'align' => LayoutMath::defaultAlign()];
        }

        return $out;
    }

    /** Manual alignment of content in a zone; missing or invalid data means disabled, centred, zoom 1. */
    private function align($a): array
    {
        $d = LayoutMath::defaultAlign();
        if (! is_array($a)) {
            return $d;
        }

        return [
            'enabled' => (bool) ($a['enabled'] ?? false),
            'zoom' => round(min(LayoutMath::ZOOM_MAX, max(LayoutMath::ZOOM_MIN, (float) ($a['zoom'] ?? 1))), 3),
            'cx' => round(min(100.0, max(0.0, (float) ($a['cx'] ?? 50))), 3),
            'cy' => round(min(100.0, max(0.0, (float) ($a['cy'] ?? 50))), 3),
        ];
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
