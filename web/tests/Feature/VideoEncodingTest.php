<?php

namespace Tests\Feature;

use App\Jobs\EncodeVideo;
use App\Models\MediaFile;
use App\Services\BroadcastDispatcher;
use App\Services\VideoEncoder;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class VideoEncodingTest extends FeatureTestCase
{
    private function encoder(): VideoEncoder
    {
        return app(VideoEncoder::class);
    }

    private function needsFfmpeg(): void
    {
        if ($this->encoder()->unavailable() !== null) {
            $this->markTestSkipped('ffmpeg is not installed on this machine.');
        }
    }

    /** A real video made by ffmpeg, stored as a video of the account. */
    private function sampleVideo(\App\Models\User $owner, array $ffmpegArgs, array $attrs = []): MediaFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'sample').'.mp4';
        $r = Process::timeout(120)->run(array_merge([$this->encoder()->ffmpeg(), '-hide_banner', '-loglevel', 'error', '-y'], $ffmpegArgs, [$tmp]));
        $this->assertTrue($r->successful(), $r->errorOutput());
        $content = file_get_contents($tmp);
        @unlink($tmp);

        return $this->mediaFile($owner, array_merge(['playback_status' => MediaFile::PENDING, 'playback_path' => null, 'playback_size' => null, 'playback_sha256' => null], $attrs), $content);
    }

    private function encodeNow(MediaFile $file): void
    {
        (new EncodeVideo($file->id))->handle($this->encoder(), app(BroadcastDispatcher::class));
    }

    private function probeFile(string $rel): ?array
    {
        return $this->encoder()->probe(Storage::disk('media')->path($rel));
    }

    private const LARGE = ['-f', 'lavfi', '-i', 'testsrc=size=1280x720:rate=50', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=2',
        '-t', '2', '-c:v', 'libx264', '-profile:v', 'high', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-shortest', '-movflags', '+faststart', '-f', 'mp4'];

    private const SAFE = ['-f', 'lavfi', '-i', 'testsrc=size=640x360:rate=30', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=2',
        '-t', '2', '-c:v', 'libx264', '-profile:v', 'baseline', '-level:v', '3.1', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-shortest', '-movflags', '+faststart', '-f', 'mp4'];

    public function test_upload_queues_encoding_and_keeps_the_original(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->postJson(route('files.upload'), ['file' => $this->upload('clip.mp4', $this->mp4Bytes(), 'video/mp4')])->assertCreated();
        $f = MediaFile::where('account_id', $o->accountId())->firstOrFail();

        // the test bytes are not a real video, so the encode fails with a clear message; the original stays
        $this->assertSame(MediaFile::FAILED, $f->playback_status);
        $this->assertNotEmpty($f->playback_error);
        $this->assertTrue(Storage::disk('media')->exists($f->path));
        $this->assertNull($f->playback_path);
    }

    public function test_missing_ffmpeg_fails_with_a_clear_message_and_keeps_the_original(): void
    {
        config(['signage.ffmpeg' => '/nonexistent/bin/ffmpeg']);
        $o = $this->owner();
        $f = $this->mediaFile($o, ['playback_status' => MediaFile::PENDING, 'playback_path' => null, 'playback_size' => null, 'playback_sha256' => null]);

        $this->encodeNow($f);

        $f->refresh();
        $this->assertSame(MediaFile::FAILED, $f->playback_status);
        $this->assertStringContainsString('SIGNAGE_FFMPEG', $f->playback_error);
        $this->assertTrue(Storage::disk('media')->exists($f->path));
    }

    public function test_manifest_leaves_a_video_out_until_its_player_copy_is_ready(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $pending = $this->mediaFile($s['owner'], ['name' => 'wait.mp4', 'playback_status' => MediaFile::PENDING, 'playback_path' => null, 'playback_size' => null, 'playback_sha256' => null]);
        $this->fileTrack($s['pl'], $pending);

        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertNotContains($pending->uuid, array_column($r->json('files'), 'uuid'));
        $this->getJson('/api/device/media/'.$pending->uuid, $this->deviceHeaders($s['d1']))->assertNotFound();

        // the player copy is different bytes from the original: players must get the copy, never the original
        $copy = 'PLAYER-COPY-BYTES';
        $copyRel = $s['owner']->accountId().'/'.$pending->uuid.'.play.mp4';
        Storage::disk('media')->put($copyRel, $copy);
        $pending->forceFill(['playback_status' => MediaFile::READY, 'playback_path' => $copyRel, 'playback_size' => strlen($copy), 'playback_sha256' => hash('sha256', $copy)])->save();

        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $entry = collect($r->json('files'))->firstWhere('uuid', $pending->uuid);
        $this->assertNotNull($entry);
        $this->assertSame(strlen($copy), $entry['size']);
        $this->assertSame(hash('sha256', $copy), $entry['sha256']);

        $served = $this->get('/api/device/media/'.$pending->uuid, $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame($copy, $served->streamedContent());
    }

    public function test_the_profile_rules_for_sizes_and_arguments(): void
    {
        $e = $this->encoder();
        // Default limit: 1080p (SIGNAGE_MAX_HEIGHT). Videos at or below it keep their resolution; aspect ratio kept, even sizes.
        $this->assertSame([1920, 1080], $e->targetSize(3840, 2160));
        $this->assertSame([1080, 1920], $e->targetSize(1080, 1920));
        $this->assertSame([640, 360], $e->targetSize(640, 360));
        $this->assertSame([1280, 720], $e->targetSize(1280, 720));
        $this->assertSame([1920, 800], $e->targetSize(3840, 1600));
        $this->assertSame([640, 358], $e->targetSize(641, 359));

        $args = $e->arguments('in.mp4', 'out.mp4', $this->probe(3840, 2160, 60, 'High', 40, 'yuv420p'));
        $at = array_search('-color_range', $args, true);
        $this->assertNotFalse($at, 'limited colour range is forced for full-range sources');
        $this->assertSame('tv', $args[$at + 1]);
        $this->assertContains('scale=1920:1080,fps=30', $args);
        $this->assertSame('4.0', $args[array_search('-level:v', $args, true) + 1]);
        $this->assertContains('baseline', $args);
        $this->assertContains('+faststart', $args);
        $this->assertSame('out.mp4', end($args));
    }

    public function test_matches_profile_only_for_the_safe_profile(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'prof');
        file_put_contents($tmp, $this->mp4Bytes());
        $e = $this->encoder();

        $this->assertTrue($e->matchesProfile($this->probe(1920, 1080, 30, 'Baseline', 40, 'yuv420p'), $tmp));
        $this->assertTrue($e->matchesProfile($this->probe(640, 360, 25, 'Baseline', 31, 'yuv420p'), $tmp));
        $this->assertFalse($e->matchesProfile($this->probe(3840, 2160, 30, 'Baseline', 51, 'yuv420p'), $tmp), '4K is above the 1080p limit');
        $this->assertTrue($e->matchesProfile($this->probe(1920, 1080, 30, 'Main', 40, 'yuv420p'), $tmp), 'Main is accepted as it is, as in v1.6.0');
        $this->assertFalse($e->matchesProfile($this->probe(1920, 1080, 30, 'High', 40, 'yuv420p'), $tmp), 'High profile');
        $this->assertFalse($e->matchesProfile($this->probe(1920, 1080, 30, 'Baseline', 51, 'yuv420p'), $tmp), 'level above 4.0');
        $this->assertFalse($e->matchesProfile($this->probe(1920, 1080, 60, 'Baseline', 40, 'yuv420p'), $tmp), 'above 30 fps');
        $this->assertFalse($e->matchesProfile($this->probe(1920, 1080, 30, 'Baseline', 40, 'yuv420p10le'), $tmp), '10-bit');
        $this->assertFalse($e->matchesProfile($this->probe(1920, 1080, 30, 'Baseline', 40, 'yuv420p', 'mp3'), $tmp), 'mp3 audio');

        $rotated = $this->probe(1920, 1080, 30, 'Baseline', 40, 'yuv420p');
        $rotated['streams'][0]['tags'] = ['rotate' => '-90'];
        $this->assertFalse($e->matchesProfile($rotated, $tmp), 'rotation metadata');

        file_put_contents($tmp, pack('N', 8 + 64).'mdat'.str_repeat("\x01", 64).$this->mp4Bytes());
        $this->assertFalse($e->matchesProfile($this->probe(1920, 1080, 30, 'Baseline', 40, 'yuv420p'), $tmp), 'moov after mdat');
        @unlink($tmp);
    }

    public function test_the_size_limit_is_set_by_config_and_moves_the_level(): void
    {
        $e = $this->encoder();
        $this->assertSame(1080, $e->maxShortSide());
        $this->assertSame(40, $e->maxLevel());

        config(['signage.video_max_height' => 720]);
        $this->assertSame([1280, 720], $e->targetSize(3840, 2160));
        $this->assertSame(31, $e->maxLevel());
        $this->assertFalse($e->matchesProfile($this->probe(1920, 1080, 30, 'Baseline', 40, 'yuv420p'), $this->tmpMp4()), 'a weak-box limit scales 1080p down');

        config(['signage.video_max_height' => 480]);
        $this->assertSame([852, 478], $e->targetSize(1920, 1080));
        $this->assertSame(31, $e->maxLevel());
        $this->assertFalse($e->matchesProfile($this->probe(1280, 720, 30, 'Baseline', 31, 'yuv420p'), $this->tmpMp4()));
    }

    private function tmpMp4(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'prof');
        file_put_contents($tmp, $this->mp4Bytes());

        return $tmp;
    }

    public function test_real_encode_produces_the_player_profile_and_keeps_the_original(): void
    {
        $this->needsFfmpeg();
        $o = $this->owner();
        $f = $this->sampleVideo($o, self::LARGE);
        $originalSha = $f->sha256;

        $this->encodeNow($f);

        $f->refresh();
        $this->assertSame(MediaFile::READY, $f->playback_status, (string) $f->playback_error);
        $this->assertNotSame($f->path, $f->playback_path);
        $this->assertSame($originalSha, $f->sha256);
        $this->assertTrue(Storage::disk('media')->exists($f->path));
        $this->assertSame(hash_file('sha256', Storage::disk('media')->path($f->playback_path)), $f->playback_sha256);

        $probe = $this->probeFile($f->playback_path);
        $this->assertTrue($this->encoder()->matchesProfile($probe, Storage::disk('media')->path($f->playback_path)));
        $v = $this->encoder()->videoStream($probe);
        $this->assertSame('h264', $v['codec_name']);
        $this->assertLessThanOrEqual(30.01, $this->encoder()->frameRate($v));
    }

    public function test_a_file_that_already_matches_is_not_encoded_again(): void
    {
        $this->needsFfmpeg();
        $o = $this->owner();
        $f = $this->sampleVideo($o, self::SAFE);

        $this->encodeNow($f);

        $f->refresh();
        $this->assertSame(MediaFile::READY, $f->playback_status, (string) $f->playback_error);
        $this->assertSame($f->path, $f->playback_path);
        $this->assertFalse(Storage::disk('media')->exists($o->accountId().'/'.$f->uuid.'.play.mp4'));
    }

    public function test_a_safe_file_without_faststart_is_encoded(): void
    {
        $this->needsFfmpeg();
        $o = $this->owner();
        $args = array_values(array_diff(self::SAFE, ['-movflags', '+faststart']));
        $f = $this->sampleVideo($o, $args);

        $this->encodeNow($f);

        $f->refresh();
        $this->assertSame(MediaFile::READY, $f->playback_status, (string) $f->playback_error);
        $this->assertNotSame($f->path, $f->playback_path);
    }

    public function test_deleting_a_video_removes_both_copies(): void
    {
        $o = $this->owner();
        $f = $this->mediaFile($o, ['playback_path' => $o->accountId().'/copy.play.mp4']);
        Storage::disk('media')->put($f->playback_path, 'copy');

        app(\App\Services\FileStorage::class)->delete($f);

        $this->assertFalse(Storage::disk('media')->exists($f->path));
        $this->assertFalse(Storage::disk('media')->exists($f->playback_path));
    }

    public function test_files_page_shows_the_player_copy_state_with_an_encode_button(): void
    {
        $o = $this->owner();
        $failed = $this->mediaFile($o, ['name' => 'broken.mp4', 'playback_status' => MediaFile::FAILED, 'playback_error' => 'FFmpeg could not encode this file']);

        $r = $this->actingAs($o)->get(route('files.index'))->assertOk();
        $r->assertSee('Failed');
        $r->assertSee('FFmpeg could not encode this file');
        $r->assertSee(route('files.encode', $failed), false);
    }

    public function test_encode_route_refuses_ready_videos_and_non_videos(): void
    {
        $o = $this->owner();
        $ready = $this->mediaFile($o, ['name' => 'ok.mp4']);
        $image = $this->mediaFile($o, ['name' => 'a.png', 'kind' => 'image', 'extension' => 'png', 'mime' => 'image/png', 'playback_status' => null]);

        $this->actingAs($o)->post(route('files.encode', $ready))->assertSessionHas('status');
        $this->actingAs($o)->post(route('files.encode', $image))->assertSessionHas('error');
        $this->assertSame(MediaFile::READY, $ready->fresh()->playback_status);
    }

    public function test_encode_pending_command_queues_waiting_videos(): void
    {
        $o = $this->owner();
        $this->mediaFile($o, ['playback_status' => MediaFile::PENDING, 'playback_path' => null, 'playback_size' => null, 'playback_sha256' => null]);
        $this->mediaFile($o, ['playback_status' => MediaFile::READY]);

        $this->artisan('signage:encode-pending')->expectsOutputToContain('1 video(s) queued')->assertSuccessful();
    }

    /** ffprobe-shaped data for the rules tests. */
    private function probe(int $w, int $h, float $fps, string $profile, int $level, string $pix, string $audio = 'aac'): array
    {
        $fps = (int) round($fps);

        return [
            'format' => ['format_name' => 'mov,mp4,m4a,3gp,3g2,mj2'],
            'streams' => [
                ['codec_type' => 'video', 'codec_name' => 'h264', 'profile' => $profile, 'level' => $level, 'pix_fmt' => $pix,
                    'width' => $w, 'height' => $h, 'avg_frame_rate' => $fps.'/1', 'r_frame_rate' => $fps.'/1'],
                ['codec_type' => 'audio', 'codec_name' => $audio, 'channels' => 2],
            ],
        ];
    }
}
