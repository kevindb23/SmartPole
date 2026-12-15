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
        'player_max_height', 'playback_height', 'player_legacy_level', 'playback_legacy_level',
    ];

    protected $casts = [
        'player_legacy_level' => 'boolean',
        'playback_legacy_level' => 'boolean',
    ];

    /** Resolutions a video's player copy can be set to: the short-side cap in pixels, and the label on the Files page. */
    public const RESOLUTIONS = [
        1080 => 'Original (up to 1080p)',
        720 => '720p',
        480 => '480p',
        360 => '360p',
    ];

    public function folder() { return $this->belongsTo(Folder::class); }
    public function tracks() { return $this->hasMany(PlaylistTrack::class, 'file_id'); }

    /**
     * Only a video with a player copy is sent to players. A copy that was ready stays in use while a new resolution is
     * encoded, or after a failed re-encode, so screens keep what they have. Images and audio always are.
     */
    public function usableForPlayers(): bool
    {
        return $this->kind !== 'video' || (bool) $this->playback_path;
    }

    /** The short-side cap the player copy should use: the chosen resolution, or the default from config. */
    public function maxShortSide(): int
    {
        $chosen = (int) $this->player_max_height;
        if (array_key_exists($chosen, self::RESOLUTIONS)) {
            return $chosen;
        }

        $default = (int) config('signage.video_default_height', 1080);

        return array_key_exists($default, self::RESOLUTIONS) ? $default : 1080;
    }

    /** Disk path of the file players receive: the player copy when there is one, otherwise the original. */
    public function servedPath(): string
    {
        return $this->kind === 'video' && $this->playback_path ? $this->playback_path : $this->path;
    }

    public function servedSize(): int
    {
        return $this->kind === 'video' && $this->playback_path && $this->playback_size ? (int) $this->playback_size : (int) $this->size;
    }

    public function servedSha256(): string
    {
        return $this->kind === 'video' && $this->playback_path && $this->playback_sha256 ? $this->playback_sha256 : (string) $this->sha256;
    }
}
