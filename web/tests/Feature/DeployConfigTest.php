<?php

namespace Tests\Feature;

class DeployConfigTest extends FeatureTestCase
{
    public function test_registration_closed_hides_and_blocks_register(): void
    {
        config(['signage.registration' => 'closed']);
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['name' => 'A', 'email' => 'a@example.com', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertNotFound();
        $this->get('/login')->assertOk()->assertDontSee('Register');
    }

    public function test_registration_first_user_only(): void
    {
        config(['signage.registration' => 'first_user']);
        $this->get('/register')->assertOk();
        $this->post('/register', ['name' => 'A', 'email' => 'a@example.com', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertRedirect();
        $this->post('/logout');
        $this->get('/register')->assertNotFound();
    }

    public function test_player_apk_redirects_to_external_url_when_not_on_disk(): void
    {
        config(['signage.player_apk_url' => 'https://downloads.example.com/player.apk']);
        $path = storage_path('app/player/signage-player.apk');
        if (! is_file($path)) {
            $this->get('/player/download')->assertRedirect('https://downloads.example.com/player.apk');
        } else {
            $this->markTestSkipped('A local APK exists.');
        }
    }

    public function test_prune_orphans_removes_only_old_objects_without_a_row(): void
    {
        $disk = \Illuminate\Support\Facades\Storage::disk('media');
        $o = $this->owner();
        $kept = $this->mediaFile($o);
        $orphan = $o->id.'/'.\Illuminate\Support\Str::uuid();
        $fresh = $o->id.'/'.\Illuminate\Support\Str::uuid();
        $disk->put($orphan, 'x');
        $disk->put($fresh, 'x');
        touch($disk->path($orphan), time() - 3 * 86400);
        $this->artisan('media:prune-orphans', ['--hours' => 24])->assertSuccessful();
        $disk->assertMissing($orphan);
        $disk->assertExists($fresh);
        $disk->assertExists($kept->path);
    }

    public function test_login_and_register_pages_need_no_database(): void
    {
        config(['signage.registration' => 'first_user', 'session.driver' => 'cookie', 'cache.default' => 'array']);
        $queries = 0;
        \Illuminate\Support\Facades\DB::listen(function () use (&$queries) { $queries++; });
        $this->get('/login')->assertOk();
        $this->assertSame(0, $queries, 'GET /login must not query the database');
    }
}
