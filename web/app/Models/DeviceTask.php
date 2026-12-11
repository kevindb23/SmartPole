<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeviceTask extends Model
{
    protected $fillable = ['device_id', 'broadcast_id', 'broadcast_name', 'action', 'status', 'message', 'version', 'finished_at'];

    protected function casts(): array
    {
        return ['finished_at' => 'datetime'];
    }

    public function device() { return $this->belongsTo(Device::class); }
    public function broadcast() { return $this->belongsTo(Broadcast::class); }
}
