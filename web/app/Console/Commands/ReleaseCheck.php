<?php

namespace App\Console\Commands;

use App\Services\Update\Shell;
use Illuminate\Console\Command;

class ReleaseCheck extends Command
{
    protected $signature = 'signage:release-check {tag : the release tag, for example v1.2.9} {--apk= : path of the APK that will be attached}';

    protected $description = 'Check that web/VERSION, the APK name and the working tree are right before tagging a release';

    public function handle(Shell $shell): int
    {
        $tag = (string) $this->argument('tag');
        $problems = [];

        if (! preg_match('/^v(\d+\.\d+\.\d+)$/', $tag, $m)) {
            $this->error('"'.$tag.'" is not a release tag like v1.2.9.');

            return self::FAILURE;
        }
        $version = trim((string) @file_get_contents(base_path('VERSION')));
        if ($version !== $m[1]) {
            $problems[] = 'web/VERSION is "'.$version.'" but the tag is '.$tag.'. Set web/VERSION to '.$m[1].' (Android-only releases need this too).';
        }

        $apk = (string) $this->option('apk');
        if ($apk === '') {
            $problems[] = 'Pass --apk=PATH for the player APK that will be attached.';
        } elseif (basename($apk) !== 'signage-player.apk') {
            $problems[] = 'The APK must be named exactly signage-player.apk (it is "'.basename($apk).'").';
        } elseif (! is_file($apk) || filesize($apk) < 1024) {
            $problems[] = 'The APK "'.$apk.'" does not exist or is empty.';
        }

        $st = $shell->run(['git', 'status', '--porcelain', '--untracked-files=no'], base_path(), 30);
        if ($st['code'] !== 0) {
            $problems[] = 'Could not read the git status.';
        } else {
            // Only changes that can end up in the web release count. Edits another thread keeps in player-android do not.
            $dirty = array_filter(explode("\n", $st['out']), fn ($l) => trim($l) !== '' && ! str_contains($l, 'player-android/'));
            if ($dirty) {
                $problems[] = 'The working tree has uncommitted changes to tracked files. Commit them first.';
            } elseif ($st['out'] !== '') {
                $this->warn('Uncommitted changes in player-android are ignored by this check.');
            }
        }

        if ($problems) {
            foreach ($problems as $p) {
                $this->error($p);
            }

            return self::FAILURE;
        }
        $this->info('Release check passed for '.$tag.'.');

        return self::SUCCESS;
    }
}
