<?php

namespace App\Services\Update;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Applies a release to this installation: preflight, backup, maintenance mode, fetch, composer, migrate, caches,
 * and a rollback on any failure. Status goes to storage/app/update/status.json and the log to update.log.
 */
class Updater
{
    public const TAG_PATTERN = '/^v?\d+\.\d+\.\d+([-.][0-9A-Za-z.]+)?$/';

    /**
     * The update steps with fixed weights (they add up to 100). The percentage is the weight of the steps already
     * finished, so the bar only moves when real work was done.
     *
     * @var list<array{0:string,1:string,2:int}> key, label, weight
     */
    public const STEPS = [
        ['preflight', 'Checking the server', 5],
        ['backup', 'Backing up the database', 10],
        ['down', 'Turning maintenance mode on', 3],
        ['fetch', 'Fetching the release', 15],
        ['checkout', 'Switching to the new version', 7],
        ['composer', 'Installing dependencies', 35],
        ['migrate', 'Migrating the database', 8],
        ['caches', 'Rebuilding caches', 8],
        ['player', 'Fetching the player app', 6],
        ['up', 'Turning maintenance mode off', 3],
    ];

    public function __construct(private Shell $shell) {}

    /** The status as the page and the JSON endpoint show it: no secrets, no paths. */
    public function publicStatus(): array
    {
        $s = $this->status();
        $state = $s['state'] ?? 'idle';
        $total = count(self::STEPS);
        $index = (int) ($s['step_index'] ?? 0);
        $percent = $state === 'done' ? 100 : (int) ($s['percent'] ?? 0);

        return [
            'state' => $state,
            'step' => $s['step'] ?? '',
            'step_index' => $index,
            'total' => $total,
            'percent' => $percent,
            'message' => $s['message'] ?? '',
            'target' => $s['target'] ?? null,
            'from' => $s['from'] ?? null,
            'failed_step' => in_array($s['failed_step'] ?? null, self::TERMINAL_STEPS, true) ? null : ($s['failed_step'] ?? null),
            'error' => $s['error'] ?? null,
            'finished_at' => $s['finished_at'] ?? null,
        ];
    }

    /** Mark a step as started: the percent is what the earlier steps weigh. */
    private function begin(string $key): void
    {
        $done = 0;
        foreach (self::STEPS as $i => [$k, $label, $w]) {
            if ($k === $key) {
                $this->setStatus([
                    'step' => $label, 'step_index' => $i + 1, 'percent' => $done,
                    'message' => 'Step '.($i + 1).' of '.count(self::STEPS).': '.$label.'...',
                ]);
                $this->log('== '.$label);

                return;
            }
            $done += $w;
        }
    }

    /** Paths the update modifies that the web user must be able to write. Returns the first one that is not. */
    public function firstUnwritablePath(): ?string
    {
        $paths = ['app', 'bootstrap/cache', 'config', 'database', 'public', 'resources', 'routes', 'storage', 'storage/app', 'vendor', 'composer.json', 'composer.lock', 'VERSION'];
        foreach ($paths as $rel) {
            $full = base_path($rel);
            if (file_exists($full) && ! is_writable($full)) {
                return $rel;
            }
        }
        $root = $this->gitRoot();
        if ($root !== null) {
            foreach (['.git', '.git/index'] as $rel) {
                if (file_exists($root.'/'.$rel) && ! is_writable($root.'/'.$rel)) {
                    return $rel;
                }
            }
        }

        return null;
    }

    public function dir(): string
    {
        return storage_path('app/update');
    }

    public function backupDir(): string
    {
        return storage_path('app/backups');
    }

    /** Where the installed version number is read from after a checkout. Overridable for tests. */
    protected function versionFile(): string
    {
        return (string) config('signage.version_file', base_path('VERSION'));
    }

    /** A message when the version file of the checked out code does not equal the tag, else null. */
    public function versionMismatch(string $tag): ?string
    {
        $found = trim((string) @file_get_contents($this->versionFile()));
        $want = ltrim($tag, 'v');
        if ($found === $want) {
            return null;
        }

        return 'Release '.$tag.' contains the version file "'.($found === '' ? 'empty' : $found).'" instead of "'.$want.'", so the release itself is broken. Nothing was changed.';
    }

    public function isTag(string $tag): bool
    {
        return (bool) preg_match(self::TAG_PATTERN, $tag);
    }

