<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeviceCommand extends Model
{
    public const TYPES = [
        'screenshot' => 'Screenshot', 'log' => 'Send log', 'reset_broadcast' => 'Reset broadcast',
        'restart' => 'Restart device', 'refresh' => 'Refresh content', 'clear_cache' => 'Clear cache',
    ];

    /** Commands the Remote page can send. "message" also carries a payload (the text to show). */
    public const REMOTE_TYPES = [
        'refresh' => 'Reload content', 'screenshot' => 'Snapshot now', 'restart' => 'Restart app', 'message' => 'Show message',
    ];

    protected $fillable = ['device_id', 'user_id', 'type', 'payload', 'status', 'result', 'sent_at', 'finished_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function device() { return $this->belongsTo(Device::class); }
}
