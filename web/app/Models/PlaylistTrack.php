<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlaylistTrack extends Model
{
    protected $fillable = [
        'playlist_id', 'position', 'source', 'file_id', 'app_id', 'name', 'url', 'url_type', 'duration_sec',
        'resume_after_interrupt', 'mute_other_zones', 'interval_min',
        'date_from', 'date_to', 'time_from', 'time_to', 'weekdays',
    ];

    protected function casts(): array
    {
        return [
            'resume_after_interrupt' => 'boolean',
            'mute_other_zones' => 'boolean',
            'date_from' => 'date:Y-m-d',
            'date_to' => 'date:Y-m-d',
        ];
    }

    public function playlist() { return $this->belongsTo(Playlist::class); }
    public function file() { return $this->belongsTo(MediaFile::class, 'file_id'); }
    public function app() { return $this->belongsTo(WidgetApp::class, 'app_id'); }
}