    /**
     * Run git with an environment that works for the web user: a usable HOME, and this folder (and its parent) marked
     * safe for this command only, so "dubious ownership" does not block a repository owned by the deploy user.
     * Environment variables are used instead of -c because they are honoured for safe.directory (command scope).
     *
     * @param  list<string>  $args
     * @return array{code:int,out:string}
     */
    private function git(array $args, ?string $cwd, int $timeout): array
    {
        return $this->shell->run(array_merge(['git'], $args), $cwd, $timeout, $this->gitEnv());
    }

    /** @return array<string,string> */
    public function gitEnv(): array
    {
        $env = [
            'GIT_CONFIG_COUNT' => '2',
            'GIT_CONFIG_KEY_0' => 'safe.directory',
            'GIT_CONFIG_VALUE_0' => str_replace('\\', '/', base_path()),
            'GIT_CONFIG_KEY_1' => 'safe.directory',
            'GIT_CONFIG_VALUE_1' => str_replace('\\', '/', dirname(base_path())),
            'GIT_TERMINAL_PROMPT' => '0',
        ];
        $home = (string) (getenv('HOME') ?: '');
        if ($home === '' || ! is_dir($home) || ! is_writable($home)) {
            $dir = $this->dir().'/home';
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $env['HOME'] = $dir;
        }

        return $env;
    }

    /**
     * Find the git repository, and say precisely why not when git itself errors.
     *
     * @return array{root:?string,problem:?string,missing:bool} missing is true only when there really is no .git
     */
    public function gitDiagnosis(): array
    {
        $r = $this->git(['rev-parse', '--show-toplevel'], base_path(), 15);
        if ($r['code'] === 0 && $r['out'] !== '') {
            return ['root' => $r['out'], 'problem' => null, 'missing' => false];
        }
        $out = $r['out'];
        if (stripos($out, 'dubious ownership') !== false) {
            preg_match('/safe\.directory\s+[\'"]?([^\s\'"]+)/', $out, $m);
            $path = $m[1] ?? dirname(base_path());

            return ['root' => null, 'missing' => false, 'problem' => 'Git refuses to run for the web user here ("dubious ownership"). As root run: sudo git config --system --add safe.directory '.$path];
        }
        if (stripos($out, 'not a git repository') !== false) {
            return ['root' => null, 'missing' => true, 'problem' => 'This installation is not a git checkout.'];
        }
        if ($r['code'] === 127 || stripos($out, 'not found') !== false || (stripos($out, 'No such file') !== false && stripos($out, 'git') !== false)) {
            return ['root' => null, 'missing' => false, 'problem' => 'git is not installed or not in the web user\'s PATH.'];
        }
        if (stripos($out, 'permission denied') !== false || stripos($out, 'unable to access') !== false || stripos($out, 'HOME') !== false) {
            return ['root' => null, 'missing' => false, 'problem' => 'git cannot read its configuration or the .git folder as the web user ('.mb_substr(preg_replace('/\s+/', ' ', $out), 0, 140).'). Check the owner and permissions of .git and that HOME is readable.'];
        }

        return ['root' => null, 'missing' => false, 'problem' => 'git failed: '.mb_substr(preg_replace('/\s+/', ' ', $out), 0, 160)];
    }

    /** The repository root (the web folder may be a subfolder of it). Null when git cannot use it. */
    public function gitRoot(): ?string
    {
        return $this->gitDiagnosis()['root'];
    }

    /** @return list<array{name:string,ok:bool,detail:string,fatal:bool}> */
    public function preflight(bool $force = false): array
    {
        $checks = [];
        $add = function (string $name, bool $ok, string $detail, bool $fatal = true) use (&$checks) {
            $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail, 'fatal' => $fatal];
        };

        $git = $this->git(['--version'], base_path(), 15);
        $add('git available', $git['code'] === 0, $git['code'] === 0 ? $git['out'] : 'git is not installed or not in PATH', false);

        $diag = $git['code'] === 0 ? $this->gitDiagnosis() : ['root' => null, 'problem' => null, 'missing' => true];
        $root = $diag['root'];
        if ($root !== null) {
            $add('git checkout', true, 'Repository at '.$root, false);
        } elseif ($diag['missing']) {
            $add('git checkout', false, 'This folder is not a git checkout (a release download will be used instead)', false);
        } else {
            $add('git checkout', false, (string) $diag['problem'], true);
        }

