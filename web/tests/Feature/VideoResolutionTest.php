<?php

namespace Tests\Feature;

use App\Jobs\EncodeVideo;
use App\Models\MediaFile;
use App\Models\User;
use App\Services\VideoEncoder;
use Illuminate\Support\Facades\Bus;

/** Choosing the resolution of a video's player copy, and keeping the copy screens have while a new one is made. */
class VideoResolutionTest extends FeatureTestCase
{
    private function video(User $o, array $attrs = []): MediaFile
    {
        return $this->mediaFile($o, array_merge([
            'name' => 'clip.mp4',
            'kind' => 'video',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'playback_status' => MediaFile::READY,
            'playback_path' => 'player/clip.play.mp4',
            'playback_size' => 1234,
            'playback_sha256' => str_repeat('a', 64),
            'playback_height' => 1080,
        ], $attrs));
    }

    public function test_choosing_a_resolution_queues_a_new_copy_and_keeps_the_current_one(): void
    {
        Bus::fake();
        $o = $this->owner();
        $file = $this->video($o);

        $this->actingAs($o)->post(route('files.resolution', $file), ['resolution' => 720])->assertRedirect();

        $file->refresh();
        $this->assertSame(720, $file->player_max_height);
        $this->assertSame(MediaFile::PENDING, $file->playback_status);
        $this->assertSame('player/clip.play.mp4', $file->playback_path, 'the current copy stays in use until the new one is ready');
        $this->assertSame(1234, (int) $file->playback_size);
        Bus::assertDispatched(EncodeVideo::class, fn ($job) => $job->fileId === $file->id);
    }

    public function test_only_the_listed_resolutions_are_accepted(): void
    {
        Bus::fake();
        $o = $this->owner();
        $file = $this->video($o);

        $this->actingAs($o)->post(route('files.resolution', $file), ['resolution' => 999])->assertRedirect();

        $file->refresh();
        $this->assertNull($file->player_max_height);
        $this->assertSame(MediaFile::READY, $file->playback_status);
        Bus::assertNotDispatched(EncodeVideo::class);
    }

    public function test_choosing_the_resolution_already_in_use_does_nothing(): void
    {
        Bus::fake();
        $o = $this->owner();
        $file = $this->video($o, ['player_max_height' => 480, 'playback_height' => 480]);

        $this->actingAs($o)->post(route('files.resolution', $file), ['resolution' => 480])->assertRedirect();

        $this->assertSame(MediaFile::READY, $file->fresh()->playback_status);
        Bus::assertNotDispatched(EncodeVideo::class);
    }

    public function test_a_saved_choice_is_not_treated_as_done_while_the_copy_has_another_height(): void
    {
        Bus::fake();
        $o = $this->owner();
        // The choice was saved as 720 but the copy on disk is still 1080 (the encode did not happen).
        $file = $this->video($o, ['player_max_height' => 720, 'playback_height' => 1080]);

        $this->actingAs($o)->post(route('files.resolution', $file), ['resolution' => 720])->assertRedirect();

        $file->refresh();
        $this->assertSame(MediaFile::PENDING, $file->playback_status);
        Bus::assertDispatched(EncodeVideo::class, fn ($job) => $job->fileId === $file->id);
    }

    public function test_a_video_being_encoded_cannot_be_changed_at_the_same_moment(): void
    {
        Bus::fake();
        $o = $this->owner();
        $file = $this->video($o, ['playback_status' => MediaFile::PROCESSING]);

        $this->actingAs($o)->post(route('files.resolution', $file), ['resolution' => 360])->assertRedirect();

        $this->assertNull($file->fresh()->player_max_height);
        Bus::assertNotDispatched(EncodeVideo::class);
    }

