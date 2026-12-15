<?php

namespace App\Services;

use App\Models\MediaFile;
use App\Models\PlaylistTrack;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Turns an uploaded video into the player profile every screen can decode, including old Android 4.4 boxes:
 * MP4 with H.264 Baseline or Main at level 4.0 or lower, 8-bit yuv420p, with the short side at most the video's
 * chosen resolution (1080 by default, so at most 1920 x 1080 in either orientation), 30 frames per second, AAC audio,
 * and the moov atom first (faststart). A file that already has this profile is not encoded again; its player copy
 * is the original file.
 */
class VideoEncoder
{
    public const MAX_LONG_SIDE = 1920;
    public const MAX_SHORT_SIDE = 1080;
    public const MAX_FPS = 30;
    public const MAX_LEVEL = 40;          // ffprobe reports H.264 level 4.0 as 40
    public const PROFILES = ['Baseline', 'Constrained Baseline', 'Main'];

    public function __construct(private FileStorage $storage)
    {
    }

    public function ffmpeg(): string
    {
        return (string) (config('signage.ffmpeg') ?: 'ffmpeg');
    }

    public function ffprobe(): string
    {
        if ($explicit = config('signage.ffprobe')) {
            return (string) $explicit;
        }
        $bin = $this->ffmpeg();
        $name = str_replace('ffmpeg', 'ffprobe', basename($bin));

        return str_contains($bin, '/') || str_contains($bin, '\\') ? dirname($bin).DIRECTORY_SEPARATOR.$name : $name;
    }

    /** Null when ffmpeg and ffprobe both run, otherwise the message to show on the Media page. */
    public function unavailable(): ?string
    {
        try {
            if (Process::timeout(20)->run([$this->ffmpeg(), '-version'])->successful()
                && Process::timeout(20)->run([$this->ffprobe(), '-version'])->successful()) {
                return null;
            }
        } catch (\Throwable) {
            // not found or not runnable: the message below says what to do
        }

        return 'FFmpeg was not found. Install FFmpeg, or set SIGNAGE_FFMPEG in .env to the full path of ffmpeg (ffprobe must be in the same folder). The original file is kept.';
    }

