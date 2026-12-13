<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Broadcast extends Model
{
    protected $fillable = [
        'account_id', 'name', 'description', 'status', 'layout', 'version', 'timezone',
        'date_from', 'date_to', 'time_from', 'time_to', 'weekdays',
        'layout_mode', 'screen_preset', 'screen_width', 'screen_height', 'custom_zones', 'focus_zone', 'focus_mode', 'reference_width', 'reference_height',
    ];

    /** Custom zone ids are stored in broadcast_zone_playlists.zone with this offset, so presets and custom layouts never clash. */
    public const CUSTOM_ZONE_OFFSET = 100;

    protected function casts(): array
    {
        return ['date_from' => 'date:Y-m-d', 'date_to' => 'date:Y-m-d', 'custom_zones' => 'array'];
    }

    public function devices() { return $this->belongsToMany(Device::class, 'broadcast_device'); }

    /** Pivot rows: zone index + playlist, ordered. Use ->withPivot to read zone/position. */
    public function zonePlaylists()
    {
        return $this->belongsToMany(Playlist::class, 'broadcast_zone_playlists')
            ->withPivot(['zone', 'position'])->orderByPivot('zone')->orderByPivot('position');
    }

    public function tasks() { return $this->hasMany(DeviceTask::class)->latest('id'); }

    public function isPlaying(): bool
    {
        return $this->status === 'playing';
    }
}
