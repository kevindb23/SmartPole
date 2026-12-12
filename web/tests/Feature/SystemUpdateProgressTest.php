<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Update\Shell;
use App\Services\Update\Updater;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class SystemUpdateProgressTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('signage.update.check-now');
        config(['signage.version' => '1.2.0', 'signage.update_repo' => 'kevindb23/SmartPole', 'signage.update_token' => null]);
        Http::preventStrayRequests();
        $tmp = sys_get_temp_dir().'/signage-test-progress-'.getmypid();
        \Illuminate\Support\Facades\File::deleteDirectory($tmp.'/app/update');
        @unlink($tmp.'/public/update-status.json');
        @mkdir($tmp.'/app', 0775, true);
        @mkdir($tmp.'/public', 0775, true);
        $this->app->useStoragePath($tmp);
        $this->app->usePublicPath($tmp.'/public');
        $this->app->forgetInstance(Updater::class);
    }

    private function github(string $tag = 'v1.3.0'): void
    {
        Http::fake(['https://api.github.com/repos/kevindb23/SmartPole/releases/latest' => Http::response(['tag_name' => $tag, 'html_url' => 'https://github.com/kevindb23/SmartPole/releases/tag/'.$tag, 'name' => $tag, 'body' => 'x', 'published_at' => '2026-01-01T00:00:00Z', 'assets' => []])]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function writeStatus(array $d): void
    {
        $u = app(Updater::class);
        @mkdir($u->dir(), 0775, true);
        file_put_contents($u->dir().'/status.json', json_encode($d));
    }

    private function runShell(array $answers = []): Shell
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

    public function test_step_weights_add_up_to_100_and_percent_follows_the_steps(): void
    {
        $this->assertSame(100, array_sum(array_column(Updater::STEPS, 2)));
        $this->assertCount(10, Updater::STEPS);
        $shell = $this->runShell(['rev-parse --show-toplevel' => ['code' => 0, 'out' => '/srv/s'], 'rev-parse --abbrev-ref' => ['code' => 0, 'out' => 'main'], 'rev-parse HEAD' => ['code' => 0, 'out' => 'abc']]);
        $u = new Updater($shell);
        $seen = [];
        $this->assertTrue($u->run('v1.3.0', false, false, 's'));
        $final = $u->publicStatus();
        $this->assertSame('done', $final['state']);
        $this->assertSame(100, $final['percent']);
        $this->assertSame(10, $final['total']);
        $log = $u->logTail(200);
        foreach (Updater::STEPS as [$key, $label]) {
            if ($key === 'backup') {
                continue;
            }
            $this->assertStringContainsString('== '.$label, $log);
        }
    }

    public function test_status_json_contents_and_no_secrets_or_paths(): void
    {
        $this->writeStatus(['state' => 'running', 'step' => 'Installing dependencies', 'step_index' => 6, 'percent' => 40, 'message' => 'Step 6 of 10: Installing dependencies...', 'secret' => 'topsecret', 'target' => 'v1.3.0', 'from' => '1.2.0', 'path' => '/srv/app']);
        $r = $this->actingAs($this->admin())->get('/system-update/status')->assertOk();
        $r->assertJsonPath('state', 'running')->assertJsonPath('percent', 40)->assertJsonPath('total', 10)->assertJsonPath('step_index', 6)
            ->assertJsonPath('message', 'Step 6 of 10: Installing dependencies...');
        $raw = $r->getContent();
        $this->assertStringNotContainsString('topsecret', $raw);
        $this->assertStringNotContainsString('/srv/app', $raw);
    }

    public function test_status_endpoint_is_admin_only(): void
    {
        $this->get('/system-update/status')->assertRedirect();
        $member = User::factory()->create();
        $this->actingAs($member)->get('/system-update/status')->assertForbidden();
    }

    public function test_status_endpoint_is_reachable_in_maintenance_mode(): void
    {
        $this->assertStringContainsString("preventRequestsDuringMaintenance(except: ['system-update/status'])", file_get_contents(base_path('bootstrap/app.php')));
    }

    public function test_idle_page_has_update_button_but_no_log_and_no_progress(): void
    {
        $this->github();
        $r = $this->actingAs($this->admin())->get('/system-update')->assertOk();
        $r->assertSee('Update to v1.3.0')->assertSee('Check now')->assertSee('data-confirm="Update to v1.3.0 now? This will back up the database', false);
        $r->assertSee('id="update-progress"', false);
        $html = $r->getContent();
        $this->assertMatchesRegularExpression('/<div id="update-progress" class="upd"\s+hidden\s*>/', $html);
        $this->assertMatchesRegularExpression('/<pre class="log" id="update-log"\s+hidden\s*><\/pre>/', $html);
        $this->assertStringNotContainsString('Finished', $html);
        $this->assertStringContainsString('js/system-update.js?v=', $html);
    }

    public function test_no_button_when_up_to_date_and_last_update_is_one_muted_line(): void
    {
        config(['signage.version' => '1.3.0']);
        $this->github('v1.3.0');
        $this->writeStatus(['state' => 'done', 'from' => '1.2.0', 'target' => 'v1.3.0', 'finished_at' => '2026-12-12T11:41:00+00:00']);
        $r = $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertDontSee('Update to v')->assertSee('Up to date');
        $r->assertSee('Last update: v1.2.0 to v1.3.0, finished 2026-12-12 11:41');
        $r->assertDontSee('id="update-log"', false);
    }

    public function test_button_is_disabled_with_a_reason_when_the_server_cannot_run_it(): void
    {
        $this->github();
        $fake = new class extends Shell {
            public function canSpawn(): bool { return false; }
            public function run(array $command, ?string $cwd = null, int $timeout = 600, array $env = []): array { return ['code' => 1, 'out' => '']; }
        };
        $this->app->instance(Shell::class, $fake);
        $this->app->forgetInstance(Updater::class);
        $html = $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertSee('Update to v1.3.0')->assertSee('proc_open')->getContent();
        $this->assertMatchesRegularExpression('/<button class="btn" type="submit" disabled>.*Update to v1\.3\.0<\/button>/s', $html);
    }

    public function test_unwritable_path_is_named_in_the_reason(): void
    {
        $shell = $this->runShell(['rev-parse --show-toplevel' => ['code' => 0, 'out' => sys_get_temp_dir()]]);
        $u = new class($shell) extends Updater {
            public function firstUnwritablePath(): ?string { return 'vendor'; }
        };
        [$can, $why] = $u->webRunnable();
        $this->assertFalse($can);
        $this->assertStringContainsString('"vendor"', $why);
        $this->assertStringContainsString('as the deploy user', $why);
    }

    public function test_running_status_resumes_with_progress_markup(): void
    {
        $this->github();
        $this->writeStatus(['state' => 'running', 'step' => 'Installing dependencies', 'step_index' => 6, 'percent' => 40, 'message' => 'Step 6 of 10: Installing dependencies...', 'target' => 'v1.3.0', 'from' => '1.2.0']);
        $html = $this->actingAs($this->admin())->get('/system-update')->assertOk()->getContent();
        $this->assertStringContainsString('data-active="1"', $html);
        $this->assertStringContainsString('role="progressbar"', $html);
        $this->assertStringContainsString('aria-valuenow="40"', $html);
        $this->assertStringContainsString('class="spinner"', $html);
        $this->assertStringContainsString('Step 6 of 10: Installing dependencies...', $html);
        $this->assertStringContainsString('id="update-pct"', $html);
        $this->assertMatchesRegularExpression('/<div id="update-start"\s+hidden/', $html);
        $this->assertDoesNotMatchRegularExpression('/<div id="update-progress" class="upd"\s+hidden\s*>/', $html);
    }

    public function test_failure_shows_the_failed_step_and_the_rollback_note(): void
    {
        $this->github();
        $this->writeStatus(['state' => 'rolled_back', 'step' => 'Stopped', 'failed_step' => 'Rebuilding caches', 'error' => 'route:cache failed. The previous version was restored.', 'target' => 'v1.3.0', 'from' => '1.2.0', 'finished_at' => now()->toIso8601String()]);
        $html = $this->actingAs($this->admin())->get('/system-update')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<div id="update-fail" class="upd-fail"\s*>/', $html);
        $this->assertStringContainsString('Rebuilding caches', $html);
        $this->assertStringContainsString('route:cache failed', $html);
        $this->assertStringContainsString('The app was rolled back', $html);
        $this->assertDoesNotMatchRegularExpression('/<span id="update-rolled"\s+hidden/', $html);
    }

    public function test_a_failed_run_records_the_failed_step(): void
    {
        $shell = $this->runShell(['rev-parse --show-toplevel' => ['code' => 0, 'out' => '/srv/s'], 'rev-parse --abbrev-ref' => ['code' => 0, 'out' => 'main'], 'rev-parse HEAD' => ['code' => 0, 'out' => 'abc'], 'migrate' => ['code' => 1, 'out' => 'boom']]);
        $u = new Updater($shell);
        $this->assertFalse($u->run('v1.3.0', false, false, 's'));
        $s = $u->publicStatus();
        $this->assertSame('rolled_back', $s['state']);
        $this->assertSame('Migrating the database', $s['failed_step']);
    }

    public function test_the_public_copy_holds_only_safe_fields(): void
    {
        $u = new Updater($this->runShell(['rev-parse --show-toplevel' => ['code' => 0, 'out' => '/srv/s'], 'rev-parse --abbrev-ref' => ['code' => 0, 'out' => 'main'], 'rev-parse HEAD' => ['code' => 0, 'out' => 'abc']]));
        $u->run('v1.3.0', false, false, 'hunter2');
        $copy = json_decode(file_get_contents(public_path('update-status.json')), true);
        $this->assertEqualsCanonicalizing(['state', 'step', 'step_index', 'total', 'percent', 'message'], array_keys($copy));
        $this->assertStringNotContainsString('hunter2', json_encode($copy));
    }

    public function test_the_script_is_flat_and_polls_with_a_timeout(): void
    {
        $js = file_get_contents(base_path('public/js/system-update.js'));
        $this->assertStringContainsString('update-status.json', file_get_contents(resource_path('views/system-update/index.blade.php')));
        $this->assertStringContainsString('setTimeout(poll, 1000)', $js);
        $this->assertStringContainsString('AbortController', $js);
        $this->assertStringContainsString('The app is restarting', $js);
    }
}