        if ($root) {
            $st = $this->git(['status', '--porcelain', '--untracked-files=no'], $root, 30);
            $clean = $st['code'] === 0 && $st['out'] === '';
            $add('working tree clean', $clean || $force, $clean ? 'No local changes' : ($force ? 'Local changes found (ignored because of --force)' : 'There are uncommitted changes to tracked files. Commit or discard them first.'));

            $br = $this->git(['rev-parse', '--abbrev-ref', 'HEAD'], $root, 15);
            $branch = $br['out'];
            $okBranch = in_array($branch, ['main', 'HEAD'], true);
            $add('branch', $okBranch || $force, $okBranch ? ($branch === 'HEAD' ? 'Detached tag checkout' : 'main') : 'On branch "'.$branch.'". Updates run from main or a tag checkout.');
        }

        $composer = $this->shell->run($this->composerCmd(['--version']), base_path(), 30);
        $add('composer available', $composer['code'] === 0, $composer['code'] === 0 ? strtok($composer['out'], "\n") : 'Composer was not found (set SIGNAGE_COMPOSER_BIN to its path)');

        $free = @disk_free_space(base_path());
        $add('disk space', $free === false || $free > 300 * 1024 * 1024, $free === false ? 'Could not read free space' : round($free / 1048576).' MB free (300 MB needed)');

        foreach (['storage', 'storage/app', 'bootstrap/cache'] as $rel) {
            $path = base_path($rel);
            $add($rel.' writable', is_dir($path) && is_writable($path), is_writable($path) ? 'Writable' : 'Not writable by the web user');
        }
        $add('app folder writable', is_writable(base_path('app')) && is_writable(base_path('vendor')), is_writable(base_path('app')) ? 'Writable' : 'The web user cannot write the app folder (run the update as the deploy user instead)', false);

