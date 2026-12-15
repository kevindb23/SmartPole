<?php

namespace Tests\Feature;

use App\Models\MediaFile;
use App\Models\User;

class EncodingQueueTest extends FeatureTestCase
{
    private function video(User $account, string $name, string $status, array $attrs = []): MediaFile
    {
        return $this->mediaFile($account, array_merge([
            'name' => $name,
            'playback_status' => $status,
            'playback_path' => $status === MediaFile::READY ? 'player/'.$name.'.mp4' : null,
            'playback_size' => null,
            'playback_sha256' => null,
            'playback_error' => $status === MediaFile::FAILED ? 'FFmpeg could not encode this file' : null,
        ], $attrs));
    }

    public function test_queue_lists_waiting_encoding_and_failed_videos_with_the_error(): void
    {
        $o = $this->owner();
        $this->video($o, 'waiting.mp4', MediaFile::PENDING);
        $this->video($o, 'busy.mp4', MediaFile::PROCESSING);
        $this->video($o, 'broken.mp4', MediaFile::FAILED);
        $old = $this->video($o, 'done-long-ago.mp4', MediaFile::READY);
        MediaFile::whereKey($old->id)->update(['updated_at' => now()->subHours(2)]);

        $data = $this->actingAs($o)->getJson(route('files.queue'))->assertOk()->json();

        $names = array_column($data['items'], 'name');
        $this->assertSame(['busy.mp4', 'waiting.mp4', 'broken.mp4'], $names, 'processing first, then waiting, then failed; old ready items are left out');
        $failed = collect($data['items'])->firstWhere('name', 'broken.mp4');
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('FFmpeg could not encode this file', $failed['error']);
        $this->assertNull(collect($data['items'])->firstWhere('name', 'waiting.mp4')['error']);
        $this->assertSame(['processing' => 1, 'pending' => 1, 'failed' => 1], $data['counts']);
        $this->assertArrayHasKey('checked_at', $data);
    }

    public function test_queue_includes_videos_that_became_ready_in_the_last_hour(): void
    {
        $o = $this->owner();
        $recent = $this->video($o, 'just-ready.mp4', MediaFile::READY);
        $old = $this->video($o, 'old-ready.mp4', MediaFile::READY);
        MediaFile::whereKey($old->id)->update(['updated_at' => now()->subHours(2)]);

        $items = $this->actingAs($o)->getJson(route('files.queue'))->assertOk()->json('items');

        $this->assertSame(['just-ready.mp4'], array_column($items, 'name'));
        $this->assertSame('ready', $items[0]['status']);
        $this->assertNull($items[0]['error']);
        $this->assertSame($recent->id, $items[0]['id']);
    }

    public function test_queue_ignores_images_audio_and_other_accounts(): void
    {
        $o = $this->owner();
        $this->mediaFile($o, ['name' => 'a.png', 'kind' => 'image', 'extension' => 'png', 'mime' => 'image/png', 'playback_status' => null]);
        $this->video($o, 'mine.mp4', MediaFile::PENDING);
        $other = $this->owner();
        $this->video($other, 'theirs.mp4', MediaFile::PENDING);

        $items = $this->actingAs($o)->getJson(route('files.queue'))->assertOk()->json('items');

        $this->assertSame(['mine.mp4'], array_column($items, 'name'));
    }

    public function test_queue_shows_the_folder_name_and_an_empty_list(): void
    {
        $o = $this->owner();
        $empty = $this->actingAs($o)->getJson(route('files.queue'))->assertOk()->json();
        $this->assertSame([], $empty['items']);
        $this->assertSame(['processing' => 0, 'pending' => 0, 'failed' => 0], $empty['counts']);

        $folder = \App\Models\Folder::create(['account_id' => $o->accountId(), 'name' => 'Adverts', 'parent_id' => null]);
        $this->video($o, 'in-folder.mp4', MediaFile::PENDING, ['folder_id' => $folder->id]);
        $item = $this->actingAs($o)->getJson(route('files.queue'))->json('items.0');
        $this->assertSame('Adverts', $item['folder']);
    }

    public function test_queue_reports_a_missing_worker_when_videos_wait(): void
    {
        $o = $this->owner();
        $this->video($o, 'waiting.mp4', MediaFile::PENDING);
        \Illuminate\Support\Facades\Cache::forget(\App\Support\EncodingWorker::HEARTBEAT_KEY);

        $data = $this->actingAs($o)->getJson(route('files.queue'))->assertOk()->json();
        $this->assertFalse($data['worker']['running']);
        $this->assertNull($data['worker']['last_seen']);

        \Illuminate\Support\Facades\Cache::put(\App\Support\EncodingWorker::HEARTBEAT_KEY, now()->timestamp, now()->addMinutes(10));
        $this->assertTrue($this->actingAs($o)->getJson(route('files.queue'))->json('worker.running'));
    }