    public function test_a_viewer_without_file_rights_cannot_choose_a_resolution(): void
    {
        Bus::fake();
        $o = $this->owner();
        $file = $this->video($o);
        $viewer = $this->subUser($o, []);

        $this->actingAs($viewer)->post(route('files.resolution', $file), ['resolution' => 360])->assertForbidden();

        $this->assertNull($file->fresh()->player_max_height);
        Bus::assertNotDispatched(EncodeVideo::class);
    }

    public function test_a_video_with_a_player_copy_stays_usable_while_a_new_one_is_made(): void
    {
        $o = $this->owner();

        $this->assertTrue($this->video($o, ['playback_status' => MediaFile::PENDING])->usableForPlayers());
        $this->assertTrue($this->video($o, ['playback_status' => MediaFile::PROCESSING])->usableForPlayers());
        $this->assertTrue($this->video($o, ['playback_status' => MediaFile::FAILED])->usableForPlayers());
        $this->assertFalse($this->video($o, ['playback_status' => MediaFile::PENDING, 'playback_path' => null])->usableForPlayers(), 'a new upload has no copy yet');
    }

    public function test_a_failed_re_encode_keeps_the_copy_that_screens_have(): void
    {
        $o = $this->owner();
        $file = $this->video($o, ['playback_status' => MediaFile::PROCESSING, 'player_max_height' => 360]);

        app(VideoEncoder::class)->markFailed($file, 'FFmpeg could not encode this file.');

        $file->refresh();
        $this->assertSame(MediaFile::FAILED, $file->playback_status);
        $this->assertSame('player/clip.play.mp4', $file->playback_path);
        $this->assertStringContainsString('The previous copy is still in use.', $file->playback_error);
        $this->assertTrue($file->usableForPlayers());
    }

    public function test_a_failed_first_encode_has_no_copy(): void
    {
        $o = $this->owner();
        $file = $this->video($o, ['playback_status' => MediaFile::PROCESSING, 'playback_path' => null, 'playback_size' => null, 'playback_sha256' => null, 'playback_height' => null]);

        app(VideoEncoder::class)->markFailed($file, 'FFmpeg was not found.');

        $this->assertSame(MediaFile::FAILED, $file->fresh()->playback_status);
        $this->assertFalse($file->fresh()->usableForPlayers());
    }

    public function test_the_size_is_scaled_down_to_the_chosen_resolution_and_never_up(): void
    {
        $e = app(VideoEncoder::class);

        $this->assertSame([1280, 720], $e->targetSize(1920, 1080, 720));
        $this->assertSame([640, 360], $e->targetSize(1920, 1080, 360));
        $this->assertSame([852, 480], $e->targetSize(1920, 1080, 480));
        $this->assertSame([1920, 1080], $e->targetSize(3840, 2160, 1080));
        $this->assertSame([720, 1280], $e->targetSize(1080, 1920, 720), 'portrait keeps its orientation');
        $this->assertSame([640, 360], $e->targetSize(640, 360, 720), 'a smaller video is not scaled up');
    }

    public function test_old_boxes_choice_is_queued_and_a_copy_made_without_it_is_not_already_set(): void
    {
        Bus::fake();
        $o = $this->owner();
        $file = $this->video($o, ['player_max_height' => 720, 'playback_height' => 720]);

        $this->actingAs($o)->post(route('files.resolution', $file), ['resolution' => 720, 'legacy' => 1])->assertRedirect();

        $file->refresh();
        $this->assertTrue($file->player_legacy_level);
        $this->assertSame(MediaFile::PENDING, $file->playback_status);
        Bus::assertDispatched(EncodeVideo::class);
    }

    public function test_the_old_boxes_flag_is_part_of_what_counts_as_already_set(): void
    {
        Bus::fake();
        $o = $this->owner();
        $file = $this->video($o, ['player_max_height' => 720, 'playback_height' => 720, 'playback_legacy_level' => false]);

        $this->actingAs($o)->post(route('files.resolution', $file), ['resolution' => 720, 'legacy' => 1])->assertRedirect();

        $this->assertSame(MediaFile::PENDING, $file->fresh()->playback_status, 'a copy without the old-boxes level is not the same choice');
        Bus::assertDispatched(EncodeVideo::class);
    }