        return $checks;
    }

    /** True when every fatal check passes. */
    public function preflightOk(array $checks): bool
    {
        foreach ($checks as $c) {
            if ($c['fatal'] && ! $c['ok']) {
                return false;
            }
        }

        return true;
    }

    /** Whether the web button may start an update, and the reason if it may not. @return array{0:bool,1:?string} */
    public function webRunnable(): array
    {
        if (! $this->shell->canSpawn()) {
            return [false, 'The PHP functions that start programs (proc_open) are disabled on this server.'];
        }
        if (! function_exists('shell_exec') || in_array('shell_exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) {
            return [false, 'shell_exec is disabled on this server, so the update cannot run in the background.'];
        }
        $diag = $this->gitDiagnosis();
        if ($diag['root'] === null) {
            return [false, (string) $diag['problem']];
        }
        if (($bad = $this->firstUnwritablePath()) !== null) {
            return [false, 'The web user cannot write "'.$bad.'", so run php artisan signage:update as the deploy user.'];
        }
        if (! is_dir($this->dir()) && ! @mkdir($this->dir(), 0775, true) && ! is_dir($this->dir())) {
            return [false, 'The update status folder cannot be created.'];
        }

        return [true, null];
    }

    /** @return list<string> */
    public function manualCommands(string $tag = 'vX.Y.Z'): array
    {
        $backup = match (config('database.default')) {
            'mysql', 'mariadb' => 'mysqldump -u DB_USER -p DB_NAME > backup.sql',
            'pgsql' => 'pg_dump -U DB_USER DB_NAME > backup.sql',
            default => 'cp '.config('database.connections.sqlite.database').' storage/app/backups/backup-before-update.sqlite',
        };

        return [
            'cd '.base_path(),
            '# 1. back up the database',
            $backup,
            '# 2. get the release',
            'git fetch --tags',
            'git checkout '.$tag,
            '# 3. install dependencies, migrate and refresh caches',
            'composer install --no-dev -o',
            'php artisan migrate --force',
            'php artisan optimize:clear',
            'php artisan config:cache',
            'php artisan route:cache',
            'php artisan view:cache',
        ];
    }

    public function status(): array
    {
        $f = $this->dir().'/status.json';
        $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;

        return is_array($d) ? $d : ['state' => 'idle'];
    }

    /** Terminal step names are never a "failed step". */
    private const TERMINAL_STEPS = ['Finished', 'Stopped', 'Rolling back', 'Starting'];

    /** The record of the last successful update, or null. @return array{from:?string,target:string,finished_at:string}|null */
    public function lastUpdate(): ?array
    {
        $f = $this->dir().'/last.json';
        $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;

        return is_array($d) && ! empty($d['target']) && ! empty($d['finished_at']) ? $d : null;
    }

    /**
     * Whether a failed status document should be shown: only a failure of the current attempt. It is stale when it
     * is older than a day, older than the last successful update, or aimed at the version that is installed now.
     */
    public function isCurrentFailure(array $status, string $installed): bool
    {
        if (! in_array($status['state'] ?? '', ['failed', 'rolled_back'], true) || empty($status['finished_at'])) {
            return false;
        }
        $finished = \Illuminate\Support\Carbon::parse($status['finished_at']);
        if ($finished->lte(now()->subDay())) {
            return false;
        }
        if (ltrim((string) ($status['target'] ?? ''), 'v') === ltrim($installed, 'v') && $installed !== '') {
            return false;
        }
        $last = $this->lastUpdate();
        if ($last && $finished->lte(\Illuminate\Support\Carbon::parse($last['finished_at']))) {
            return false;
        }

        return true;
    }

    /**
     * Write a status document. The file is replaced as a whole; when it cannot be written (for example it is owned by
     * another user) it is deleted and recreated, and when even that fails the reason is thrown, never ignored.
     */
    private function writeStatusFile(array $doc): void
    {
        File::ensureDirectoryExists($this->dir());
        $f = $this->dir().'/status.json';
        $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($f, $json) !== false) {
            return;
        }
        @chmod($f, 0666);
        @unlink($f);
        if (@file_put_contents($f, $json) !== false) {
            $this->log('Note: status.json was not writable and was recreated.');

            return;
        }
        throw new \RuntimeException('The update status file '.$f.' cannot be written by this user. Fix the owner of storage/app/update (chown -R to the user that runs the update).');
    }

    /** Start a run with a fresh document: nothing from an earlier run (error, failed step, finish time) survives. */
    private function freshStatus(array $data): void
    {
        $this->writeStatusFile(array_merge(['state' => 'idle', 'step' => '', 'step_index' => 0, 'percent' => 0, 'message' => '', 'target' => null, 'from' => null, 'failed_step' => null, 'error' => null, 'secret' => null, 'started_at' => null, 'finished_at' => null], $data, ['updated_at' => now()->toIso8601String()]));
        $this->writePublicCopy();
    }

    public function logTail(int $lines = 60): string
    {
        $f = $this->dir().'/update.log';
        if (! is_file($f)) {
            return '';
        }
        $all = file($f, FILE_IGNORE_NEW_LINES) ?: [];

        return implode("\n", array_slice($all, -$lines));
    }

    private function setStatus(array $data): void
    {
        File::ensureDirectoryExists($this->dir());
        $cur = $this->status();
        $this->writeStatusFile(array_merge($cur, $data, ['updated_at' => now()->toIso8601String()]));
        $this->writePublicCopy();
    }

    /**
     * A copy of the public status under public/ for the moments the app itself is down (maintenance mode, composer
     * install). It holds only state, step, total, percent and message, never secrets or paths. Best effort.
     */
    private function writePublicCopy(): void
    {
        $p = $this->publicStatus();
        $copy = ['state' => $p['state'], 'step' => $p['step'], 'step_index' => $p['step_index'], 'total' => $p['total'], 'percent' => $p['percent'], 'message' => $p['message']];
        @file_put_contents(public_path('update-status.json'), json_encode($copy, JSON_UNESCAPED_SLASHES));
    }

    private function log(string $line): void
    {
        File::ensureDirectoryExists($this->dir());
        // Never write secrets: the log only holds step names and command output.
        file_put_contents($this->dir().'/update.log', '['.now()->format('H:i:s').'] '.$line."\n", FILE_APPEND);
    }

    /** Start the update in the background (web button). Returns the maintenance bypass secret. */
    public function startInBackground(string $tag, bool $backup = true): string
    {
        File::ensureDirectoryExists($this->dir());
        $secret = bin2hex(random_bytes(8));
        File::put($this->dir().'/update.log', '');
        $this->freshStatus(['state' => 'starting', 'target' => $tag, 'from' => config('signage.version'), 'step' => 'Starting', 'step_index' => 0, 'percent' => 0, 'message' => 'Starting the update...', 'failed_step' => null, 'error' => null, 'secret' => $secret, 'started_at' => now()->toIso8601String(), 'finished_at' => null]);
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';
        $args = ['artisan', 'signage:update', '--to='.$tag, '--secret='.$secret, '--force-web'];
        if (! $backup) {
            $args[] = '--no-backup';
        }
        $cmd = escapeshellarg($php).' '.implode(' ', array_map('escapeshellarg', $args));
        if (DIRECTORY_SEPARATOR === '\\') {
            pclose(popen('start /B "" '.$cmd.' > NUL 2>&1', 'r'));
        } else {
            shell_exec('cd '.escapeshellarg(base_path()).' && nohup '.$cmd.' > /dev/null 2>&1 &');
        }

        return $secret;
    }

    /**
     * Run the update synchronously. Returns true on success.
     */
    public function run(string $tag, bool $force = false, bool $backup = true, ?string $secret = null): bool
    {
        $secret ??= bin2hex(random_bytes(8));
        $from = (string) config('signage.version');
        $this->freshStatus(['state' => 'running', 'target' => $tag, 'from' => $from, 'step' => 'Checking the server', 'step_index' => 1, 'percent' => 0, 'message' => 'Step 1 of '.count(self::STEPS).': Checking the server...', 'failed_step' => null, 'error' => null, 'secret' => $secret, 'started_at' => $this->status()['started_at'] ?? now()->toIso8601String(), 'finished_at' => null]);
        $this->log('Update to '.$tag.' started (installed '.$from.')');

        if (! $this->isTag($tag)) {
            return $this->fail('"'.$tag.'" is not a release tag.');
        }

        $this->begin('preflight');
        $checks = $this->preflight($force);
        foreach ($checks as $c) {
            $this->log(($c['ok'] ? 'ok    ' : 'FAIL  ').$c['name'].': '.$c['detail']);
        }
        if (! $this->preflightOk($checks)) {
            return $this->fail('Preflight failed. Nothing was changed.');
        }

        $root = $this->gitRoot();
        $prevRef = null;
        if ($root) {
            $r = $this->git(['rev-parse', 'HEAD'], $root, 15);
            $prevRef = $r['code'] === 0 ? $r['out'] : null;
            $b = $this->git(['rev-parse', '--abbrev-ref', 'HEAD'], $root, 15);
            if ($b['code'] === 0 && $b['out'] !== 'HEAD') {
                $prevRef = $b['out'];
            }
        }

        $backupFile = null;
        if ($backup) {
            $this->begin('backup');
            [$ok, $info] = $this->backupDatabase();
            $this->log($ok ? 'Backup: '.$info : 'Backup failed: '.$info);
            if (! $ok) {
                return $this->fail('The database backup failed, so the update was stopped. '.$info);
            }
            $backupFile = $info;
        }

        $down = false;
        try {
            $this->begin('down');
            $this->artisan(['down', '--secret='.$secret, '--retry=60']);
            $down = true;

            if ($root) {
                $this->begin('fetch');
                $this->must($this->git(['fetch', '--tags', '--force', 'origin'], $root, 300), 'git fetch');
                $this->begin('checkout');
                $this->must($this->git(['checkout', '--force', $tag], $root, 120), 'git checkout '.$tag);
            } else {
                $this->begin('fetch');
                $this->applyZipball($tag);
                $this->begin('checkout');
            }

            // A release whose version file does not match its tag would leave the site on the old version number and offer the
            // same update again. Stop here, before composer and migrations, and let the normal rollback restore the previous version.
            if ($broken = $this->versionMismatch($tag)) {
                throw new \RuntimeException($broken);
            }

            $this->begin('composer');
            $this->must($this->shell->run($this->composerCmd(['install', '--no-dev', '--optimize-autoloader', '--no-interaction']), base_path(), 900), 'composer install');

            $this->begin('migrate');
            $this->must($this->artisan(['migrate', '--force']), 'migrate');

            $this->begin('caches');
            $this->must($this->artisan(['optimize:clear']), 'optimize:clear');
            // Rebuild in a fixed order before the app comes back up. A failure here rolls the update back.
            $this->must($this->artisan(['config:cache']), 'config:cache');
            $this->must($this->artisan(['route:cache']), 'route:cache');
            $this->must($this->artisan(['view:cache']), 'view:cache');

            $this->begin('up');
            $this->artisan(['up']);
            $down = false;
        } catch (\Throwable $e) {
            $this->log('ERROR: '.$e->getMessage());
            $this->rollback($root, $prevRef, $backupFile);
            if ($down) {
                $this->artisan(['up']);
            }

            return $this->fail($e->getMessage().' The previous version was restored.', 'rolled_back');
        }

        // Best effort: fetch the player APK of this release with the new code. A failure only warns.
        $this->begin('player');
        try {
            $f = $this->artisan(['signage:fetch-player']);
            $this->log($f['code'] === 0 ? 'Player APK: '.$f['out'] : 'Warning: the player APK was not fetched ('.mb_substr($f['out'], 0, 160).')');
        } catch (\Throwable $e) {
            $this->log('Warning: the player APK was not fetched.');
        }

        $this->pruneBackups();
        $this->log('Update finished. Now running '.$tag);
        $this->setStatus(['state' => 'done', 'error' => null, 'failed_step' => null, 'step' => 'Finished', 'step_index' => count(self::STEPS), 'percent' => 100, 'message' => 'Updated to '.$tag, 'finished_at' => now()->toIso8601String()]);

        @file_put_contents($this->dir().'/last.json', json_encode(['from' => $from, 'target' => $tag, 'finished_at' => now()->toIso8601String()]));

        return true;
    }

    private function fail(string $message, string $state = 'failed'): bool
    {
        $this->log($message);
        $cur = $this->status();
        $step = ($cur['step'] ?? null) === 'Rolling back' ? ($cur['failed_step'] ?? null) : ($cur['step'] ?? null);
        if (in_array($step, self::TERMINAL_STEPS, true)) {
            $step = null;
        }
        $this->setStatus(['state' => $state, 'error' => $message, 'failed_step' => $step, 'step' => 'Stopped', 'message' => $state === 'rolled_back' ? 'The update failed and the app was rolled back.' : 'The update stopped.', 'finished_at' => now()->toIso8601String()]);

        return false;
    }

    private function must(array $r, string $what): array
    {
        $this->log('$ '.$what.' (exit '.$r['code'].')');
        if ($r['out'] !== '') {
            $this->log(mb_substr($r['out'], -1500));
        }
        if ($r['code'] !== 0) {
            throw new \RuntimeException($what.' failed.');
        }

        return $r;
    }

    private function artisan(array $args): array
    {
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';

        return $this->shell->run(array_merge([$php, 'artisan'], $args, ['--no-interaction']), base_path(), 600);
    }

    private function composerCmd(array $args): array
    {
        $bin = (string) env('SIGNAGE_COMPOSER_BIN', 'composer');
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';
        $env = ['COMPOSER_ALLOW_SUPERUSER' => '1', 'COMPOSER_NO_INTERACTION' => '1'];
        // A composer.phar path is run through php; a plain command name is run directly.
        $cmd = str_ends_with($bin, '.phar') ? array_merge([$php, $bin], $args) : array_merge([$bin], $args);

        return $cmd;
    }

    private function rollback(?string $root, ?string $prevRef, ?string $backupFile): void
    {
        $this->log('Rolling back');
        $this->setStatus(['failed_step' => $this->status()['step'] ?? null, 'step' => 'Rolling back', 'message' => 'Something failed. Rolling back...']);
        if ($root && $prevRef) {
            $r = $this->git(['checkout', '--force', $prevRef], $root, 120);
            $this->log('git checkout '.$prevRef.' (exit '.$r['code'].')');
            $c = $this->shell->run($this->composerCmd(['install', '--no-dev', '--optimize-autoloader', '--no-interaction']), base_path(), 900);
            $this->log('composer install (exit '.$c['code'].')');
        }
        if ($backupFile && is_file($backupFile)) {
            $this->log($this->restoreDatabase($backupFile) ? 'Database restored from the backup' : 'The database could not be restored automatically. Backup file: '.$backupFile);
        }
        $this->artisan(['optimize:clear']);
    }

    /** @return array{0:bool,1:string} ok and the file path or an error message */
    public function backupDatabase(): array
    {
        File::ensureDirectoryExists($this->backupDir());
        $stamp = now()->format('Ymd-His');
        $conn = config('database.default');
        $cfg = config('database.connections.'.$conn);

        if ($conn === 'sqlite') {
            $src = $cfg['database'] ?? '';
            if ($src === ':memory:' || ! is_file($src)) {
                return [true, 'in-memory or missing sqlite database, nothing to copy'];
            }
            $dest = $this->backupDir().'/db-'.$stamp.'.sqlite';

            return @copy($src, $dest) ? [true, $dest] : [false, 'Could not copy the sqlite file.'];
        }
        if (in_array($conn, ['mysql', 'mariadb'], true)) {
            $dest = $this->backupDir().'/db-'.$stamp.'.sql';
            $r = $this->shell->run(['mysqldump', '-h', (string) $cfg['host'], '-P', (string) $cfg['port'], '-u', (string) $cfg['username'], '--single-transaction', '--result-file='.$dest, (string) $cfg['database']], base_path(), 600, ['MYSQL_PWD' => (string) $cfg['password']]);

            return $r['code'] === 0 ? [true, $dest] : [false, 'mysqldump failed: '.mb_substr($r['out'], 0, 300)];
        }
        if ($conn === 'pgsql') {
            $dest = $this->backupDir().'/db-'.$stamp.'.sql';
            $r = $this->shell->run(['pg_dump', '-h', (string) $cfg['host'], '-p', (string) $cfg['port'], '-U', (string) $cfg['username'], '-f', $dest, (string) $cfg['database']], base_path(), 600, ['PGPASSWORD' => (string) $cfg['password']]);

            return $r['code'] === 0 ? [true, $dest] : [false, 'pg_dump failed: '.mb_substr($r['out'], 0, 300)];
        }

        return [false, 'Backups are not supported for the "'.$conn.'" database. Use --no-backup after making your own.'];
    }

    private function restoreDatabase(string $file): bool
    {
        $conn = config('database.default');
        $cfg = config('database.connections.'.$conn);
        if ($conn === 'sqlite') {
            $dst = $cfg['database'] ?? '';

            return $dst !== '' && @copy($file, $dst);
        }
        if (in_array($conn, ['mysql', 'mariadb'], true)) {
            $r = $this->shell->run(['sh', '-c', 'mysql -h "$H" -P "$P" -u "$U" "$D" < "$F"'], base_path(), 600, ['H' => (string) $cfg['host'], 'P' => (string) $cfg['port'], 'U' => (string) $cfg['username'], 'D' => (string) $cfg['database'], 'F' => $file, 'MYSQL_PWD' => (string) $cfg['password']]);

            return $r['code'] === 0;
        }
        if ($conn === 'pgsql') {
            $r = $this->shell->run(['psql', '-h', (string) $cfg['host'], '-p', (string) $cfg['port'], '-U', (string) $cfg['username'], '-d', (string) $cfg['database'], '-f', $file], base_path(), 600, ['PGPASSWORD' => (string) $cfg['password']]);

            return $r['code'] === 0;
        }

        return false;
    }

    public function pruneBackups(int $keep = 5): void
    {
        $files = glob($this->backupDir().'/db-*') ?: [];
        rsort($files);
        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }

    /** Fallback for installs that are not a git checkout: download the release zip and copy it over the app. */
    private function applyZipball(string $tag): void
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required to update an install that is not a git checkout.');
        }
        $repo = trim((string) config('signage.update_repo'), '/');
        $zip = $this->dir().'/release.zip';
        $req = Http::timeout(120)->withHeaders(['User-Agent' => '1WAN-Signage-Updater'])->sink($zip);
        if ($t = config('signage.update_token')) {
            $req = $req->withToken((string) $t);
        }
        $res = $req->get('https://api.github.com/repos/'.$repo.'/zipball/'.$tag);
        if (! $res->ok()) {
            throw new \RuntimeException('Downloading the release failed (HTTP '.$res->status().').');
        }
        $tmp = $this->dir().'/extract';
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp);
        $z = new \ZipArchive;
        if ($z->open($zip) !== true) {
            throw new \RuntimeException('The downloaded release is not a valid zip file.');
        }
        $z->extractTo($tmp);
        $z->close();
        $artisan = collect(File::allFiles($tmp, true))->first(fn ($f) => $f->getFilename() === 'artisan' && substr_count($f->getRelativePathname(), '/') <= 2);
        if (! $artisan) {
            throw new \RuntimeException('The release zip does not contain the web application.');
        }
        $src = $artisan->getPath();
        $skip = ['.env', 'storage', 'vendor', '.git'];
        foreach (File::directories($src) as $d) {
            if (! in_array(basename($d), $skip, true)) {
                File::copyDirectory($d, base_path(basename($d)));
            }
        }
        foreach (File::files($src, true) as $f) {
            if (! in_array($f->getFilename(), $skip, true)) {
                File::copy($f->getPathname(), base_path($f->getFilename()));
            }
        }
        File::deleteDirectory($tmp);
        @unlink($zip);
    }
}
