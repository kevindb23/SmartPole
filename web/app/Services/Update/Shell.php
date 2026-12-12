<?php

namespace App\Services\Update;

use Symfony\Component\Process\Process;

/** Thin wrapper around process execution so tests can replace it. Arguments are always passed as an array (no shell). */
class Shell
{
    /** @return array{code:int,out:string} */
    public function run(array $command, ?string $cwd = null, int $timeout = 600, array $env = []): array
    {
        try {
            $p = new Process($command, $cwd ?? base_path(), $env ?: null, null, $timeout);
            $p->run();

            return ['code' => $p->getExitCode() ?? 1, 'out' => trim($p->getOutput().$p->getErrorOutput())];
        } catch (\Throwable $e) {
            return ['code' => 127, 'out' => $e->getMessage()];
        }
    }

    public function canSpawn(): bool
    {
        if (! function_exists('proc_open')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return ! in_array('proc_open', $disabled, true);
    }
}
