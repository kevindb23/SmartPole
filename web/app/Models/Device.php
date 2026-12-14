<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Device extends Model
{
    public const ONLINE_WINDOW_SECONDS = 90;

    protected $fillable = [
        'account_id', 'name', 'duid', 'duid_expires_at', 'token_hash', 'activated_at', 'last_seen_at', 'ip',
        'android_version', 'app_version', 'storage_free_bytes', 'download_percent', 'state', 'now_playing',
        'applied_version', 'settings', 'snapshot_at',
    ];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'duid_expires_at' => 'datetime',
            'activated_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'settings' => 'array',
            'snapshot_at' => 'datetime',
        ];
    }

    public const DEFAULT_SETTINGS = [
        'start_on_boot' => true, 'auto_restart' => true, 'legacy_player' => false,
        'restart_network_on_error' => false, 'max_volume' => false, 'brightness' => 100,
    ];

    public function isOnline(): bool
    {
        return $this->last_seen_at && $this->last_seen_at->gt(now()->subSeconds(self::ONLINE_WINDOW_SECONDS));
    }

    public function isActivated(): bool
    {
        return $this->account_id !== null && $this->activated_at !== null;
    }

    public function broadcast()
    {
        return $this->belongsToMany(Broadcast::class, 'broadcast_device')->limit(1);
    }

    public function commands() { return $this->hasMany(DeviceCommand::class)->latest('id'); }
    public function tasks() { return $this->hasMany(DeviceTask::class)->latest('id'); }
}