    public function test_old_boxes_and_360p_declare_level_2_1_and_the_standard_level_is_kept_otherwise(): void
    {
        $e = app(VideoEncoder::class);
        $probe = ['streams' => [['codec_type' => 'video', 'width' => 1280, 'height' => 720, 'avg_frame_rate' => '30/1']]];
        $level = fn (array $args) => $args[array_search('-level:v', $args, true) + 1];

        $this->assertSame('2.1', $level($e->arguments('in.mp4', 'out.mp4', $probe, 720, true)), 'old boxes');
        $this->assertSame('3.1', $level($e->arguments('in.mp4', 'out.mp4', $probe, 720, false)), 'standard 720p');
        $this->assertSame('2.1', $level($e->arguments('in.mp4', 'out.mp4', $probe, 360, false)), '360p');
    }

    public function test_each_copy_declares_the_lowest_h264_level_that_fits_it(): void
    {
        $e = app(VideoEncoder::class);

        $this->assertSame('2.1', $e->levelFor(480, 270, 15.0));
        $this->assertSame('3.0', $e->levelFor(640, 360, 30.0));
        $this->assertSame('3.1', $e->levelFor(852, 480, 30.0));
        $this->assertSame('3.1', $e->levelFor(1280, 720, 30.0));
        $this->assertSame('4.0', $e->levelFor(1920, 1080, 30.0));
    }

    public function test_a_copy_at_another_resolution_does_not_match_the_profile(): void
    {
        $e = app(VideoEncoder::class);
        $tmp = tempnam(sys_get_temp_dir(), 'vr');
        file_put_contents($tmp, pack('N', 8).'moov');
        $probe = fn (int $w, int $h) => [
            'format' => ['format_name' => 'mov,mp4,m4a'],
            'streams' => [
                ['codec_type' => 'video', 'codec_name' => 'h264', 'profile' => 'Baseline', 'level' => 40, 'pix_fmt' => 'yuv420p', 'width' => $w, 'height' => $h, 'avg_frame_rate' => '30/1'],
            ],
        ];

        $this->assertTrue($e->matchesProfile($probe(1280, 720), $tmp, 720));
        $this->assertFalse($e->matchesProfile($probe(1920, 1080), $tmp, 720), 'a 1080p copy is not the 720p copy');
        $this->assertTrue($e->matchesProfile($probe(1920, 1080), $tmp, 1080));
        @unlink($tmp);
    }

    public function test_an_unset_video_uses_the_default_from_config(): void
    {
        $o = $this->owner();
        $file = $this->video($o, ['player_max_height' => null]);

        config(['signage.video_default_height' => 1080]);
        $this->assertSame(1080, $file->maxShortSide());

        config(['signage.video_default_height' => 720]);
        $this->assertSame(720, $file->maxShortSide());

        config(['signage.video_default_height' => 999]);
        $this->assertSame(1080, $file->maxShortSide(), 'an unknown default falls back to the original');
    }

    public function test_the_files_page_shows_the_copy_height_and_the_resolution_button(): void
    {
        $o = $this->owner();
        $this->video($o, ['playback_height' => 720]);

        $this->actingAs($o)->get(route('files.index'))
            ->assertOk()
            ->assertSee('clip.mp4')
            ->assertSee('Copy 720p')
            ->assertSee('data-resolution', false)
            ->assertSee('dlg-resolution')
            ->assertSee('Original (up to 1080p)')
            ->assertSee('360p');
    }

    public function test_a_viewer_sees_no_resolution_button(): void
    {
        $o = $this->owner();
        $this->video($o);
        $viewer = $this->subUser($o, []);

        $this->actingAs($viewer)->get(route('files.index'))->assertOk()->assertDontSee('data-resolution', false);
    }
}
