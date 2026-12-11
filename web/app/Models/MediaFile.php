<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaFile extends Model
{
    protected $table = 'files';

    protected $fillable = ['uuid', 'account_id', 'folder_id', 'name', 'kind', 'mime', 'extension', 'path', 'size', 'sha256', 'duration_sec'];

    public function folder() { return $this->belongsTo(Folder::class); }
    public function tracks() { return $this->hasMany(PlaylistTrack::class, 'file_id'); }
}
