<?php

namespace App\Console\Commands;

use App\Services\Update\UpdateChecker;
use App\Services\Update\Updater;
use App\Support\Semver;
use Illuminate\Console\Command;

class SignageUpdate extends Command
{
    protected $signature = 'signage:update
        {--check : Only report the installed and latest version}
        {--to= : Release tag to install (default: the latest release)}
        {--force : Skip the branch and clean working tree checks}
        {--no-backup : Do not back up the database first}
        {--secret= : Maintenance mode bypass secret (used by the web button)}
        {--rollback : Roll back to the version that was installed before the last update}
        {--force-web : Internal: started from the web page}';

    protected $description = 'Check for a new 1WAN Signage release and install it (backup, maintenance mode, fetch, composer, migrate, rollback on failure)';

    public function handle(UpdateChecker $checker, Updater $updater): int
    {
        if ($this->option('rollback')) {
            if ($problem = $updater->rollbackProblem()) {
                $this->error($problem.' Nothing was changed.');

                return self::FAILURE;
            }
            $ok = $updater->runRollback($this->option('secret') ?: null);
            $this->line($updater->logTail(25));

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        $result = $checker->check(true, false);
        $installed = $result['installed'];

        if ($this->option('check')) {
            $this->line('Installed: '.$installed);
            $this->line('Latest:    '.($result['latest'] ?? 'unknown'));
            if ($result['status'] === 'error') {
                $this->error('Could not check: '.$result['message']);

                return self::FAILURE;
            }
            if ($result['status'] === 'update_available' && ! empty($result['broken'])) {
                $this->error('The latest release '.$result['release']['tag'].' is broken (version file "'.$result['tag_version'].'"). Do not update to it.');

                return self::FAILURE;
            }
            $this->line($result['status'] === 'update_available' ? 'An update is available: '.$result['release']['tag'].' ('.$result['release']['url'].')' : 'You are up to date.');

            return self::SUCCESS;
        }

        $tag = (string) $this->option('to');
        if ($tag === '') {
            if ($result['status'] === 'error') {
                $this->error('Could not look up the latest release: '.$result['message']);

                return self::FAILURE;
            }
            if ($result['status'] !== 'update_available') {
                $this->info('Already up to date ('.$installed.').');

                return self::SUCCESS;
            }
            if (! empty($result['broken'])) {
                $this->error('Release '.$result['release']['tag'].' is broken: its version file says "'.$result['tag_version'].'". Nothing was changed. Wait for a fixed release.');

                return self::FAILURE;
            }
            $tag = $result['release']['tag'];
        }
        if (! $updater->isTag($tag)) {
            $this->error('"'.$tag.'" is not a release tag such as v1.2.0.');

            return self::FAILURE;
        }
        if (! $this->option('force-web') && Semver::isValid($installed) && Semver::compare($tag, $installed) < 0 && ! $this->option('force')) {
            $this->error($tag.' is older than the installed '.$installed.'. Use --force to downgrade.');

            return self::FAILURE;
        }

        $ok = $updater->run($tag, (bool) $this->option('force'), ! $this->option('no-backup'), $this->option('secret') ?: null);
        $this->line($updater->logTail(25));

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
