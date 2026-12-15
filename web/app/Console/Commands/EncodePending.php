<?php

namespace App\Console\Commands;

use App\Jobs\EncodeVideo;
use App\Models\MediaFile;
use App\Services\FileStorage;
use App\Services\VideoEncoder;
use Illuminate\Console\Command;

class EncodePending extends Command
{
    protected $signature = 'signage:encode-pending {--all : Encode every video again from its original, for example after changing SIGNAGE_MAX_HEIGHT}';

    protected $description = 'Queue the player copy of every video that is still waiting for encoding (for example videos uploaded before encoding existed)';

    public function handle(VideoEncoder $encoder, FileStorage $storage): int
    {
        $count = 0;
        MediaFile::where('kind', 'video')->where('playback_status', MediaFile::PENDING)->orderBy('id')
            ->each(function (MediaFile $file) use (&$count) {
                EncodeVideo::dispatch($file->id);
                $count++;
            });

        // A ready copy made under an older player profile (for example 1080p) is encoded again.
        // Until the new copy is ready, players get the original, as they do for any waiting video.
        $again = 0;
        MediaFile::where('kind', 'video')->where('playback_status', MediaFile::READY)->whereNotNull('playback_path')->orderBy('id')
            ->each(function (MediaFile $file) use ($encoder, $storage, &$again) {
                $path = $storage->disk()->path($file->playback_path);
                $probe = is_file($path) ? $encoder->probe($path) : null;
                if (! $this->option('all') && $probe && $encoder->matchesProfile($probe, $path)) {
                    return;
                }
                $file->forceFill(['playback_status' => MediaFile::PENDING, 'playback_error' => null])->save();
                EncodeVideo::dispatch($file->id);
                $again++;
            });

        $this->info($count.' video(s) queued and '.$again.' ready copy(ies) re-encoded for the current player profile. They are encoded by the queue worker: run php artisan queue:work, or let the cron job in the README do it.');

        return self::SUCCESS;
    }
}
