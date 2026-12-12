<?php

namespace Tests\Feature;

use App\Services\Update\PlayerFetcher;
use App\Services\Update\Shell;

class ReleaseGuardTest extends FeatureTestCase
{
    public function test_version_file_is_semver(): void
    {
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', trim(file_get_contents(base_path('VERSION'))));
        $this->assertSame(trim(file_get_contents(base_path('VERSION'))), config('signage.version'));
    }

    public function test_version_matches_the_tag_when_head_is_tagged(): void
    {
        $r = (new Shell)->run(['git', 'tag', '--points-at', 'HEAD'], base_path(), 15);
        if ($r['code'] !== 0) {
            $this->markTestSkipped('No git metadata.');
        }
        $tags = array_values(array_filter(explode("\n", $r['out']), fn ($t) => preg_match('/^v\d+\.\d+\.\d+$/', trim($t))));
        if (! $tags) {
            $this->markTestSkipped('HEAD is not at a release tag.');
        }
        $this->assertContains('v'.trim(file_get_contents(base_path('VERSION'))), $tags, 'web/VERSION must equal the release tag at HEAD');
    }

    public function test_release_check_command(): void
    {
        $dir = sys_get_temp_dir().'/rc-'.getmypid();
        @mkdir($dir);
        file_put_contents($dir.'/signage-player.apk', str_repeat('x', 2048));
        file_put_contents($dir.'/signage-player-1.2.0.apk', str_repeat('x', 2048));
        $v = trim(file_get_contents(base_path('VERSION')));
        $clean = new class extends Shell {
            public function run(array $command, ?string $cwd = null, int $timeout = 600, array $env = []): array { return ['code' => 0, 'out' => '']; }
        };
        $this->app->instance(Shell::class, $clean);

        $this->artisan('signage:release-check', ['tag' => 'v'.$v, '--apk' => $dir.'/signage-player.apk'])->assertSuccessful();
        $this->artisan('signage:release-check', ['tag' => 'v9.9.9', '--apk' => $dir.'/signage-player.apk'])->expectsOutputToContain('web/VERSION is')->assertFailed();
        $this->artisan('signage:release-check', ['tag' => 'v'.$v, '--apk' => $dir.'/signage-player-1.2.0.apk'])->expectsOutputToContain('named exactly signage-player.apk')->assertFailed();
        $this->artisan('signage:release-check', ['tag' => 'v'.$v])->expectsOutputToContain('--apk')->assertFailed();
        $this->artisan('signage:release-check', ['tag' => 'main'])->assertFailed();

        $dirty = new class extends Shell {
            public function run(array $command, ?string $cwd = null, int $timeout = 600, array $env = []): array { return ['code' => 0, 'out' => ' M web/VERSION']; }
        };
        $this->app->instance(Shell::class, $dirty);
        $this->artisan('signage:release-check', ['tag' => 'v'.$v, '--apk' => $dir.'/signage-player.apk'])->expectsOutputToContain('uncommitted')->assertFailed();
        @unlink($dir.'/signage-player.apk');
        @unlink($dir.'/signage-player-1.2.0.apk');
        @rmdir($dir);
    }

    public function test_the_player_picker_prefers_the_exact_name(): void
    {
        $a = fn (string $n) => ['name' => $n];
        $this->assertSame('signage-player.apk', PlayerFetcher::pickAsset([$a('other.apk'), $a('signage-player-1.2.0.apk'), $a('signage-player.apk')])['name']);
        $this->assertSame('signage-player-1.2.0.apk', PlayerFetcher::pickAsset([$a('notes.txt'), $a('other.apk'), $a('signage-player-1.2.0.apk')])['name']);
        $this->assertSame('other.apk', PlayerFetcher::pickAsset([$a('notes.txt'), $a('other.apk')])['name']);
        $this->assertNull(PlayerFetcher::pickAsset([$a('notes.txt')]));
    }
}
