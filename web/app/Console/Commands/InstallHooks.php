<?php

namespace App\Console\Commands;

use App\Services\Update\Shell;
use Illuminate\Console\Command;

class InstallHooks extends Command
{
    protected $signature = 'signage:install-hooks';

    protected $description = 'Enable the tracked git hooks (blocks pushing a release tag whose web/VERSION is wrong)';

    public function handle(Shell $shell): int
    {
        $root = $shell->run(['git', 'rev-parse', '--show-toplevel'], base_path(), 15);
        if ($root['code'] !== 0 || $root['out'] === '') {
            $this->error('This folder is not a git checkout.');

            return self::FAILURE;
        }
        if (! is_file($root['out'].'/scripts/hooks/pre-push')) {
            $this->error('scripts/hooks/pre-push was not found in '.$root['out'].'.');

            return self::FAILURE;
        }
        $r = $shell->run(['git', 'config', 'core.hooksPath', 'scripts/hooks'], $root['out'], 15);
        if ($r['code'] !== 0) {
            $this->error('git config failed.');

            return self::FAILURE;
        }
        $this->info('Hooks enabled: pushing a v* tag now checks web/VERSION.');

        return self::SUCCESS;
    }
}
