<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WidgetApp extends Model
{
    protected $table = 'apps';

    public const TYPES = [
        'scrolling_text'  => 'Scrolling text',
        'clock'           => 'Clock',
        'compact_clock'   => 'Compact clock',
        'weather'         => 'Weather',
        'compact_weather' => 'Compact weather',
        'digital_board'   => 'Digital board',
    ];

    protected $fillable = ['account_id', 'name', 'type', 'config'];

    protected function casts(): array
    {
        return ['config' => 'array'];
    }

    public function tracks() { return $this->hasMany(PlaylistTrack::class, 'app_id'); }
}
