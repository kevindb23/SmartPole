<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Hides the difference between the local media disk and direct-to-storage (Cloudflare R2 / S3) mode.
 *
 * Direct mode is on when config('signage.direct_upload') is true (default when MEDIA_DISK=s3). Everything except
 * presignPut() / presignGet() works on any Laravel disk, so tests run on Storage::fake() and only override those two.
 */
class MediaStore
{
    public function isDirect(): bool
    {
        return (bool) config('signage.direct_upload');
    }

    public function disk(): Filesystem
    {
        return Storage::disk(config('signage.storage_disk'));
    }

    /** Disk for small device artefacts (screenshots, logs): the media disk in direct mode, else the local disk. */
    public function deviceFilesDisk(): Filesystem
    {
        return $this->isDirect() ? $this->disk() : Storage::disk('local');
    }

    public function key(int $accountId, string $uuid): string
    {
        return $accountId.'/'.$uuid;
    }

    /**
     * Presigned PUT URL (R2 presigned URLs work on the S3 endpoint only, never on a custom domain). The browser should send the returned headers (Content-Type becomes the object's stored type).
     *
     * @return array{url:string,headers:array<string,string>}
     */
    public function presignPut(string $key, string $contentType, int $size, \DateTimeInterface $expires): array
    {
        // The SDK signs only the Host header, which R2 accepts. Content-Type and size are therefore not part of the
        // signature: both are re-checked against the init plan when the browser calls complete (a mismatching object
        // is deleted there, and sniffing decides the real type).
        $r = $this->disk()->temporaryUploadUrl($key, $expires, ['ContentType' => $contentType]);

        return ['url' => $r['url'], 'headers' => ['Content-Type' => $contentType]];
    }

    /** Presigned GET URL; $filename / $mime make the browser download or show it as intended. */
    public function presignGet(string $key, \DateTimeInterface $expires, ?string $filename = null, ?string $mime = null, bool $inline = false): string
    {
        $opts = [];
        if ($filename !== null) {
            $opts['ResponseContentDisposition'] = ($inline ? 'inline' : 'attachment')
                .'; filename="'.addcslashes($this->asciiName($filename), '"\\').'"; filename*=UTF-8\'\''.rawurlencode($filename);
        }
        if ($mime !== null) {
            $opts['ResponseContentType'] = $mime;
        }

        return $this->disk()->temporaryUrl($key, $expires, $opts);
    }

    public function exists(string $key): bool
    {
        return $this->disk()->exists($key);
    }

    public function size(string $key): int
    {
        return (int) $this->disk()->size($key);
    }

    public function delete(string $key): void
    {
        try {
            $this->disk()->delete($key);
        } catch (\Throwable) {
            // best effort: an orphan is cleaned by the bucket lifecycle rule
        }
    }

    /** Ranged read of $length bytes from $offset (one HTTP Range request on S3). */
    public function readRange(string $key, int $offset, int $length): string
    {
        $disk = $this->disk();
        if (method_exists($disk, 'getClient')) {
            $res = $disk->getClient()->getObject([
                'Bucket' => config('filesystems.disks.'.config('signage.storage_disk').'.bucket'),
                'Key' => $key,
                'Range' => 'bytes='.$offset.'-'.($offset + $length - 1),
            ]);

            return (string) $res['Body'];
        }
        $h = $disk->readStream($key);
        if (! $h) {
            return '';
        }
        if ($offset > 0) {
            fseek($h, $offset);
        }
        $data = (string) fread($h, $length);
        fclose($h);

        return $data;
    }

    /** Streams the object once; null when it is larger than the configured limit. */
    public function sha256(string $key, int $size): ?string
    {
        if ($size > (int) config('signage.sha256_max_bytes')) {
            return null;
        }
        $h = $this->disk()->readStream($key);
        if (! $h) {
            return null;
        }
        $ctx = hash_init('sha256');
        hash_update_stream($ctx, $h);
        fclose($h);

        return hash_final($ctx);
    }

    /** Copies the object to a temp file (caller unlinks it). */
    public function toTempFile(string $key): ?string
    {
        $h = $this->disk()->readStream($key);
        if (! $h) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'media');
        $out = fopen($tmp, 'wb');
        stream_copy_to_stream($h, $out);
        fclose($h);
        fclose($out);

        return $tmp;
    }

    private function asciiName(string $name): string
    {
        return preg_replace('/[^\x20-\x7E]+/', '_', $name) ?: 'file';
    }
}
