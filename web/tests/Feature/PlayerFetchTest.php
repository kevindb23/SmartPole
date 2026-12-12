<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Update\PlayerFetcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

class PlayerFetchTest extends FeatureTestCase
{
    private const API = 'https://api.github.com/repos/kevindb23/SmartPole/releases/latest';
    private const URL = 'https://github.com/kevindb23/SmartPole/releases/download/v1.4.0/signage-player.apk';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['signage.version' => '1.2.0', 'signage.update_repo' => 'kevindb23/SmartPole', 'signage.update_token' => null, 'signage.ca_bundle' => null]);
        Http::preventStrayRequests();
        $tmp = sys_get_temp_dir().'/signage-player-test-'.getmypid();
        File::deleteDirectory($tmp);
        @mkdir($tmp.'/app', 0775, true);
        $this->app->useStoragePath($tmp);
        $this->app->forgetInstance(PlayerFetcher::class);
    }

    private function release(int $size): array
    {
        return ['tag_name' => 'v1.4.0', 'name' => 'x', 'published_at' => '2026-12-12T10:00:00Z', 'body' => '', 'html_url' => 'https://github.com/x', 'assets' => [
            ['name' => 'notes.txt', 'size' => 5, 'browser_download_url' => 'https://example.test/notes.txt'],
            ['name' => 'signage-player.apk', 'size' => $size, 'browser_download_url' => self::URL],
        ]];
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    public function test_missing_apk_then_fetch_succeeds(): void
    {
        $body = str_repeat('A', 2048);
        Http::fake([self::API => Http::response($this->release(2048)), self::URL => Http::response($body)]);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/player')->assertOk()->assertSee('The player APK has not been downloaded yet.')->assertSee('Get player from GitHub');
        $this->actingAs($admin)->post('/player/fetch')->assertRedirect('/player')->assertSessionHas('status');

        $apk = storage_path('app/player/signage-player.apk');
        $this->assertFileExists($apk);
        $this->assertSame(2048, filesize($apk));
        $this->assertFileDoesNotExist($apk.'.part');
        $this->assertSame('1.4.0', json_decode(file_get_contents(storage_path('app/player/version.json')), true)['version']);
        $this->actingAs($admin)->get('/player')->assertOk()->assertSee('1.4.0')->assertSee('2.0 KB')->assertSee('Download')->assertDontSee('Get player from GitHub');
        $this->get('/player/download')->assertOk();
    }

    public function test_size_mismatch_leaves_no_file(): void
    {
        Http::fake([self::API => Http::response($this->release(5000)), self::URL => Http::response(str_repeat('A', 100))]);
        $this->actingAs($this->admin())->post('/player/fetch')->assertRedirect('/player')->assertSessionHas('error', fn ($m) => str_contains($m, 'wrong size'));
        $this->assertFileDoesNotExist(storage_path('app/player/signage-player.apk'));
        $this->assertFileDoesNotExist(storage_path('app/player/signage-player.apk.part'));
    }

    public function test_github_failure_shows_the_error_and_rate_limits_retries(): void
    {
        Http::fake([self::API => Http::response(['message' => 'Not Found'], 404)]);
        $admin = $this->admin();
        $this->actingAs($admin)->post('/player/fetch')->assertSessionHas('error', fn ($m) => str_contains($m, 'Could not reach GitHub'));
        $this->actingAs($admin)->post('/player/fetch')->assertSessionHas('error', fn ($m) => str_contains($m, 'next attempt'));
        $this->actingAs($admin)->post('/player/fetch');
        $calls = Http::recorded(fn ($r) => str_ends_with($r->url(), '/releases/latest'))->count();
        $this->assertSame(1, $calls, 'GitHub must be asked once inside the 5 minute window');
        $this->actingAs($admin)->get('/player')->assertOk()->assertSee('The player APK has not been downloaded yet.');
    }

    public function test_non_admin_gets_403_and_sees_no_button(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'source' => 'signup']);
        $this->actingAs($owner)->post('/player/fetch')->assertForbidden();
        $this->actingAs($owner)->get('/player')->assertOk()->assertDontSee('Get player from GitHub');
    }

    public function test_download_route_is_unchanged_when_the_file_exists(): void
    {
        $dir = storage_path('app/player');
        @mkdir($dir, 0775, true);
        file_put_contents($dir.'/signage-player.apk', 'APKDATA');
        $r = $this->get('/player/download');
        $r->assertOk()->assertHeader('Content-Type', 'application/vnd.android.package-archive');
        $this->assertSame('APKDATA', file_get_contents($dir.'/signage-player.apk'));
        Http::assertNothingSent();
    }

    public function test_fetch_player_command(): void
    {
        Http::fake([self::API => Http::response($this->release(10)), self::URL => Http::response('0123456789')]);
        $this->artisan('signage:fetch-player')->expectsOutputToContain('saved')->assertExitCode(0);
        $this->assertFileExists(storage_path('app/player/signage-player.apk'));
    }
}
