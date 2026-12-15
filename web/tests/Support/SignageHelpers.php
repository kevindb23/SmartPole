<?php

namespace Tests\Support;

use App\Models\Broadcast;
use App\Models\Device;
use App\Models\MediaFile;
use App\Models\Playlist;
use App\Models\PlaylistTrack;
use App\Models\User;
use App\Models\WidgetApp;
use Database\Factories\BroadcastFactory;
use Database\Factories\DeviceFactory;
use Database\Factories\MediaFileFactory;
use Database\Factories\PlaylistFactory;
use Database\Factories\PlaylistTrackFactory;
use Database\Factories\WidgetAppFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/** Helpers to build accounts, devices, playlists and broadcasts for feature tests. */
trait SignageHelpers
{
    /** @var array<int,string> plain device tokens by device id */
    protected array $deviceTokens = [];

    protected function setUpSignage(): void
    {
        Storage::fake('media');
    }

    protected function owner(array $attrs = []): User
    {
        return User::factory()->create($attrs);
    }

    protected function subUser(User $owner, array $permissions = []): User
    {
        return User::factory()->virtualOf($owner, $permissions)->create();
    }

    /** Creates an activated device for the account and remembers its plain token. */
    protected function device(?User $account = null, array $attrs = []): Device
    {
        $token = Str::random(40);
        $d = DeviceFactory::new()->create(array_merge([
            'account_id' => $account?->accountId(),
            'activated_at' => $account ? now() : null,
            'token_hash' => hash('sha256', $token),
        ], $attrs));
        $this->deviceTokens[$d->id] = $token;

        return $d;
    }

    /** An unactivated device that shows a pairing code. */
    protected function pendingDevice(string $duid = '123456', ?\DateTimeInterface $expires = null): Device
    {
        return $this->device(null, [
            'duid' => $duid, 'account_id' => null, 'activated_at' => null, 'name' => null,
            'last_seen_at' => null, 'duid_expires_at' => $expires ?? now()->addMinutes(10),
        ]);
    }

    protected function token(Device $d): string
    {
        return $this->deviceTokens[$d->id];
    }

    protected function deviceHeaders(Device $d): array
    {
        return ['Authorization' => 'Bearer '.$this->token($d), 'Accept' => 'application/json'];
    }

    protected function playlist(User $account, string $kind = 'loopback', array $attrs = []): Playlist
    {
        return PlaylistFactory::new()->create(array_merge(['account_id' => $account->accountId(), 'kind' => $kind], $attrs));
    }

    protected function urlTrack(Playlist $p, array $attrs = []): PlaylistTrack
    {
        return PlaylistTrackFactory::new()->create(array_merge([
            'playlist_id' => $p->id, 'position' => $p->tracks()->count(),
        ], $attrs));
    }

    protected function widgetApp(User $account, string $type = 'clock', array $config = []): WidgetApp
    {
        return WidgetAppFactory::new()->create(['account_id' => $account->accountId(), 'type' => $type, 'config' => $config]);
    }

    /** Creates a MediaFile row and its bytes on the fake media disk. */
    protected function mediaFile(User $account, array $attrs = [], ?string $content = null): MediaFile
    {
        $content ??= $this->mp4Bytes();
        $uuid = (string) Str::uuid();
        $path = $account->accountId().'/'.$uuid;
        Storage::disk('media')->put($path, $content);

        $attrs = array_merge([
            'uuid' => $uuid, 'account_id' => $account->accountId(), 'path' => $path,
            'size' => strlen($content), 'sha256' => hash('sha256', $content), 'duration_sec' => 10,
        ], $attrs);
        // a video is ready for players unless a test says otherwise: its player copy is the original
        if (($attrs['kind'] ?? 'video') === 'video') {
            $attrs += ['playback_status' => 'ready', 'playback_path' => $path, 'playback_size' => strlen($content), 'playback_sha256' => hash('sha256', $content)];
        }

        return MediaFileFactory::new()->create($attrs);
    }

    protected function fileTrack(Playlist $p, MediaFile $f, array $attrs = []): PlaylistTrack
    {
        return $this->urlTrack($p, array_merge([
            'source' => 'file', 'file_id' => $f->id, 'url' => null, 'url_type' => null,
            'name' => $f->name, 'duration_sec' => $f->kind === 'image' ? 8 : null,
        ], $attrs));
    }

    /** Broadcast with optional devices and playlists in zone 0 (kept as a flat list). */
    protected function broadcast(User $account, array $devices = [], array $playlists = [], array $attrs = []): Broadcast
    {
        $b = BroadcastFactory::new()->create(array_merge(['account_id' => $account->accountId()], $attrs));
        foreach ($devices as $d) {
            DB::table('broadcast_device')->insert(['broadcast_id' => $b->id, 'device_id' => $d->id]);
        }
        foreach ($playlists as $i => $p) {
            DB::table('broadcast_zone_playlists')->insert(['broadcast_id' => $b->id, 'zone' => 0, 'playlist_id' => $p->id, 'position' => $i]);
        }

        return $b;
    }

    /** Full scenario: account, 2 devices, loopback playlist with a file + url track, stopped broadcast. */
    protected function scenario(?User $owner = null): array
    {
        $owner ??= $this->owner();
        $d1 = $this->device($owner, ['name' => 'Lobby']);
        $d2 = $this->device($owner, ['name' => 'Cafe']);
        $file = $this->mediaFile($owner, ['name' => 'intro.mp4']);
        $pl = $this->playlist($owner, 'loopback', ['name' => 'Main loop']);
        $this->fileTrack($pl, $file);
        $this->urlTrack($pl, ['position' => 1, 'name' => 'Poster']);
        $b = $this->broadcast($owner, [$d1, $d2], [$pl], ['name' => 'Everything']);

        return compact('owner', 'd1', 'd2', 'file', 'pl', 'b');
    }

    // ---- bytes ----

    protected function mp4Bytes(): string
    {
        // ftyp box + mvhd (timescale 1000, duration 12000 => 12 s) wrapped in moov + mdat
        $ftyp = pack('N', 24).'ftypisom'.pack('N', 512).'isomiso2';
        $mvhd = pack('N', 108).'mvhd'.pack('N', 0).pack('N', 0).pack('N', 0).pack('N', 1000).pack('N', 12000).str_repeat("\0", 80);
        $moov = pack('N', 8 + strlen($mvhd)).'moov'.$mvhd;
        $mdat = pack('N', 8 + 64).'mdat'.str_repeat("\x01", 64);

        return $ftyp.$moov.$mdat;
    }

    protected function pngBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    protected function zipBytes(bool $withIndex = true): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'zip');
        $z = new ZipArchive();
        $z->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFromString($withIndex ? 'index.html' : 'other.html', '<html><body>hi</body></html>');
        $z->close();
        $bytes = file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    protected function upload(string $name, string $bytes, string $mime = 'application/octet-stream'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }
}
