<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeviceCommand extends Model
{
    public const TYPES = [
        'screenshot' => 'Screenshot', 'log' => 'Send log', 'reset_broadcast' => 'Reset broadcast',
        'restart' => 'Restart device', 'refresh' => 'Refresh content', 'clear_cache' => 'Clear cache',
    ];

    protected $fillable = ['device_id', 'user_id', 'type', 'status', 'result', 'sent_at', 'finished_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function device() { return $this->belongsTo(Device::class); }
}