    /** ffprobe output as an array, or null when the file cannot be read. */
    public function probe(string $path): ?array
    {
        $r = Process::timeout(120)->run([$this->ffprobe(), '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $path]);
        $data = $r->successful() ? json_decode($r->output(), true) : null;

        return is_array($data) ? $data : null;
    }

    public function videoStream(array $probe): ?array
    {
        return $this->firstStream($probe, 'video');
    }

    public function audioStream(array $probe): ?array
    {
        return $this->firstStream($probe, 'audio');
    }

    private function firstStream(array $probe, string $type): ?array
    {
        foreach ((array) ($probe['streams'] ?? []) as $s) {
            if (($s['codec_type'] ?? null) === $type) {
                return $s;
            }
        }

        return null;
    }

    /** Rotation in degrees from the stream metadata (0, 90, 180 or 270, possibly negative). */
    public function rotation(array $stream): int
    {
        $deg = $stream['tags']['rotate'] ?? null;
        foreach ((array) ($stream['side_data_list'] ?? []) as $sd) {
            if (isset($sd['rotation'])) {
                $deg = $sd['rotation'];
            }
        }

        return $deg === null ? 0 : (int) round((float) $deg);
    }

    /** Width and height as shown on screen, so a rotated phone video is measured the right way round. */
    public function displaySize(array $stream): array
    {
        $w = (int) ($stream['width'] ?? 0);
        $h = (int) ($stream['height'] ?? 0);

        return abs($this->rotation($stream)) % 180 === 90 ? [$h, $w] : [$w, $h];
    }

    /** Frames per second, or null when ffprobe does not know it. */
    public function frameRate(array $stream): ?float
    {
        foreach (['avg_frame_rate', 'r_frame_rate'] as $key) {
            $parts = explode('/', (string) ($stream[$key] ?? ''));
            if (count($parts) === 2 && (float) $parts[1] > 0 && (float) $parts[0] > 0) {
                return (float) $parts[0] / (float) $parts[1];
            }
        }

        return null;
    }

    /** The longest side allowed for a given short-side cap (1080 gives 1920, 720 gives 1280). */
    public function longSideFor(int $maxShort): int
    {
        // Rounded up to an even number, so the short side (not the long side) decides at 480p and below.
        return 2 * (int) ceil($maxShort * 16 / 9 / 2);
    }

    /** The output size: scaled down (never up) to fit the caps in either orientation, both sides even. */
    public function targetSize(int $w, int $h, int $maxShort = self::MAX_SHORT_SIDE): array
    {
        if ($w <= 0 || $h <= 0) {
            return [$w, $h];
        }
        $long = max($w, $h);
        $short = min($w, $h);
        $factor = min(1.0, $this->longSideFor($maxShort) / $long, $maxShort / $short);

        return [$this->even($w * $factor), $this->even($h * $factor)];
    }

    private function even(float $v): int
    {
        // round first: 1080 * (480 / 1080) is 479.99999..., which must not drop to 478.
        return max(2, 2 * (int) floor(round($v, 6) / 2));
    }

    /** True when the probed file (and the file itself, for faststart) is already in the player profile. */
    public function matchesProfile(array $probe, string $path, int $maxShort = self::MAX_SHORT_SIDE): bool
    {
        if (! str_contains((string) ($probe['format']['format_name'] ?? ''), 'mp4')) {
            return false;
        }
        $v = $this->videoStream($probe);
        if (! $v || ($v['codec_name'] ?? null) !== 'h264') {
            return false;
        }
        if (! in_array($v['profile'] ?? null, self::PROFILES, true) || (int) ($v['level'] ?? 999) > self::MAX_LEVEL) {
            return false;
        }
        if (($v['pix_fmt'] ?? null) !== 'yuv420p' || $this->rotation($v) !== 0) {
            return false;
        }
        [$w, $h] = $this->displaySize($v);
        if ($w <= 0 || $h <= 0 || $w % 2 || $h % 2 || max($w, $h) > $this->longSideFor($maxShort) || min($w, $h) > $maxShort) {
            return false;
        }
        $fps = $this->frameRate($v);
        if ($fps === null || $fps > self::MAX_FPS + 0.01) {
            return false;
        }
        if ($a = $this->audioStream($probe)) {
            if (($a['codec_name'] ?? null) !== 'aac' || (int) ($a['channels'] ?? 0) > 2) {
                return false;
            }
        }

        return $this->faststart($path);
    }

    /** True when the moov atom comes before the mdat atom, so playback can start before the whole file is read. */
    public function faststart(string $path): bool
    {
        $fh = @fopen($path, 'rb');
        if (! $fh) {
            return false;
        }
        $size = (int) filesize($path);
        $pos = 0;
        $moov = null;
        $mdat = null;
        for ($i = 0; $i < 10000 && $pos + 8 <= $size; $i++) {
            fseek($fh, $pos);
            $head = fread($fh, 8);
            if (strlen($head) < 8) {
                break;
            }
            $len = unpack('N', substr($head, 0, 4))[1];
            $type = substr($head, 4, 4);
            if ($len === 1) {
                $ext = fread($fh, 8);
                if (strlen($ext) < 8) {
                    break;
                }
                $len = unpack('J', $ext)[1];
            } elseif ($len === 0) {
                $len = $size - $pos;
            }
            if ($len < 8) {
                break;
            }
            $moov ??= $type === 'moov' ? $pos : null;
            $mdat ??= $type === 'mdat' ? $pos : null;
            if ($moov !== null && $mdat !== null) {
                break;
            }
            $pos += $len;
        }
        fclose($fh);

        return $moov !== null && ($mdat === null || $moov < $mdat);
    }

    /**
     * The lowest H.264 level that fits the output: its size in macroblocks and its macroblocks per second.
     * Old decoders refuse the higher levels, so a small copy must not declare level 4.0.
     * Limits from the H.264 level table: [level, max macroblocks per frame, max macroblocks per second].
     */
    public function levelFor(int $w, int $h, float $fps): string
    {
        $frame = (int) ceil($w / 16) * (int) ceil($h / 16);
        foreach ([['2.1', 792, 19800], ['3.0', 1620, 40500], ['3.1', 3600, 108000], ['4.0', 8192, 245760]] as [$level, $maxFrame, $maxRate]) {
            if ($frame <= $maxFrame && $frame * $fps <= $maxRate + 1) {
                return $level;
            }
        }

        return '4.0';
    }

    /** The ffmpeg arguments that produce the player profile from a source with this probe. */
    public function arguments(string $input, string $output, array $probe, int $maxShort = self::MAX_SHORT_SIDE, bool $legacy = false): array
    {
        $v = $this->videoStream($probe) ?? [];
        [$w, $h] = $this->displaySize($v);
        [$tw, $th] = $this->targetSize($w, $h, $maxShort);
        $fps = $this->frameRate($v);

        $filters = [];
        if ($tw !== $w || $th !== $h) {
            $filters[] = "scale={$tw}:{$th}";
        }
        if ($fps !== null && $fps > self::MAX_FPS + 0.01) {
            $filters[] = 'fps='.self::MAX_FPS;
        }

        $args = ['-hide_banner', '-nostdin', '-y', '-i', $input, '-map', '0:v:0', '-map', '0:a:0?'];
        if ($filters) {
            array_push($args, '-vf', implode(',', $filters));
        }

        $outFps = min((float) ($fps ?? self::MAX_FPS), (float) self::MAX_FPS);
        // Old boxes (and 360p) declare level 2.1 on purpose: that is the highest level the old decoders accept.
        // It is not the standard level for these sizes, so this copy is only for screens that need it.
        $level = ($legacy || $maxShort <= 360) ? '2.1' : $this->levelFor($tw, $th, $outFps);

        return array_merge($args, [
            // -color_range tv: a full-range (yuvj420p) source otherwise stays yuvj420p, which fails the player check.
            '-c:v', 'libx264', '-profile:v', 'baseline', '-level:v', $level, '-pix_fmt', 'yuv420p', '-color_range', 'tv',
            '-preset', 'medium', '-crf', '23', '-maxrate', '6M', '-bufsize', '12M',
            '-c:a', 'aac', '-b:a', '128k', '-ac', '2', '-ar', '48000',
            '-movflags', '+faststart', '-f', 'mp4', $output,
        ]);
    }

    /**
     * Give a video its player copy. Throws EncodeFailed with a message for the Media page; the original is never changed.
     */
    public function process(MediaFile $file): void
    {
        if ($file->kind !== 'video') {
            throw new EncodeFailed('Only videos are encoded.');
        }
        if ($message = $this->unavailable()) {
            throw new EncodeFailed($message);
        }
        $source = $this->storage->fullPath($file);
        if (! is_file($source)) {
            throw new EncodeFailed('The original file is missing from storage.');
        }
        $probe = $this->probe($source);
        if (! $probe || ! $this->videoStream($probe)) {
            throw new EncodeFailed('The file could not be read as a video.');
        }
        $cap = $file->maxShortSide();
        $legacy = (bool) $file->player_legacy_level;
        // Old-box and 360p copies always come from an encode, so the level is the one chosen, not the original's.
        $forced = $legacy || $cap <= 360;
        if (! $forced && $file->extension === 'mp4' && $this->matchesProfile($probe, $source, $cap)) {
            $this->markReady($file, $file->path, $this->displayHeight($probe));

            return;
        }

        $disk = $this->storage->disk();
        $tmpRel = $file->account_id.'/'.$file->uuid.'.encoding.mp4';
        $playRel = $file->account_id.'/'.$file->uuid.'.play.mp4';
        $tmp = $disk->path($tmpRel);
        $play = $disk->path($playRel);

        $r = Process::timeout(7000)->run(array_merge([$this->ffmpeg()], $this->arguments($source, $tmp, $probe, $cap, $legacy)));
        if (! $r->successful() || ! is_file($tmp) || filesize($tmp) === 0) {
            @unlink($tmp);
            $last = $this->lastLine($r->errorOutput());
            throw new EncodeFailed('FFmpeg could not encode this file'.($last !== '' ? ': '.$last : '.'));
        }
        $check = $this->probe($tmp);
        if (! $check || ! $this->matchesProfile($check, $tmp, $cap)) {
            @unlink($tmp);
            throw new EncodeFailed('The encoded file did not pass the player check. The original is kept.');
        }
        if (! @rename($tmp, $play)) {
            @unlink($tmp);
            throw new EncodeFailed('The encoded file could not be saved. The original is kept.');
        }
        $this->markReady($file, $playRel, $this->displayHeight($check));
    }

    /** The height of the picture as shown on screen, from a probe. */
    public function displayHeight(array $probe): ?int
    {
        $v = $this->videoStream($probe);

        return $v ? $this->displaySize($v)[1] : null;
    }

    public function markReady(MediaFile $file, string $relativePath, ?int $height = null): void
    {
        $full = $this->storage->disk()->path($relativePath);
        $this->removeOldCopy($file, $relativePath);
        $file->forceFill([
            'playback_status' => MediaFile::READY,
            'playback_path' => $relativePath,
            'playback_size' => (int) filesize($full),
            'playback_sha256' => hash_file('sha256', $full),
            'playback_height' => $height,
            'playback_legacy_level' => (bool) $file->player_legacy_level,
            'playback_error' => null,
        ])->save();
    }

    /**
     * A failed encode keeps the player copy the file already has (a re-encode for another resolution must not
     * take the video off the screens). Without a copy, the file is marked failed as before.
     */
    public function markFailed(MediaFile $file, string $message): void
    {
        if ($file->playback_path) {
            $file->forceFill([
                'playback_status' => MediaFile::FAILED,
                'playback_error' => Str::limit($message.' The previous copy is still in use.', 480, '...'),
            ])->save();

            return;
        }
        $this->removeOldCopy($file, null);
        $file->forceFill([
            'playback_status' => MediaFile::FAILED,
            'playback_path' => null,
            'playback_size' => null,
            'playback_sha256' => null,
            'playback_height' => null,
            'playback_error' => Str::limit($message, 480, '...'),
        ])->save();
    }

    /** Deletes a previous encoded copy that is not the original and not the one about to be used. */
    private function removeOldCopy(MediaFile $file, ?string $keep): void
    {
        if ($file->playback_path && $file->playback_path !== $file->path && $file->playback_path !== $keep) {
            $this->storage->disk()->delete($file->playback_path);
        }
    }

    private function lastLine(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));

        return isset($lines[count($lines) - 1]) ? Str::limit($lines[count($lines) - 1], 300, '...') : '';
    }

    /** Tells the playlists that use a video that it is now playable, so playing screens pick it up. */
    public function playlistIdsUsing(MediaFile $file): array
    {
        return PlaylistTrack::where('file_id', $file->id)->pluck('playlist_id')->unique()->values()->all();
    }
}
