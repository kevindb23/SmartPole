<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Playlist extends Model
{
    public const LOOPBACK = 'loopback';
    public const ADVERTISING = 'advertising';

    protected $fillable = ['account_id', 'name', 'description', 'kind', 'mix_tracks', 'version'];

    protected function casts(): array
    {
        return ['mix_tracks' => 'boolean'];
    }

    public function tracks() { return $this->hasMany(PlaylistTrack::class)->orderBy('position')->orderBy('id'); }

    public function broadcasts()
    {
        return $this->belongsToMany(Broadcast::class, 'broadcast_zone_playlists')->distinct();
    }

    /** Call after any change to the playlist or its tracks. */
    public function touchVersion(): void
    {
        $this->increment('version');
    }
}
