<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaFile extends Model
{
    /** Player-copy states of a video: pending (queued), processing, ready (players may get it), failed. */
    public const PENDING = 'pending';
    public const PROCESSING = 'processing';
    public const READY = 'ready';
    public const FAILED = 'failed';

    protected $table = 'files';

    protected $fillable = [
        'uuid', 'account_id', 'folder_id', 'name', 'kind', 'mime', 'extension', 'path', 'size', 'sha256', 'duration_sec',
        'playback_status', 'playback_path', 'playback_size', 'playback_sha256', 'playback_error',
    ];

    public function folder() { return $this->belongsTo(Folder::class); }
    public function tracks() { return $this->hasMany(PlaylistTrack::class, 'file_id'); }

    /** Only a ready video is sent to players. Images and audio always are. */
    public function usableForPlayers(): bool
    {
        return $this->kind !== 'video' || $this->playback_status === self::READY;
    }

    /** Disk path of the file players receive: the encoded copy when ready, otherwise the original. */
    public function servedPath(): string
    {
        return $this->playback_status === self::READY && $this->playback_path ? $this->playback_path : $this->path;
    }

    public function servedSize(): int
    {
        return $this->playback_status === self::READY && $this->playback_size ? (int) $this->playback_size : (int) $this->size;
    }

    public function servedSha256(): string
    {
        return $this->playback_status === self::READY && $this->playback_sha256 ? $this->playback_sha256 : (string) $this->sha256;
    }
}