    public function test_worker_counts_as_running_while_a_video_is_encoding(): void
    {
        $now = 1_000_000;
        $this->assertFalse(\App\Support\EncodingWorker::running(false, null, $now));
        $this->assertFalse(\App\Support\EncodingWorker::running(false, $now - 300, $now));
        $this->assertTrue(\App\Support\EncodingWorker::running(false, $now - 30, $now));
        $this->assertTrue(\App\Support\EncodingWorker::running(true, null, $now));
    }

    public function test_queue_passes_on_a_missing_ffmpeg_message(): void
    {
        $o = $this->owner();
        \Illuminate\Support\Facades\Cache::forget('signage.encoder-check');
        $this->app->instance(\App\Services\VideoEncoder::class, new class(app(\App\Services\FileStorage::class)) extends \App\Services\VideoEncoder {
            public function unavailable(): ?string { return 'FFmpeg was not found. Install FFmpeg.'; }
        });

        $data = $this->actingAs($o)->getJson(route('files.queue'))->assertOk()->json();
        $this->assertSame('FFmpeg was not found. Install FFmpeg.', $data['encoder_error']);
    }

    public function test_a_stuck_encode_is_marked_and_can_be_retried_by_a_manager(): void
    {
        $o = $this->owner();
        $stuck = $this->video($o, 'stuck.mp4', MediaFile::PROCESSING);
        MediaFile::whereKey($stuck->id)->update(['updated_at' => now()->subHours(3)]);
        $live = $this->video($o, 'live.mp4', MediaFile::PROCESSING);
        $failed = $this->video($o, 'failed.mp4', MediaFile::FAILED);

        $items = collect($this->actingAs($o)->getJson(route('files.queue'))->assertOk()->json('items'))->keyBy('name');
        $this->assertSame('stuck', $items['stuck.mp4']['status']);
        $this->assertStringContainsString('stopped part way', $items['stuck.mp4']['error']);
        $this->assertSame(route('files.encode', $stuck), $items['stuck.mp4']['encode_url']);
        $this->assertSame('processing', $items['live.mp4']['status']);
        $this->assertNull($items['live.mp4']['encode_url']);
        $this->assertSame(route('files.encode', $failed), $items['failed.mp4']['encode_url']);

        \Illuminate\Support\Facades\Bus::fake();
        $this->actingAs($o)->post($items['stuck.mp4']['encode_url'])->assertRedirect();
        $this->assertSame(MediaFile::PENDING, $stuck->fresh()->playback_status);
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\EncodeVideo::class);
    }

    public function test_a_viewer_without_file_rights_sees_no_retry_button(): void
    {
        $o = $this->owner();
        $this->video($o, 'failed.mp4', MediaFile::FAILED);
        $viewer = $this->subUser($o, []);

        $items = $this->actingAs($viewer)->getJson(route('files.queue'))->assertOk()->json('items');
        $this->assertSame('failed', $items[0]['status']);
        $this->assertNull($items[0]['encode_url']);
    }

    public function test_a_stuck_encode_does_not_count_as_a_running_worker(): void
    {
        $o = $this->owner();
        $stuck = $this->video($o, 'stuck.mp4', MediaFile::PROCESSING);
        MediaFile::whereKey($stuck->id)->update(['updated_at' => now()->subHours(3)]);
        \Illuminate\Support\Facades\Cache::forget(\App\Support\EncodingWorker::HEARTBEAT_KEY);

        $this->assertFalse($this->actingAs($o)->getJson(route('files.queue'))->json('worker.running'));
    }

    public function test_queue_needs_a_signed_in_user(): void
    {
        $this->getJson(route('files.queue'))->assertUnauthorized();
    }

    public function test_files_page_has_the_queue_button_and_dialog(): void
    {
        $o = $this->owner();
        $this->video($o, 'waiting.mp4', MediaFile::PENDING);

        $html = $this->actingAs($o)->get(route('files.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-open="dlg-queue"', $html);
        $this->assertStringContainsString('Encoding queue', $html);
        $this->assertStringContainsString('id="dlg-queue"', $html);
        $this->assertStringContainsString('data-queue-url="'.route('files.queue').'"', $html);
        $this->assertStringContainsString('/js/files.js', $html);
    }

    public function test_queue_dialog_text_is_at_least_16px_and_flat(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        preg_match_all('/\.queue-[\w .-]+\{([^}]*)\}/', $css, $rules);
        $this->assertNotEmpty($rules[1]);
        foreach ($rules[1] as $body) {
            if (preg_match('/font-size:\s*([\d.]+)px/', $body, $m)) {
                $this->assertGreaterThanOrEqual(16, (float) $m[1], 'queue text below 16px: '.trim($body));
            }
        }
        $this->assertStringNotContainsString('gradient', strtolower(implode(' ', $rules[1])));
        $this->assertStringNotContainsString('border:', strtolower(implode(' ', $rules[1])));
        $this->assertStringNotContainsString('background', strtolower(implode(' ', $rules[1])));

        $js = file_get_contents(public_path('js/files.js'));
        $this->assertStringContainsString("'dlg-queue'", $js);
        $this->assertStringContainsString('setInterval(load, 3000)', $js);
        $this->assertStringNotContainsString('innerHTML', substr($js, strpos($js, '// Encoding queue dialog')));
    }
}
