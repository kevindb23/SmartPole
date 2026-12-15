<?php

namespace App\Services;

use App\Models\MediaFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FileStorage
{
    /** extension => acceptable detected MIME types */
    private const MIMES = [
        'mp4' => ['video/mp4', 'video/x-m4v', 'video/quicktime'],
        'avi' => ['video/x-msvideo', 'video/avi', 'video/vnd.avi', 'video/msvideo'],
        'mp3' => ['audio/mpeg', 'audio/mp3', 'audio/x-mpeg'],
        'm4a' => ['audio/mp4', 'audio/x-m4a', 'audio/m4a', 'video/mp4'],
        'wav' => ['audio/x-wav', 'audio/wav', 'audio/wave', 'audio/vnd.wave'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
    ];

    public function disk()
    {
        return Storage::disk(config('signage.storage_disk'));
    }

    public function kindFor(string $ext): ?string
    {
        foreach (config('signage.allowed_extensions') as $kind => $exts) {
            if (in_array($ext, $exts, true)) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * Validate the upload for real (extension AND detected content). Returns [kind, mime, ext] or an error string.
     *
     * @return array{0:string,1:string,2:string}|string
     */
    public function inspect(UploadedFile $file): array|string
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $kind = $this->kindFor($ext);
        if (! $kind) {
            return 'This file type is not allowed. Allowed: '.implode(', ', array_merge(...array_values(config('signage.allowed_extensions')))).'.';
        }
        $real = $file->getRealPath();
        try {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = $real ? $finfo->file($real) : false;
            if ($mime === false) {
                $mime = $finfo->buffer((string) file_get_contents($file->getPathname()));
            }
            $mime = $mime ?: '';
        } catch (\Throwable) {
            $mime = '';
        }
        if (! in_array($mime, self::MIMES[$ext], true)) {
            return 'The file content does not match its extension.';
        }
        if ($kind === 'web') {
            $zip = new \ZipArchive();
            if ($zip->open($real) !== true) {
                return 'The zip archive could not be read.';
            }
            $hasIndex = $zip->locateName('index.html') !== false;
            $zip->close();
            if (! $hasIndex) {
                return 'The zip must contain index.html at its root.';
            }
        }

        return [$kind, $mime, $ext];
    }

    /** Store the (already inspected) upload. */
    public function store(UploadedFile $file, int $accountId, ?int $folderId, string $kind, string $mime, string $ext): MediaFile
    {
        $uuid = (string) Str::uuid();
        $path = $accountId.'/'.$uuid;
        $this->disk()->putFileAs((string) $accountId, $file, $uuid);
        $full = $this->disk()->path($path);

        return MediaFile::create([
            'uuid' => $uuid,
            'account_id' => $accountId,
            'folder_id' => $folderId,
            'name' => $this->cleanName($file->getClientOriginalName()),
            'kind' => $kind,
            'mime' => $mime,
            'extension' => $ext,
            'path' => $path,
            'size' => filesize($full) ?: 0,
            'sha256' => hash_file('sha256', $full),
            'duration_sec' => $kind === 'image' || $kind === 'web' ? null : $this->duration($full, $ext),
            'playback_status' => $kind === 'video' ? MediaFile::PENDING : null,
        ]);
    }

    public function delete(MediaFile $file): void
    {
        $this->disk()->delete($file->path);
        if ($file->playback_path && $file->playback_path !== $file->path) {
            $this->disk()->delete($file->playback_path);
        }
    }

    public function fullPath(MediaFile $file): string
    {
        return $this->disk()->path($file->path);
    }

    /** The file players receive: the encoded copy of a ready video, otherwise the original. */
    public function servedFullPath(MediaFile $file): string
    {
        return $this->disk()->path($file->servedPath());
    }

    /** Display name only; never used in a path. */
    public function cleanName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', $name) ?? '';
        $name = trim($name);

        return Str::limit($name !== '' ? $name : 'file', 190, '');
    }

    /** Best-effort duration in whole seconds, null if unknown. */
    public function duration(string $path, string $ext): ?int
    {
        try {
            $fh = fopen($path, 'rb');
            if (! $fh) {
                return null;
            }
            $r = match ($ext) {
                'mp4', 'm4a' => $this->mp4($fh, filesize($path)),
                'wav' => $this->wav($fh),
                'avi' => $this->avi($fh),
                'mp3' => $this->mp3($fh, filesize($path)),
                default => null,
            };
            fclose($fh);

            return $r !== null && $r > 0 ? (int) ceil($r) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function mp4($fh, int $size): ?float
    {
        $find = function (int $start, int $end, string $want) use ($fh) {
            $pos = $start;
            while ($pos + 8 <= $end) {
                fseek($fh, $pos);
                $h = fread($fh, 8);
                if (strlen($h) < 8) {
                    return null;
                }
                $len = unpack('N', substr($h, 0, 4))[1];
                $type = substr($h, 4, 4);
                $hdr = 8;
                if ($len === 1) {
                    $ext = fread($fh, 8);
                    $len = unpack('J', $ext)[1];
                    $hdr = 16;
                } elseif ($len === 0) {
                    $len = $end - $pos;
                }
                if ($len < $hdr) {
                    return null;
                }
                if ($type === $want) {
                    return [$pos + $hdr, $pos + $len];
                }
                $pos += $len;
            }

            return null;
        };
        $moov = $find(0, $size, 'moov');
        if (! $moov) {
            return null;
        }
        $mvhd = $find($moov[0], $moov[1], 'mvhd');
        if (! $mvhd) {
            return null;
        }
        fseek($fh, $mvhd[0]);
        $d = fread($fh, 32);
        $ver = ord($d[0]);
        if ($ver === 1) {
            $ts = unpack('N', substr($d, 20, 4))[1];
            $dur = unpack('J', substr($d, 24, 8))[1];
        } else {
            $ts = unpack('N', substr($d, 12, 4))[1];
            $dur = unpack('N', substr($d, 16, 4))[1];
        }

        return $ts > 0 ? $dur / $ts : null;
    }

    private function wav($fh): ?float
    {
        $h = fread($fh, 12);
        if (strlen($h) < 12 || substr($h, 0, 4) !== 'RIFF') {
            return null;
        }
        $byteRate = null;
        while (! feof($fh)) {
            $c = fread($fh, 8);
            if (strlen($c) < 8) {
                break;
            }
            $id = substr($c, 0, 4);
            $len = unpack('V', substr($c, 4, 4))[1];
            if ($id === 'fmt ') {
                $fmt = fread($fh, $len);
                $byteRate = unpack('V', substr($fmt, 8, 4))[1];
            } elseif ($id === 'data') {
                return $byteRate ? $len / $byteRate : null;
            } else {
                fseek($fh, $len + ($len & 1), SEEK_CUR);
            }
        }

        return null;
    }

    private function avi($fh): ?float
    {
        $d = fread($fh, 64);
        if (strlen($d) < 64 || substr($d, 0, 4) !== 'RIFF' || substr($d, 8, 4) !== 'AVI ') {
            return null;
        }
        $pos = strpos($d, 'avih');
        if ($pos === false || $pos + 28 > strlen($d)) {
            return null;
        }
        $usPerFrame = unpack('V', substr($d, $pos + 8, 4))[1];
        $frames = unpack('V', substr($d, $pos + 24, 4))[1];

        return $usPerFrame * $frames / 1e6;
    }

    private function mp3($fh, int $size): ?float
    {
        $head = fread($fh, 10);
        $offset = 0;
        if (substr($head, 0, 3) === 'ID3') {
            $s = unpack('C4', substr($head, 6, 4));
            $offset = 10 + (($s[1] & 0x7f) << 21 | ($s[2] & 0x7f) << 14 | ($s[3] & 0x7f) << 7 | ($s[4] & 0x7f));
        }
        fseek($fh, $offset);
        $buf = fread($fh, 4096);
        $br = [null, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320];
        for ($i = 0; $i + 4 < strlen($buf); $i++) {
            if (ord($buf[$i]) === 0xFF && (ord($buf[$i + 1]) & 0xE6) === 0xE2) {
                $b2 = ord($buf[$i + 2]);
                $idx = $b2 >> 4;
                if ($idx > 0 && $idx < 15 && (ord($buf[$i + 1]) & 0x18) === 0x18) { // MPEG1 layer3 table only
                    return ($size - $offset) * 8 / ($br[$idx] * 1000);
                }
            }
        }

        return null;
    }
}
