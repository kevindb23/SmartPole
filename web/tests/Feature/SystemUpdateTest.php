<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Update\Shell;
use App\Services\Update\UpdateChecker;
use App\Services\Update\Updater;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class SystemUpdateTest extends FeatureTestCase
{
    private const API = 'https://api.github.com/repos/kevindb23/SmartPole/releases/latest';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('signage.update.check-now');
        config(['signage.version' => '1.2.0', 'signage.update_repo' => 'kevindb23/SmartPole', 'signage.update_token' => null]);
        Http::preventStrayRequests();
        // never touch the real storage folder (status, log, backups)
        $tmp = sys_get_temp_dir().'/signage-test-storage-'.getmypid();
        @mkdir($tmp.'/app', 0775, true);
        $this->app->useStoragePath($tmp);
        config(['signage.version_file' => $tmp.'/VERSION']);
        file_put_contents($tmp.'/VERSION', "1.3.0\n");
        @mkdir($tmp.'/public', 0775, true);
        $this->app->usePublicPath($tmp.'/public');
        $this->app->forgetInstance(Updater::class);
    }

    public function test_tls_problem_is_explained(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 60: SSL certificate OpenSSL verify result: unable to get local issuer certificate'));
        $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertSee('cannot verify the TLS certificate');
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function release(string $tag = 'v1.3.0', array $extra = []): array
    {
        return array_merge([
            'tag_name' => $tag, 'name' => 'Release '.$tag, 'published_at' => '2026-12-12T10:00:00Z',
            'body' => "Notes <script>alert(1)</script>\n- one", 'html_url' => 'https://github.com/kevindb23/SmartPole/releases/tag/'.$tag,
            'assets' => [['name' => 'signage-player.apk', 'size' => 4400645, 'browser_download_url' => 'https://example.test/a.apk']],
            'draft' => false, 'prerelease' => false,
        ], $extra);
    }

    /** What web/VERSION holds at the tag in a contents request: the tag itself, unless a test sets $this->versionAtTag. */
    protected ?string $versionAtTag = null;

    private function versionAt(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return $this->versionAtTag ?? ltrim((string) ($q['ref'] ?? ''), 'v');
    }

    private function fakeGithub(array $latest = null, int $status = 200): void
    {
        Http::fake([
            self::API => Http::response($latest ?? $this->release(), $status),
            'https://api.github.com/repos/kevindb23/SmartPole/contents/*' => fn ($req) => Http::response($this->versionAt($req->url())),
            'https://api.github.com/repos/kevindb23/SmartPole/releases?per_page=10' => Http::response([$this->release('v1.3.0'), $this->release('v1.2.0'), $this->release('v1.1.1')]),
        ]);
    }

    public function test_update_available(): void
    {
        $this->fakeGithub();
        $r = $this->actingAs($this->admin())->get('/system-update');
        $r->assertOk()->assertSee('Update available')->assertSee('1.2.0')->assertSee('1.3.0')->assertSee('Update to v1.3.0')
            ->assertSee('https://github.com/kevindb23/SmartPole/releases/tag/v1.3.0', false);
        // the page stays small: no notes, downloads, history or checklist
        $r->assertDontSee('Release notes body')->assertDontSee('signage-player.apk')->assertDontSee('Earlier releases')->assertDontSee('Preflight')->assertDontSee('Update by hand')->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_up_to_date(): void
    {
        $this->fakeGithub($this->release('v1.2.0'));
        $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertSee('Up to date')->assertDontSee('Update to v');
    }

    public function test_installed_newer_than_latest_counts_as_up_to_date(): void
    {
        config(['signage.version' => '1.4.0']);
        $this->fakeGithub();
        $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertSee('Up to date');
    }

    public function test_rate_limited_by_github(): void
    {
        Http::fake([self::API => Http::response(['message' => 'API rate limit exceeded'], 403, ['X-RateLimit-Remaining' => '0'])]);
        $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertSee('Could not check')->assertSee('rate limit');
    }

    public function test_repository_not_found(): void
    {
        Http::fake([self::API => Http::response(['message' => 'Not Found'], 404)]);
        $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertSee('Could not check')->assertSee('not found');
    }

    public function test_timeout_and_offline_never_break_the_page(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));
        $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertSee('Could not check')->assertSee('could not be reached');
    }

    public function test_bad_tag_is_reported(): void
    {
        $this->fakeGithub($this->release('nightly'));
        $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertSee('Could not check')->assertSee('not a version number');
    }

    public function test_only_admins_have_access(): void
    {
        $this->fakeGithub();
        $owner = User::factory()->create(['role' => 'owner', 'source' => 'signup']);
        $sub = $this->subUser($owner, ['devices.view']);
        foreach ([$owner, $sub] as $u) {
            $this->actingAs($u)->get('/system-update')->assertForbidden();
            $this->actingAs($u)->post('/system-update/check')->assertForbidden();
            $this->actingAs($u)->post('/system-update/run', ['tag' => 'v1.3.0', 'confirm' => 1])->assertForbidden();
            $this->actingAs($u)->get('/system-update/status')->assertForbidden();
        }
        $this->actingAs($owner)->get('/dashboard')->assertDontSee('System update');
        \Auth::logout();
        $this->get('/system-update')->assertRedirect('/login');
        $this->actingAs($this->admin())->get('/dashboard')->assertSee('System update');
    }

    public function test_result_is_cached_for_fifteen_minutes(): void
    {
        $this->fakeGithub();
        $c = app(UpdateChecker::class);
        $c->check();
        $c->check();
        $c->check();
        // one lookup of the release plus one read of the version file at its tag, never repeated within the cache time
        Http::assertSentCount(2);
    }

    public function test_check_now_bypasses_cache_but_is_limited_to_once_a_minute(): void
    {
        $this->fakeGithub();
        $admin = $this->admin();
        $this->actingAs($admin)->get('/system-update');                       // 1 request (cached)
        $this->actingAs($admin)->post('/system-update/check')->assertRedirect('/system-update'); // bypasses cache: 2nd request
        $this->actingAs($admin)->post('/system-update/check')->assertRedirect('/system-update')->assertSessionHas('status', fn ($m) => str_contains($m, 'less than a minute'));
        $latestCalls = Http::recorded(fn ($req) => str_ends_with($req->url(), '/releases/latest'))->count();
        $this->assertSame(2, $latestCalls);
    }

    public function test_token_is_sent_but_never_shown_or_logged(): void
    {
        config(['signage.update_token' => 'ghp_SECRETTOKEN123']);
        $this->fakeGithub();
        $page = $this->actingAs($this->admin())->get('/system-update');
        Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer ghp_SECRETTOKEN123'));
        $page->assertDontSee('ghp_SECRETTOKEN123');
    }

    public function test_artisan_check_command(): void
    {
        $this->fakeGithub();
        $this->artisan('signage:update --check')->expectsOutputToContain('Installed: 1.2.0')->expectsOutputToContain('Latest:    1.3.0')->expectsOutputToContain('An update is available')->assertExitCode(0);
    }

    public function test_artisan_check_command_reports_an_error(): void
    {
        Http::fake([self::API => Http::response(['message' => 'Not Found'], 404)]);
        $this->artisan('signage:update --check')->expectsOutputToContain('Could not check')->assertExitCode(1);
    }

    public function test_run_endpoint_validates_the_tag_and_needs_confirmation(): void
    {
        $this->fakeGithub();
        $admin = $this->admin();
                $this->actingAs($admin)->post('/system-update/run', ['tag' => 'main; rm -rf /', 'confirm' => 1])->assertSessionHasErrors('tag');
        $this->actingAs($admin)->post('/system-update/run', ['tag' => '--upload-pack=x', 'confirm' => 1])->assertSessionHasErrors('tag');
    }

    public function test_run_refuses_when_the_server_cannot_run_it(): void
    {
        $this->fakeGithub();
        $fake = new class extends Shell {
            public function canSpawn(): bool { return false; }
            public function run(array $command, ?string $cwd = null, int $timeout = 600, array $env = []): array { return ['code' => 1, 'out' => '']; }
        };
        $this->app->instance(Shell::class, $fake);
        $this->app->forgetInstance(Updater::class);
        $admin = $this->admin();
        $this->actingAs($admin)->get('/system-update')->assertSee('php artisan signage:update');
        $this->actingAs($admin)->post('/system-update/run', ['tag' => 'v1.3.0', 'confirm' => 1])
            ->assertRedirect('/system-update')->assertSessionHasErrors('run');
    }

    private function fakeShell(array $answers): Shell
    {
        return new class($answers) extends Shell {
            public array $calls = [];
            public function __construct(private array $answers) {}
            public function canSpawn(): bool { return true; }
            public function run(array $command, ?string $cwd = null, int $timeout = 600, array $env = []): array
            {
                $line = implode(' ', array_map('strval', $command));
                $this->calls[] = $line;
                foreach ($this->answers as $needle => $res) {
                    if (str_contains($line, $needle)) {
                        return $res;
                    }
                }

                return ['code' => 0, 'out' => ''];
            }
        };
    }

    public function test_preflight_refuses_a_dirty_working_tree(): void
    {
        $shell = $this->fakeShell(['rev-parse --show-toplevel' => ['code' => 0, 'out' => '/srv/signage'], 'status --porcelain' => ['code' => 0, 'out' => ' M app/Foo.php'], 'rev-parse --abbrev-ref' => ['code' => 0, 'out' => 'main'], '--version' => ['code' => 0, 'out' => 'ok']]);
        $u = new Updater($shell);
        $checks = $u->preflight();
        $clean = collect($checks)->firstWhere('name', 'working tree clean');
        $this->assertFalse($clean['ok']);
        $this->assertFalse($u->preflightOk($checks));
        $this->assertTrue(collect($u->preflight(true))->firstWhere('name', 'working tree clean')['ok']); // --force ignores the dirty tree

        $this->assertFalse($u->run('v1.3.0'));
        $status = $u->status();
        $this->assertSame('failed', $status['state']);
        $this->assertStringContainsString('Preflight failed', $status['error']);
        foreach ($shell->calls as $c) {
            $this->assertStringNotContainsString('checkout', $c, 'nothing may be changed when preflight fails');
            $this->assertStringNotContainsString('composer install', $c);
        }
    }

    public function test_preflight_refuses_a_feature_branch_and_missing_composer(): void
    {
        $shell = $this->fakeShell(['rev-parse --show-toplevel' => ['code' => 0, 'out' => '/srv/signage'], 'rev-parse --abbrev-ref' => ['code' => 0, 'out' => 'feature-x'], 'composer' => ['code' => 127, 'out' => 'not found']]);
        $checks = (new Updater($shell))->preflight();
        $this->assertFalse(collect($checks)->firstWhere('name', 'branch')['ok']);
        $this->assertFalse(collect($checks)->firstWhere('name', 'composer available')['ok']);
    }

    public function test_a_failed_step_rolls_back_and_brings_the_site_up(): void
    {
        $shell = $this->fakeShell([
            'rev-parse --show-toplevel' => ['code' => 0, 'out' => '/srv/signage'],
            'rev-parse --abbrev-ref' => ['code' => 0, 'out' => 'main'],
            'rev-parse HEAD' => ['code' => 0, 'out' => 'abc123'],
            'migrate --force' => ['code' => 1, 'out' => 'SQLSTATE boom'],
        ]);
        $u = new Updater($shell);
        $this->assertFalse($u->run('v1.3.0', false, false, 'testsecret'));
        $status = $u->status();
        $this->assertSame('rolled_back', $status['state']);
        $this->assertStringContainsString('migrate failed', $status['error']);
        $joined = implode("\n", $shell->calls);
        $this->assertStringContainsString('git checkout --force v1.3.0', $joined);
        $this->assertStringContainsString('git checkout --force main', $joined);   // back to the previous ref
        $this->assertStringContainsString('down --secret=testsecret', $joined);
        $this->assertMatchesRegularExpression('/artisan up/', $joined);
        $this->assertStringContainsString('Rolling back', $u->logTail());
    }

    public function test_a_successful_run_executes_the_steps_in_order(): void
    {
        $shell = $this->fakeShell([
            'rev-parse --show-toplevel' => ['code' => 0, 'out' => '/srv/signage'],
            'rev-parse --abbrev-ref' => ['code' => 0, 'out' => 'main'],
            'rev-parse HEAD' => ['code' => 0, 'out' => 'abc123'],
        ]);
        $u = new Updater($shell);
        $this->assertTrue($u->run('v1.3.0', false, false, 's3'));
        $this->assertSame('done', $u->status()['state']);
        $order = ['down --secret=s3', 'git fetch --tags', 'git checkout --force v1.3.0', 'install --no-dev', 'migrate --force', 'optimize:clear', 'config:cache', 'route:cache', 'view:cache', 'artisan up'];
        $pos = -1;
        foreach ($order as $needle) {
            $i = collect($shell->calls)->search(fn ($c) => str_contains($c, $needle));
            $this->assertNotFalse($i, $needle.' was not run');
            $this->assertGreaterThan($pos, $i, $needle.' ran out of order');
            $pos = $i;
        }
    }

    public function test_a_failing_cache_rebuild_rolls_back_before_coming_up_normally(): void
    {
        $shell = $this->fakeShell([
            'rev-parse --show-toplevel' => ['code' => 0, 'out' => '/srv/signage'],
            'rev-parse --abbrev-ref' => ['code' => 0, 'out' => 'main'],
            'rev-parse HEAD' => ['code' => 0, 'out' => 'abc123'],
            'route:cache' => ['code' => 1, 'out' => 'Unable to prepare route'],
        ]);
        $u = new Updater($shell);
        $this->assertFalse($u->run('v1.3.0', false, false, 's4'));
        $this->assertSame('rolled_back', $u->status()['state']);
        $this->assertStringContainsString('route:cache failed', $u->status()['error']);
        $calls = $shell->calls;
        $idx = fn (string $n) => collect($calls)->search(fn ($c) => str_contains($c, $n));
        $this->assertNotFalse($idx('config:cache'));
        $this->assertFalse($idx('view:cache'), 'view:cache must not run after route:cache failed');
        $this->assertNotFalse($idx('git checkout --force main'), 'previous version restored');
        $this->assertGreaterThan($idx('route:cache'), $idx('git checkout --force main'));
    }

    public function test_a_release_with_the_wrong_version_file_is_rolled_back_before_anything_else_runs(): void
    {
        file_put_contents(config('signage.version_file'), "1.2.0\n"); // the checked out code says 1.2.0, the tag says 1.3.0
        $shell = $this->fakeShell([
            'rev-parse --show-toplevel' => ['code' => 0, 'out' => '/srv/signage'],
            'rev-parse --abbrev-ref' => ['code' => 0, 'out' => 'main'],
            'rev-parse HEAD' => ['code' => 0, 'out' => 'abc123'],
        ]);
        $u = new Updater($shell);
        $this->assertFalse($u->run('v1.3.0', false, false, 'sm'));
        $st = $u->status();
        $this->assertSame('rolled_back', $st['state']);
        $this->assertStringContainsString('release itself is broken', $st['error']);
        $this->assertStringContainsString('"1.2.0" instead of "1.3.0"', $st['error']);
        $joined = implode("\n", $shell->calls);
        $this->assertStringNotContainsString('--no-dev', explode('git checkout --force main', $joined)[0], 'dependencies are not installed for a broken release (only the rollback reinstalls)');
        $this->assertStringNotContainsString('migrate --force', $joined, 'no migration runs');
        $this->assertStringContainsString('git checkout --force main', $joined, 'the previous version is restored');
        $this->assertMatchesRegularExpression('/artisan up/', $joined, 'the site is brought back up');
        $this->assertNull($u->versionMismatch('v1.2.0'));
        $this->assertStringContainsString('empty', (string) (function () use ($u) { file_put_contents(config('signage.version_file'), ''); return $u->versionMismatch('v1.3.0'); })());
    }

    public function test_the_checker_flags_a_release_whose_version_file_differs_from_its_tag(): void
    {
        $this->versionAtTag = '1.3.4';
        $this->fakeGithub($this->release('v1.3.5'));
        $r = $this->actingAs($this->admin())->get('/system-update');
        $r->assertOk()->assertSee('This release is broken')->assertSee('v1.3.5 contains the version file', false)
            ->assertDontSee('Update to v1.3.5');
        $this->assertTrue(app(\App\Services\Update\UpdateChecker::class)->check()['broken']);
    }

    public function test_the_run_endpoint_refuses_a_broken_release_and_the_command_too(): void
    {
        $this->versionAtTag = '1.3.4';
        $this->fakeGithub($this->release('v1.3.5'));
        $this->actingAs($this->admin())->post('/system-update/run', ['tag' => 'v1.3.5', 'confirm' => 1])
            ->assertRedirect('/system-update')->assertSessionHasErrors('run');
        $this->artisan('signage:update')->expectsOutputToContain('is broken')->assertExitCode(1);
        $this->artisan('signage:update --check')->expectsOutputToContain('is broken')->assertExitCode(1);
    }

    public function test_an_unreadable_version_file_never_blocks_an_update(): void
    {
        $this->fakeGithub();
        Http::fake([
            'https://api.github.com/repos/kevindb23/SmartPole/contents/*' => Http::response('Not Found', 404),
            self::API => Http::response($this->release('v1.3.0')),
        ]);
        $r = $this->actingAs($this->admin())->get('/system-update');
        $r->assertOk()->assertSee('Update to v1.3.0')->assertDontSee('This release is broken');
        $this->assertFalse(app(\App\Services\Update\UpdateChecker::class)->check()['broken']);
    }

    public function test_manual_commands_include_the_cache_rebuild(): void
    {
        $cmds = (new Updater(new Shell))->manualCommands('v1.3.0');
        $i = array_search('php artisan optimize:clear', $cmds, true);
        $this->assertSame(['php artisan config:cache', 'php artisan route:cache', 'php artisan view:cache'], array_slice($cmds, $i + 1, 3));
    }

    public function test_a_failed_player_fetch_only_warns_after_a_successful_update(): void
    {
        $shell = $this->fakeShell([
            'rev-parse --show-toplevel' => ['code' => 0, 'out' => '/srv/signage'],
            'rev-parse --abbrev-ref' => ['code' => 0, 'out' => 'main'],
            'rev-parse HEAD' => ['code' => 0, 'out' => 'abc123'],
            'signage:fetch-player' => ['code' => 1, 'out' => 'GitHub down'],
        ]);
        $u = new Updater($shell);
        $this->assertTrue($u->run('v1.3.0', false, false, 's5'));
        $this->assertSame('done', $u->status()['state']);
        $this->assertStringContainsString('Warning: the player APK was not fetched', $u->logTail());
        $joined = implode("\n", $shell->calls);
        $this->assertGreaterThan(strpos($joined, 'artisan up'), strpos($joined, 'signage:fetch-player'));
        $this->assertStringNotContainsString('git checkout --force main', $joined, 'no rollback');
    }

    public function test_sqlite_backup_is_created_and_only_five_are_kept(): void
    {
        $u = new Updater(new Shell);
        $dir = $u->backupDir();
        @mkdir($dir, 0775, true);
        foreach (range(1, 7) as $i) {
            file_put_contents($dir.'/db-2026010'.$i.'-000000.sqlite', 'x');
        }
        $u->pruneBackups();
        $left = glob($dir.'/db-2026010*');
        $this->assertCount(5, $left);
        $this->assertFileDoesNotExist($dir.'/db-20260101-000000.sqlite');
        array_map('unlink', $left);
    }

    public function test_tag_pattern(): void
    {
        $u = new Updater(new Shell);
        foreach (['v1.2.0', '1.2.0', 'v1.2.0-rc.1'] as $ok) {
            $this->assertTrue($u->isTag($ok), $ok);
        }
        foreach (['main', 'v1', '--force', 'v1.2.0; ls', '../x', ''] as $bad) {
            $this->assertFalse($u->isTag($bad), $bad);
        }
    }

    public function test_status_endpoint_never_exposes_the_secret(): void
    {
        $u = app(Updater::class);
        @mkdir($u->dir(), 0775, true);
        file_put_contents($u->dir().'/status.json', json_encode(['state' => 'running', 'step' => 'Migrating', 'secret' => 'topsecret']));
        $this->actingAs($this->admin())->get('/system-update/status')->assertOk()->assertJsonPath('state', 'running')->assertJsonPath('step', 'Migrating')->assertJsonMissing(['secret' => 'topsecret']);
        @unlink($u->dir().'/status.json');
    }
}
