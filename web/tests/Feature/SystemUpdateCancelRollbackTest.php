<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Update\Shell;
use App\Services\Update\Updater;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class SystemUpdateCancelRollbackTest extends FeatureTestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('signage.update.check-now');
        config(['signage.version' => '1.2.0', 'signage.update_repo' => 'kevindb23/SmartPole', 'signage.update_token' => null]);
        Http::preventStrayRequests();
        $this->tmp = sys_get_temp_dir().'/signage-test-cancel-'.getmypid();
        File::deleteDirectory($this->tmp.'/app');
        @mkdir($this->tmp.'/app', 0775, true);
        @mkdir($this->tmp.'/public', 0775, true);
        @unlink($this->tmp.'/public/update-status.json');
        $this->app->useStoragePath($this->tmp);
        $this->app->usePublicPath($this->tmp.'/public');
        config(['signage.version_file' => $this->tmp.'/VERSION']);
        file_put_contents($this->tmp.'/VERSION', "1.3.0\n");
        $this->app->forgetInstance(Updater::class);
    }

    private function github(string $tag = 'v1.3.0'): void
    {
        Http::fake(['https://api.github.com/repos/kevindb23/SmartPole/contents/*' => Http::response(ltrim($tag, 'v')), 'https://api.github.com/repos/kevindb23/SmartPole/releases/latest' => Http::response(['tag_name' => $tag, 'html_url' => 'https://github.com/kevindb23/SmartPole/releases/tag/'.$tag, 'name' => $tag, 'body' => 'x', 'published_at' => '2026-01-01T00:00:00Z', 'assets' => []])]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    /** A fake shell. $hook runs for every command so a test can press Cancel at an exact moment. */
    private function shell(array $answers = [], ?callable $hook = null, bool $canSpawn = true): Shell
    {
        $base = ['rev-parse --show-toplevel' => ['code' => 0, 'out' => '/srv/signage'], 'rev-parse --abbrev-ref' => ['code' => 0, 'out' => 'main'], 'rev-parse HEAD' => ['code' => 0, 'out' => 'abc123']];

        return new class($answers + $base, $hook, $canSpawn) extends Shell {
            public array $calls = [];

            public function __construct(private array $answers, private $hook, private bool $spawn) {}

            public function canSpawn(): bool
            {
                return $this->spawn;
            }

            public function run(array $command, ?string $cwd = null, int $timeout = 600, array $env = []): array
            {
                $line = implode(' ', array_map('strval', $command));
                $this->calls[] = $line;
                if ($this->hook) {
                    ($this->hook)($line);
                }
                foreach ($this->answers as $needle => $res) {
                    if (str_contains($line, $needle)) {
                        return $res;
                    }
                }

                return ['code' => 0, 'out' => ''];
            }
        };
    }

    private function updater(Shell $shell): Updater
    {
        $this->app->instance(Shell::class, $shell);
        $this->app->forgetInstance(Updater::class);

        return new Updater($shell);
    }

    private function record(array $over = []): void
    {
        $u = app(Updater::class);
        @mkdir($u->dir(), 0775, true);
        file_put_contents($u->dir().'/previous.json', json_encode($over + ['version' => '1.2.0', 'tag' => 'v1.2.0', 'backup' => null, 'migrated' => false, 'target' => '1.3.0', 'recorded_at' => now()->toIso8601String()]));
    }

    private function writeStatus(array $d): void
    {
        $u = app(Updater::class);
        @mkdir($u->dir(), 0775, true);
        file_put_contents($u->dir().'/status.json', json_encode($d));
    }

    private function idx(Shell $s, string $needle): int|false
    {
        return collect($s->calls)->search(fn ($c) => str_contains($c, $needle));
    }

    // ---------- the modal ----------

    public function test_the_page_uses_an_in_page_modal_and_no_browser_confirm(): void
    {
        config(['signage.version' => '1.3.0']);
        $this->github('v1.4.0');
        $this->record();
        $html = $this->actingAs($this->admin())->get('/system-update')->assertOk()->getContent();
        $this->assertStringContainsString('<dialog id="upd-modal"', $html);
        $this->assertStringNotContainsString('data-confirm=', $html, 'the browser confirm box is not used');
        $this->assertStringContainsString('data-modal-message="Update to v1.4.0 now? This will back up the database, update the app and restart it. The site may be unavailable for a minute."', $html);
        $this->assertStringContainsString('data-modal-message="Roll back to v1.2.0 now?', $html);
        $this->assertStringContainsString('id="upd-modal-cancel"', $html);
        $js = file_get_contents(base_path('public/js/system-update.js'));
        $this->assertStringContainsString('showModal()', $js);
        $this->assertSame(1, substr_count($js, 'window.confirm('), 'only a fallback for browsers without <dialog>');
    }

    // ---------- the buttons ----------

    public function test_the_rollback_button_shows_only_when_a_previous_version_is_recorded(): void
    {
        config(['signage.version' => '1.3.0']);
        $this->github('v1.4.0');
        $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertDontSee('Roll back to previous version');
        $this->record();
        $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertSee('Roll back to previous version')->assertSee('Previous version: v1.2.0');
        // the recorded version is the installed one: nothing to roll back to
        $this->record(['version' => '1.3.0', 'tag' => 'v1.3.0']);
        $this->actingAs($this->admin())->get('/system-update')->assertOk()->assertDontSee('Roll back to previous version');
    }

    public function test_update_and_rollback_buttons_are_disabled_when_the_server_cannot_run_them(): void
    {
        config(['signage.version' => '1.3.0']);
        $this->github('v1.4.0');
        $this->record();
        $this->app->instance(Shell::class, $this->shell([], null, false));
        $this->app->forgetInstance(Updater::class);
        $html = $this->actingAs($this->admin())->get('/system-update')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<button class="btn" type="submit"\s+disabled/', $html);
        $this->assertMatchesRegularExpression('/<button class="btn secondary" type="submit"\s+disabled[^>]*><svg[^>]*>.*?<\/svg>Roll back to previous version/s', $html);
    }

    // ---------- status and cancel endpoint ----------

    public function test_the_status_reports_what_can_be_cancelled_and_the_rollback_target(): void
    {
        config(['signage.version' => '1.3.0']);
        $this->record();
        $this->writeStatus(['state' => 'running', 'mode' => 'update', 'step' => 'Fetching the release', 'step_index' => 4, 'percent' => 18, 'secret' => 'shh', 'backup' => 'storage/app/backups/db-1.sqlite']);
        $r = $this->actingAs($this->admin())->get('/system-update/status')->assertOk();
        $r->assertJsonPath('can_cancel', true)->assertJsonPath('mode', 'update')->assertJsonPath('backup', 'storage/app/backups/db-1.sqlite')->assertJsonPath('rollback.available', true)->assertJsonPath('rollback.tag', 'v1.2.0')->assertJsonMissing(['secret' => 'shh']);
        $this->writeStatus(['state' => 'running', 'mode' => 'update', 'step' => 'Migrating the database', 'step_index' => 7, 'secret' => 'shh']);
        $this->actingAs($this->admin())->get('/system-update/status')->assertJsonPath('can_cancel', false);
    }

    public function test_the_cancel_endpoint_sets_the_flag_only_while_cancelling_is_safe(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/system-update/cancel')->assertStatus(422)->assertJsonPath('message', 'No update is running.');

        $this->writeStatus(['state' => 'running', 'mode' => 'update', 'step' => 'Installing dependencies', 'step_index' => 6]);
        $this->actingAs($admin)->postJson('/system-update/cancel')->assertOk()->assertJsonPath('cancelled', true)->assertJsonPath('status.cancel_requested', true)->assertJsonPath('status.can_cancel', false);
        $this->assertFileExists(app(Updater::class)->cancelFile());
        @unlink(app(Updater::class)->cancelFile());

        $this->writeStatus(['state' => 'running', 'mode' => 'update', 'step' => 'Migrating the database', 'step_index' => 7]);
        $this->actingAs($admin)->postJson('/system-update/cancel')->assertStatus(422);
        $this->assertFileDoesNotExist(app(Updater::class)->cancelFile());

        $this->writeStatus(['state' => 'running', 'mode' => 'rollback', 'step' => 'Checking the server', 'step_index' => 1]);
        $this->actingAs($admin)->postJson('/system-update/cancel')->assertStatus(422);
    }

    public function test_only_admins_can_cancel_or_roll_back(): void
    {
        $this->actingAs(User::factory()->create())->postJson('/system-update/cancel')->assertForbidden();
        $this->actingAs(User::factory()->create())->postJson('/system-update/rollback')->assertForbidden();
    }

    // ---------- cancel ----------

    public function test_cancelling_before_the_checkout_changes_nothing(): void
    {
        $u = $this->updater($shell = $this->shell([], function (string $line) {
            if (str_contains($line, 'git fetch')) {
                file_put_contents($this->tmp.'/app/update/cancel.flag', 'x'); // Cancel pressed while fetching
            }
        }));
        $this->assertFalse($u->run('v1.3.0', false, true, 'c1'));
        $st = $u->status();
        $this->assertSame('cancelled', $st['state']);
        $this->assertTrue($st['cancelled']);
        $this->assertSame('Cancelled. Nothing was changed.', $st['message']);
        $this->assertNull($st['error']);
        $this->assertFalse($this->idx($shell, 'git checkout'), 'the code was not switched');
        $this->assertFalse($this->idx($shell, 'install --no-dev'));
        $this->assertFalse($this->idx($shell, 'migrate'));
        $this->assertNotFalse($this->idx($shell, 'down --secret=c1'));
        $this->assertNotFalse($this->idx($shell, 'artisan up'), 'maintenance mode is off again');
        $this->assertNull($u->previous(), 'no previous-version record is left behind');
        $this->assertFileDoesNotExist($u->cancelFile());
        $this->assertSame('1.2.0', config('signage.version'));
    }

    public function test_a_cancel_asked_for_while_the_run_is_starting_stops_it_before_anything_runs(): void
    {
        $u = $this->updater($shell = $this->shell());
        $this->writeStatus(['state' => 'starting', 'mode' => 'update', 'target' => 'v1.3.0']);
        file_put_contents($u->cancelFile(), 'x');
        $this->assertFalse($u->run('v1.3.0', false, false, 'c0'));
        $this->assertSame('cancelled', $u->status()['state']);
        $this->assertFalse($this->idx($shell, 'down --secret'));
        $this->assertFalse($this->idx($shell, 'git checkout'));
    }

    public function test_cancelling_after_the_checkout_rolls_back_to_the_previous_version(): void
    {
        $u = $this->updater($shell = $this->shell([], function (string $line) {
            if (str_contains($line, 'git checkout --force v1.3.0')) {
                file_put_contents($this->tmp.'/app/update/cancel.flag', 'x'); // Cancel pressed during the checkout
            }
        }));
        $this->assertFalse($u->run('v1.3.0', false, true, 'c2'));
        $st = $u->status();
        $this->assertSame('rolled_back', $st['state']);
        $this->assertTrue($st['cancelled']);
        $this->assertSame('Cancelled. Rolled back to v1.2.0.', $st['message']);
        $this->assertFalse($this->idx($shell, 'migrate --force'), 'no migration ran');
        $this->assertNotFalse($this->idx($shell, 'git checkout --force main'), 'the previous version is restored');
        $this->assertGreaterThan($this->idx($shell, 'git checkout --force v1.3.0'), $this->idx($shell, 'git checkout --force main'));
        $this->assertNotFalse($this->idx($shell, 'artisan up'));
        $log = $u->logTail();
        $this->assertStringContainsString('Cancelled by the administrator', $log);
        $this->assertStringContainsString('Backup before rolling back', $log, 'a backup is taken before the rollback');
        $this->assertNull($u->previous());
    }

    public function test_cancel_does_not_break_a_normal_run(): void
    {
        $u = $this->updater($shell = $this->shell());
        $this->assertTrue($u->run('v1.3.0', false, false, 'ok'));
        $this->assertSame('done', $u->status()['state']);
        $prev = $u->previous();
        $this->assertSame('v1.2.0', $prev['tag']);
        $this->assertSame('1.2.0', $prev['version']);
        $this->assertTrue($prev['migrated'], 'the record knows that the database was migrated');
    }

    public function test_a_failed_update_keeps_the_record_of_the_update_before_it(): void
    {
        $this->record(['version' => '1.1.0', 'tag' => 'v1.1.0']);
        $u = $this->updater($this->shell(['migrate --force' => ['code' => 1, 'out' => 'boom']]));
        $this->assertFalse($u->run('v1.3.0', false, false, 'f1'));
        $this->assertSame('rolled_back', $u->status()['state']);
        $this->assertSame('v1.1.0', $u->previous()['tag']);
    }

    // ---------- rollback ----------

    private function rollbackAnswers(string $versionAtTag = '1.2.0'): array
    {
        return ['rev-parse --verify' => ['code' => 0, 'out' => 'deadbeef'], 'show v1.2.0:VERSION' => ['code' => 0, 'out' => $versionAtTag]];
    }

    public function test_a_rollback_uses_the_update_pipeline_and_keeps_the_data_when_nothing_was_migrated(): void
    {
        config(['signage.version' => '1.3.0']);
        file_put_contents($this->tmp.'/VERSION', "1.2.0\n"); // what the checked out v1.2.0 contains
        $this->record(['migrated' => false]);
        $u = $this->updater($shell = $this->shell($this->rollbackAnswers()));
        $this->assertTrue($u->runRollback('rb1'));
        $st = $u->status();
        $this->assertSame('done', $st['state']);
        $this->assertSame('rollback', $st['mode']);
        $this->assertSame('Rolled back to v1.2.0', $st['message']);
        $order = ['down --secret=rb1', 'git checkout --force v1.2.0', 'install --no-dev', 'optimize:clear', 'config:cache', 'route:cache', 'view:cache', 'artisan up'];
        $pos = -1;
        foreach ($order as $needle) {
            $i = $this->idx($shell, $needle);
            $this->assertNotFalse($i, $needle.' was not run');
            $this->assertGreaterThan($pos, $i, $needle.' ran out of order');
            $pos = $i;
        }
        $this->assertFalse($this->idx($shell, 'migrate --force'), 'a rollback never migrates');
        $this->assertFalse($this->idx($shell, 'git fetch'), 'the tag is already here');
        $this->assertStringContainsString('did not change the database', $u->logTail());
        $this->assertNull($u->previous(), 'the record is used up');
        $this->assertSame('v1.2.0', json_decode(file_get_contents($u->dir().'/last.json'), true)['target']);
    }

    public function test_a_rollback_restores_the_database_backup_only_when_migrations_ran(): void
    {
        $target = $this->tmp.'/restore-target.sqlite';
        file_put_contents($target, 'after-update');
        $backup = $this->tmp.'/db-before-update.sqlite';
        file_put_contents($backup, 'before-update');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $target, 'signage.version' => '1.3.0']);
        file_put_contents($this->tmp.'/VERSION', "1.2.0\n");
        $this->record(['migrated' => true, 'backup' => $backup]);
        $u = $this->updater($shell = $this->shell($this->rollbackAnswers()));
        $this->assertTrue($u->runRollback('rb2'));
        $this->assertSame('before-update', file_get_contents($target), 'the database is back to how it was before the update');
        $this->assertStringContainsString('Database restored', $u->logTail());
        $this->assertGreaterThan($this->idx($shell, 'install --no-dev'), $this->idx($shell, 'config:cache'));
        $log = $u->logTail();
        $this->assertStringContainsString('Backup: ', $log, 'its own backup is taken first');
        $this->assertSame(1, preg_match('/storage\/app\/backups\/db-/', json_encode($u->status(), JSON_UNESCAPED_SLASHES)) ? 1 : 0, 'the backup is named in the status');
    }

    public function test_a_rollback_refuses_when_the_version_file_of_the_tag_does_not_match(): void
    {
        config(['signage.version' => '1.3.0']);
        $this->record();
        $u = $this->updater($shell = $this->shell($this->rollbackAnswers('1.1.9')));
        $this->assertStringContainsString('"1.1.9" instead of "1.2.0"', (string) $u->rollbackProblem());
        $this->assertFalse($u->runRollback('rb3'));
        $this->assertSame('failed', $u->status()['state']);
        $this->assertStringContainsString('Nothing was changed', $u->status()['error']);
        $this->assertFalse($this->idx($shell, 'down --secret'), 'nothing was touched');
        $this->assertFalse($this->idx($shell, 'git checkout'));
        $this->actingAs($this->admin())->postJson('/system-update/rollback')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'instead of "1.2.0"'));
    }

    public function test_a_rollback_refuses_when_nothing_is_recorded(): void
    {
        config(['signage.version' => '1.3.0']);
        $this->updater($this->shell());
        $this->actingAs($this->admin())->postJson('/system-update/rollback')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'no previous version recorded'));
        $this->assertSame('idle', app(Updater::class)->status()['state'] ?? 'idle', 'nothing was started');
    }

    public function test_a_rollback_refuses_when_the_tag_is_gone(): void
    {
        config(['signage.version' => '1.3.0']);
        $this->record();
        $this->updater($this->shell(['rev-parse --verify' => ['code' => 1, 'out' => '']]));
        $this->actingAs($this->admin())->postJson('/system-update/rollback')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'tag v1.2.0 does not exist'));
        $this->assertSame('idle', app(Updater::class)->status()['state'] ?? 'idle', 'nothing was started');
    }

    public function test_a_rollback_that_fails_restores_the_version_that_was_installed(): void
    {
        config(['signage.version' => '1.3.0']);
        file_put_contents($this->tmp.'/VERSION', "1.2.0\n");
        $this->record();
        $u = $this->updater($shell = $this->shell($this->rollbackAnswers() + ['route:cache' => ['code' => 1, 'out' => 'bad']]));
        $this->assertFalse($u->runRollback('rb4'));
        $this->assertSame('rolled_back', $u->status()['state']);
        $this->assertStringContainsString('installed before was restored', $u->status()['error']);
        $this->assertNotFalse($this->idx($shell, 'git checkout --force main'));
        $this->assertNotNull($u->previous(), 'the record is kept so the rollback can be tried again');
    }

    public function test_the_command_has_a_rollback_option(): void
    {
        config(['signage.version' => '1.3.0']);
        $this->updater($this->shell());
        $this->artisan('signage:update', ['--rollback' => true])->expectsOutputToContain('no previous version recorded')->assertFailed();
    }
}
