<?php

namespace Database\Seeders;

use App\Models\Broadcast;
use App\Models\Device;
use App\Models\Folder;
use App\Models\MediaFile;
use App\Models\Playlist;
use App\Models\User;
use App\Models\WidgetApp;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Demo data (idempotent). Login: demo@example.com / password.
 * The online demo device uses the fixed token below so the device API can be tried with curl.
 * Never run this seeder in production.
 */
class DatabaseSeeder extends Seeder
{
    public const DEMO_DEVICE_TOKEN = 'demo-device-token-0123456789abcdefghij';

    public function run(): void
    {
        $owner = User::where('email', 'demo@example.com')->first() ?? User::create([
            'name' => 'Demo Owner',
            'email' => 'demo@example.com',
            'password' => 'password',
            'company' => 'Demo Company',
            'timezone' => 'UTC',
        ]);
        // Dev only: the demo user is a verified administrator so the Users module can be seen locally.
        $owner->forceFill(['role' => User::ROLE_ADMIN, 'source' => User::SOURCE_ADMIN, 'email_verified_at' => $owner->email_verified_at ?? now()])->save();
        $acc = $owner->id;

        $media = Folder::firstOrCreate(['account_id' => $acc, 'parent_id' => null, 'name' => 'Marketing']);
        Folder::firstOrCreate(['account_id' => $acc, 'parent_id' => null, 'name' => 'Menus']);
        Folder::firstOrCreate(['account_id' => $acc, 'parent_id' => $media->id, 'name' => 'Banners']);

        $file = MediaFile::where('account_id', $acc)->where('name', 'sample.png')->first();
        if (! $file) {
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAFklEQVR4nGP8z8Dwn4EIwESMolGF5AMA8lMCEfm0zPsAAAAASUVORK5CYII=');
            $uuid = (string) Str::uuid();
            $path = $acc.'/'.$uuid;
            Storage::disk(config('signage.storage_disk'))->put($path, $png);
            $file = MediaFile::create([
                'uuid' => $uuid, 'account_id' => $acc, 'folder_id' => $media->id, 'name' => 'sample.png',
                'kind' => 'image', 'mime' => 'image/png', 'extension' => 'png', 'path' => $path,
                'size' => strlen($png), 'sha256' => hash('sha256', $png), 'duration_sec' => null,
            ]);
        }

        $app = WidgetApp::firstOrCreate(['account_id' => $acc, 'name' => 'Welcome ticker'], [
            'type' => 'scrolling_text',
            'config' => ['text' => 'Welcome to our store. Open daily 9 to 6.', 'speed' => 'normal', 'font_size' => 48,
                'text_color' => '#ffffff', 'background_color' => '#1f2937'],
        ]);

        $loop = Playlist::firstOrCreate(['account_id' => $acc, 'name' => 'Main loop', 'kind' => 'loopback'], ['description' => 'Default content']);
        if (! $loop->tracks()->exists()) {
            $loop->tracks()->create(['source' => 'file', 'file_id' => $file->id, 'name' => $file->name, 'duration_sec' => 10, 'position' => 0, 'weekdays' => 127]);
            $loop->tracks()->create(['source' => 'url', 'url' => 'https://example.com', 'url_type' => 'web', 'name' => 'Example page', 'duration_sec' => 15, 'position' => 1, 'weekdays' => 127]);
        }
        $ads = Playlist::firstOrCreate(['account_id' => $acc, 'name' => 'Promotions', 'kind' => 'advertising'], ['description' => 'Short promos']);
        if (! $ads->tracks()->exists()) {
            $ads->tracks()->create(['source' => 'widget', 'app_id' => $app->id, 'name' => 'Welcome ticker', 'duration_sec' => 20, 'interval_min' => 10, 'position' => 0, 'weekdays' => 127]);
        }

        $online = Device::where('token_hash', hash('sha256', self::DEMO_DEVICE_TOKEN))->first() ?? Device::create([
            'account_id' => $acc, 'name' => 'Lobby screen', 'duid' => $this->code(),
            'token_hash' => hash('sha256', self::DEMO_DEVICE_TOKEN),
            'activated_at' => now()->subDay(), 'last_seen_at' => now(), 'ip' => '192.168.1.20',
            'android_version' => '12', 'app_version' => '1.0.0', 'storage_free_bytes' => 8 * 1024 ** 3,
            'state' => 'playing', 'now_playing' => 'sample.png', 'applied_version' => 1,
            'settings' => Device::DEFAULT_SETTINGS,
        ]);
        $online->forceFill(['last_seen_at' => now()])->save();

        if (! Device::where('account_id', null)->where('name', null)->where('duid_expires_at', '>', now())->where('app_version', 'demo-pending')->exists()) {
            $token = Str::random(40);
            Device::create([
                'duid' => $this->code(), 'duid_expires_at' => now()->addHours(12), 'token_hash' => hash('sha256', $token),
                'app_version' => 'demo-pending', 'android_version' => '11',
            ]);
        }

        $b = Broadcast::firstOrCreate(['account_id' => $acc, 'name' => 'Lobby broadcast'], [
            'description' => 'Demo broadcast', 'layout' => 'main_bottom', 'timezone' => 'UTC', 'status' => 'stopped',
        ]);
        if (! $b->zonePlaylists()->exists()) {
            $b->zonePlaylists()->attach($loop->id, ['zone' => 0, 'position' => 0]);
            $b->zonePlaylists()->attach($ads->id, ['zone' => 1, 'position' => 0]);
        }
        $b->devices()->syncWithoutDetaching([$online->id]);
    }

    private function code(): string
    {
        do {
            $c = (string) random_int(100000, 999999);
        } while (Device::where('duid', $c)->exists());

        return $c;
    }
}
