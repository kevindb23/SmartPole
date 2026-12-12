<?php

namespace App\Services\Update;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/** Downloads the player APK from the latest GitHub release into storage/app/player. Never leaves a partial file. */
class PlayerFetcher
{
    private const ATTEMPT_KEY = 'signage.player.fetch-failed';
    public const RETRY_SECONDS = 300;

    public function __construct(private UpdateChecker $checker) {}

    public function apkPath(): string
    {
        return storage_path('app/player/signage-player.apk');
    }

    public function metaPath(): string
    {
        return storage_path('app/player/version.json');
    }

    public function has(): bool
    {
        return is_file($this->apkPath());
    }

    /** Last failure that is still inside the retry window, or null. */
    public function recentFailure(): ?string
    {
        $f = Cache::get(self::ATTEMPT_KEY);

        return is_array($f) ? (string) $f['error'] : null;
    }

    /** @return array{ok:bool,error:?string,version:?string} */
    public function fetch(): array
    {
        if ($failure = $this->recentFailure()) {
            return ['ok' => false, 'error' => $failure.' (next attempt in a few minutes)', 'version' => null];
        }

        $r = $this->download();
        if ($r['ok']) {
            Cache::forget(self::ATTEMPT_KEY);
        } else {
            Cache::put(self::ATTEMPT_KEY, ['error' => $r['error']], self::RETRY_SECONDS);
        }

        return $r;
    }

    /**
     * Which release asset is the player: exactly signage-player.apk, then signage-player*.apk, then the first .apk.
     *
     * @param  list<array{name:string}>  $assets
     */
    public static function pickAsset(array $assets): ?array
    {
        $apks = array_values(array_filter($assets, fn ($a) => str_ends_with(strtolower($a['name']), '.apk')));
        foreach ($apks as $a) {
            if ($a['name'] === 'signage-player.apk') {
                return $a;
            }
        }
        foreach ($apks as $a) {
            if (preg_match('/^signage-player.*\.apk$/i', $a['name'])) {
                return $a;
            }
        }

        return $apks[0] ?? null;
    }

    private function download(): array
    {
        $fail = fn (string $e) => ['ok' => false, 'error' => $e, 'version' => null];

        $latest = $this->checker->check(false);
        if ($latest['status'] === 'error' || ! $latest['release']) {
            return $fail('Could not reach GitHub: '.mb_substr((string) $latest['message'], 0, 120));
        }
        $assets = collect($latest['release']['assets']);
        $asset = self::pickAsset($assets->all());
        if (! $asset || $asset['url'] === '') {
            return $fail('The latest release has no APK file.');
        }

        File::ensureDirectoryExists(dirname($this->apkPath()));
        $tmp = $this->apkPath().'.part';
        @unlink($tmp);

        try {
            $req = Http::timeout(30)->connectTimeout(10)->withHeaders(['User-Agent' => '1WAN-Signage-Updater', 'Accept' => 'application/octet-stream'])->withOptions(['sink' => $tmp]);
            if ($ca = config('signage.ca_bundle')) {
                $req = $req->withOptions(['verify' => (string) $ca, 'sink' => $tmp]);
            }
            if ($token = config('signage.update_token')) {
                $req = $req->withToken((string) $token);
            }
            $res = $req->get($asset['url']);
        } catch (\Throwable $e) {
            @unlink($tmp);

            return $fail('The download failed ('.(str_contains($e->getMessage(), 'cURL error 60') ? 'TLS certificate problem' : 'network error').').');
        }

        if (! $res->ok()) {
            @unlink($tmp);

            return $fail('GitHub answered HTTP '.$res->status().' for the download.');
        }
        $size = is_file($tmp) ? filesize($tmp) : -1;
        if ($size !== (int) $asset['size'] || $size <= 0) {
            @unlink($tmp);

            return $fail('The downloaded file has the wrong size ('.max($size, 0).' of '.(int) $asset['size'].' bytes).');
        }
        if (! @rename($tmp, $this->apkPath())) {
            @unlink($tmp);

            return $fail('The file could not be saved in storage/app/player.');
        }
        $version = $latest['latest'];
        file_put_contents($this->metaPath(), json_encode(['version' => $version, 'tag' => $latest['release']['tag'], 'fetched_at' => now()->toIso8601String()], JSON_UNESCAPED_SLASHES));

        return ['ok' => true, 'error' => null, 'version' => $version];
    }
}
