<?php

namespace App\Console\Commands;

use App\Jobs\EncodeVideo;
use App\Models\MediaFile;
use Illuminate\Console\Command;

class EncodePending extends Command
{
    protected $signature = 'signage:encode-pending';

    protected $description = 'Queue the player copy of every video that is still waiting for encoding (for example videos uploaded before encoding existed)';

    public function handle(): int
    {
        $count = 0;
        MediaFile::where('kind', 'video')->where('playback_status', MediaFile::PENDING)->orderBy('id')
            ->each(function (MediaFile $file) use (&$count) {
                EncodeVideo::dispatch($file->id);
                $count++;
            });

        $this->info($count.' video(s) queued. They are encoded by the queue worker: run php artisan queue:work, or let the cron job in the README do it.');

        return self::SUCCESS;
    }
}
