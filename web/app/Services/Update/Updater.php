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

    public function __construct(private Shell $shell) {}

    public function dir(): string
    {
        return storage_path('app/update');
    }

    public function backupDir(): string
    {
        return storage_path('app/backups');
    }

    public function isTag(string $tag): bool
    {
        return (bool) preg_match(self::TAG_PATTERN, $tag);
    }

    /** The repository root (the web folder may be a subfolder of it). Null when this is not a git checkout. */
    public function gitRoot(): ?string
    {
        $r = $this->shell->run(['git', 'rev-parse', '--show-toplevel'], base_path(), 15);

        return $r['code'] === 0 && $r['out'] !== '' ? $r['out'] : null;
    }

    /** @return list<array{name:string,ok:bool,detail:string,fatal:bool}> */
    public function preflight(bool $force = false): array
    {
        $checks = [];
        $add = function (string $name, bool $ok, string $detail, bool $fatal = true) use (&$checks) {
            $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail, 'fatal' => $fatal];
        };

        $git = $this->shell->run(['git', '--version'], base_path(), 15);
        $add('git available', $git['code'] === 0, $git['code'] === 0 ? $git['out'] : 'git is not installed or not in PATH', false);

        $root = $git['code'] === 0 ? $this->gitRoot() : null;
        $add('git checkout', $root !== null, $root ? 'Repository at '.$root : 'This folder is not a git checkout (a release download will be used instead)', false);

        if ($root) {
            $st = $this->shell->run(['git', 'status', '--porcelain', '--untracked-files=no'], $root, 30);
            $clean = $st['code'] === 0 && $st['out'] === '';
            $add('working tree clean', $clean || $force, $clean ? 'No local changes' : ($force ? 'Local changes found (ignored because of --force)' : 'There are uncommitted changes to tracked files. Commit or discard them first.'));

            $br = $this->shell->run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], $root, 15);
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
        if ($this->gitRoot() === null) {
            return [false, 'This installation is not a git checkout.'];
        }
        if (! is_writable(base_path('app')) || ! is_writable(base_path('vendor')) || ! is_writable(storage_path('app'))) {
            return [false, 'The web server user cannot write the application folder.'];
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
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;

        return is_array($d) ? $d : ['state' => 'idle'];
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
        file_put_contents($this->dir().'/status.json', json_encode(array_merge($cur, $data, ['updated_at' => now()->toIso8601String()]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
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
        $this->setStatus(['state' => 'starting', 'target' => $tag, 'from' => config('signage.version'), 'step' => 'Starting', 'error' => null, 'secret' => $secret, 'started_at' => now()->toIso8601String(), 'finished_at' => null]);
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
        $this->setStatus(['state' => 'running', 'target' => $tag, 'from' => $from, 'step' => 'Preflight', 'error' => null, 'secret' => $secret, 'started_at' => $this->status()['started_at'] ?? now()->toIso8601String(), 'finished_at' => null]);
        $this->log('Update to '.$tag.' started (installed '.$from.')');

        if (! $this->isTag($tag)) {
            return $this->fail('"'.$tag.'" is not a release tag.');
        }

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
            $r = $this->shell->run(['git', 'rev-parse', 'HEAD'], $root, 15);
            $prevRef = $r['code'] === 0 ? $r['out'] : null;
            $b = $this->shell->run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], $root, 15);
            if ($b['code'] === 0 && $b['out'] !== 'HEAD') {
                $prevRef = $b['out'];
            }
        }

        $backupFile = null;
        if ($backup) {
            $this->setStatus(['step' => 'Backing up the database']);
            [$ok, $info] = $this->backupDatabase();
            $this->log($ok ? 'Backup: '.$info : 'Backup failed: '.$info);
            if (! $ok) {
                return $this->fail('The database backup failed, so the update was stopped. '.$info);
            }
            $backupFile = $info;
        }

        $down = false;
        try {
            $this->setStatus(['step' => 'Maintenance mode on']);
            $this->artisan(['down', '--secret='.$secret, '--retry=60']);
            $down = true;

            if ($root) {
                $this->setStatus(['step' => 'Fetching release']);
                $this->must($this->shell->run(['git', 'fetch', '--tags', '--force', 'origin'], $root, 300), 'git fetch');
                $this->must($this->shell->run(['git', 'checkout', '--force', $tag], $root, 120), 'git checkout '.$tag);
            } else {
                $this->setStatus(['step' => 'Downloading release']);
                $this->applyZipball($tag);
            }

            $this->setStatus(['step' => 'Installing dependencies']);
            $this->must($this->shell->run($this->composerCmd(['install', '--no-dev', '--optimize-autoloader', '--no-interaction']), base_path(), 900), 'composer install');

            $this->setStatus(['step' => 'Migrating the database']);
            $this->must($this->artisan(['migrate', '--force']), 'migrate');

            $this->setStatus(['step' => 'Refreshing caches']);
            $this->must($this->artisan(['optimize:clear']), 'optimize:clear');
            // Rebuild in a fixed order before the app comes back up. A failure here rolls the update back.
            $this->must($this->artisan(['config:cache']), 'config:cache');
            $this->must($this->artisan(['route:cache']), 'route:cache');
            $this->must($this->artisan(['view:cache']), 'view:cache');

            $this->setStatus(['step' => 'Maintenance mode off']);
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
        try {
            $f = $this->artisan(['signage:fetch-player']);
            $this->log($f['code'] === 0 ? 'Player APK: '.$f['out'] : 'Warning: the player APK was not fetched ('.mb_substr($f['out'], 0, 160).')');
        } catch (\Throwable $e) {
            $this->log('Warning: the player APK was not fetched.');
        }

        $this->pruneBackups();
        $this->log('Update finished. Now running '.$tag);
        $this->setStatus(['state' => 'done', 'step' => 'Finished', 'finished_at' => now()->toIso8601String()]);

        return true;
    }

    private function fail(string $message, string $state = 'failed'): bool
    {
        $this->log($message);
        $this->setStatus(['state' => $state, 'error' => $message, 'step' => 'Stopped', 'finished_at' => now()->toIso8601String()]);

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
        $this->setStatus(['step' => 'Rolling back']);
        if ($root && $prevRef) {
            $r = $this->shell->run(['git', 'checkout', '--force', $prevRef], $root, 120);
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
