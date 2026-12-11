<?php

namespace App\Console\Commands;

use App\Models\MediaFile;
use App\Services\MediaStore;
use Illuminate\Console\Command;

/**
 * Direct uploads PUT the bytes before the database row exists. An upload that is never completed (tab closed,
 * rejected content) leaves an object without a row. This removes such objects older than --hours.
 * (A bucket lifecycle rule cannot do this: it cannot tell a pending object from a valid one.)
 */
class PruneOrphanMedia extends Command
{
    protected $signature = 'media:prune-orphans {--hours=24 : only objects older than this} {--dry-run : list, do not delete}';

    protected $description = 'Delete uploaded media objects that have no database row';

    public function handle(MediaStore $store): int
    {
        $disk = $store->disk();
        $cutoff = now()->subHours(max(1, (int) $this->option('hours')))->getTimestamp();
        $known = MediaFile::query()->pluck('path')->flip();
        $removed = 0;
        foreach ($disk->getDriver()->listContents('', true) as $item) {
            if (! $item->isFile() || ! preg_match('#^\d+/[0-9a-f-]{36}$#', $item->path())) {
                continue; // only <account>/<uuid> objects are ours to judge
            }
            if (isset($known[$item->path()]) || ($item->lastModified() ?? PHP_INT_MAX) > $cutoff) {
                continue;
            }
            $this->line(($this->option('dry-run') ? 'would delete ' : 'deleting ').$item->path());
            if (! $this->option('dry-run')) {
                $store->delete($item->path());
            }
            $removed++;
        }
        $this->info($removed.' orphan object(s) '.($this->option('dry-run') ? 'found' : 'deleted').'.');

        return self::SUCCESS;
    }
}
