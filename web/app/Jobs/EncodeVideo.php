<?php

namespace App\Jobs;

use App\Models\MediaFile;
use App\Models\Playlist;
use App\Services\BroadcastDispatcher;
use App\Services\EncodeFailed;
use App\Services\VideoEncoder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Encodes one uploaded video in the background. Runs on the normal queue worker (see the README), so the upload
 * request returns at once. Only one worker encodes a given file at a time.
 */
class EncodeVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** Long videos take a while at the medium preset. */
    public int $timeout = 7200;

    public function __construct(public int $fileId)
    {
    }

    public function handle(VideoEncoder $encoder, BroadcastDispatcher $dispatcher): void
    {
        $file = MediaFile::find($this->fileId);
        if (! $file || $file->kind !== 'video' || $file->playback_status === MediaFile::READY) {
            return;
        }

        $lock = Cache::lock('encode-video-'.$file->id, 7300);
        if (! $lock->get()) {
            return;
        }

        try {
            $file->forceFill(['playback_status' => MediaFile::PROCESSING, 'playback_error' => null])->save();
            $encoder->process($file);
        } catch (EncodeFailed $e) {
            $encoder->markFailed($file, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);
            $encoder->markFailed($file, 'Encoding stopped unexpectedly. The original is kept. Check the server log.');
        } finally {
            $lock->release();
        }

        if ($file->fresh()?->playback_status === MediaFile::READY) {
            foreach (Playlist::whereIn('id', $encoder->playlistIdsUsing($file))->get() as $playlist) {
                $dispatcher->playlistChanged($playlist);
            }
        }
    }

    /** Called when the worker stops the job (for example at the timeout). */
    public function failed(?\Throwable $e): void
    {
        MediaFile::whereKey($this->fileId)
            ->where('playback_status', MediaFile::PROCESSING)
            ->update([
                'playback_status' => MediaFile::FAILED,
                'playback_error' => 'Encoding did not finish. The original is kept. Try Encode again.',
            ]);
    }
}
