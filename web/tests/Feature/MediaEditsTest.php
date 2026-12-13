<?php

namespace Tests\Feature;

use App\Services\ManifestBuilder;
use App\Support\MediaEdits;

class MediaEditsTest extends FeatureTestCase
{
    private function save(array $s, array $zones)
    {
        return $this->actingAs($s['owner'])->putJson(route('broadcasts.media-edits', $s['b']), ['zones' => $zones]);
    }

    private function manifest(array $s): array
    {
        $s['b']->update(['status' => 'playing']);

        return app(ManifestBuilder::class)->build($s['d1']);
    }

    private function videoTrackId(array $s): int
    {
        return $s['pl']->tracks()->where('source', 'file')->value('id');
    }

    private function zone0(array $m): array
    {
        return $m['broadcast']['zones'][0];
    }

    public function test_no_edits_leave_the_manifest_without_edit_fields(): void
    {
        $s = $this->scenario();
        $m = $this->manifest($s);
        $json = json_encode($m);
        foreach (['muted', 'fadeIn', 'fadeOut', 'clips', 'editedDuration', '"audio"', '"volume"'] as $key) {
            $this->assertStringNotContainsString($key, $json, $key);
        }
    }

    public function test_item_edits_reach_the_manifest_and_bump_a_playing_broadcast(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $before = app(ManifestBuilder::class)->build($s['d1'])['version'];
        $tid = $this->videoTrackId($s);
        $this->save($s, ['0' => ['items' => [(string) $tid => [
            'muted' => true, 'volume' => 40, 'fade_in' => 1.5, 'fade_out' => 2,
            'clips' => [
                ['start' => 0, 'end' => 4, 'speed' => 1, 'keep' => true],
                ['start' => 4, 'end' => 8, 'speed' => 2, 'keep' => true],
                ['start' => 8, 'end' => 10, 'speed' => 1, 'keep' => false],
            ],
        ]]]])->assertOk()->assertJson(['saved' => true]);

        $this->assertSame(2, (int) $s['b']->fresh()->version);
        $m = app(ManifestBuilder::class)->build($s['d1']);
        $this->assertNotSame($before, $m['version']);
        $row = $this->zone0($m)['loopback'][0]['tracks'][0];
        $this->assertTrue($row['muted']);
        $this->assertSame(40, $row['volume']);
        $this->assertSame(1.5, $row['fadeIn']);
        $this->assertSame(2.0, $row['fadeOut']);
        $this->assertSame([['start' => 0.0, 'end' => 4.0, 'speed' => 1.0], ['start' => 4.0, 'end' => 8.0, 'speed' => 2.0]], $row['clips']);
        $this->assertSame(6.0, $row['editedDuration'], '4 s plus 4 s at double speed');
        $this->assertSame(10, $row['duration'], 'the original duration field is not changed');
        $this->assertArrayNotHasKey('audio', $this->zone0($m));
    }

    public function test_box_audio_is_in_the_manifest_and_downloadable(): void
    {
        $s = $this->scenario();
        $song = $this->mediaFile($s['owner'], ['name' => 'song.mp3', 'kind' => 'audio', 'mime' => 'audio/mpeg', 'extension' => 'mp3', 'duration_sec' => 30]);
        $this->save($s, ['0' => ['audio' => ['file_id' => $song->id, 'offset' => 2.5, 'volume' => 60, 'loop' => true, 'mute_video' => true]]])->assertOk();

        $m = $this->manifest($s);
        $a = $this->zone0($m)['audio'];
        $this->assertSame($song->uuid, $a['uuid']);
        $this->assertSame(url('/api/device/media/'.$song->uuid), $a['url']);
        $this->assertSame([2.5, 60, true, true], [$a['offset'], $a['volume'], $a['loop'], $a['muteVideo']]);
        $this->assertContains($song->uuid, array_column($m['files'], 'uuid'), 'the file list carries the audio file');
        $this->assertContains($song->uuid, app(ManifestBuilder::class)->allowedUuids($s['d1']), 'the device may download it');
        $this->assertArrayNotHasKey('audio', $m['broadcast']['zones'][1] ?? []);

        $this->save($s, [])->assertOk();
        $this->assertNull($s['b']->fresh()->media_edits);
        $this->assertArrayNotHasKey('audio', $this->zone0($this->manifest($s)));
    }

    public function test_clips_can_join_another_video(): void
    {
        $s = $this->scenario();
        $other = $this->mediaFile($s['owner'], ['name' => 'other.mp4', 'duration_sec' => 20]);
        $tid = $this->videoTrackId($s);
        $this->save($s, ['0' => ['items' => [(string) $tid => ['clips' => [
            ['start' => 0, 'end' => 3, 'speed' => 1],
            ['file_id' => $other->id, 'start' => 5, 'end' => 9, 'speed' => 0.5],
        ]]]]])->assertOk();
        $m = $this->manifest($s);
        $row = $this->zone0($m)['loopback'][0]['tracks'][0];
        $this->assertArrayNotHasKey('uuid', $row['clips'][0], 'the first clip is the item\'s own file');
        $this->assertSame($other->uuid, $row['clips'][1]['uuid']);
        $this->assertSame(11.0, $row['editedDuration'], '3 s plus 4 s at half speed');
        $this->assertContains($other->uuid, array_column($m['files'], 'uuid'));
    }

    public function test_values_are_clamped_and_empty_edits_are_not_stored(): void
    {
        $s = $this->scenario();
        $tid = (string) $this->videoTrackId($s);
        $this->save($s, ['0' => ['items' => [$tid => ['volume' => 500, 'fade_in' => 99, 'fade_out' => -3, 'clips' => [
            ['start' => 1, 'end' => 5, 'speed' => 10],
            ['start' => 5, 'end' => 5, 'speed' => 1],
            ['start' => 3, 'end' => 2, 'speed' => 1],
            ['start' => 0, 'end' => 1, 'speed' => 0.01],
        ]]]]])->assertOk();
        $e = $s['b']->fresh()->media_edits['zones'][0]['items'][$tid];
        $this->assertSame(100, $e['volume']);
        $this->assertEquals(30, $e['fade_in']);
        $this->assertEquals(0, $e['fade_out']);
        $this->assertCount(2, $e['clips'], 'clips without a length are dropped');
        $this->assertEquals([4.0, 0.25], [$e['clips'][0]['speed'], $e['clips'][1]['speed']]);

        $this->save($s, ['0' => ['items' => [$tid => ['muted' => false, 'volume' => 100, 'fade_in' => 0, 'fade_out' => 0, 'clips' => []]]]])->assertOk();
        $this->assertNull($s['b']->fresh()->media_edits, 'an edit that changes nothing is not stored');
    }

    public function test_validation_and_stale_entries(): void
    {
        $s = $this->scenario();
        $tid = (string) $this->videoTrackId($s);
        $song = $this->mediaFile($s['owner'], ['kind' => 'audio', 'mime' => 'audio/mpeg']);
        $video = $this->mediaFile($s['owner'], ['name' => 'v.mp4']);
        $foreign = $this->mediaFile($this->owner(), ['kind' => 'audio', 'mime' => 'audio/mpeg']);

        $this->actingAs($s['owner'])->putJson(route('broadcasts.media-edits', $s['b']), [])->assertStatus(422);
        $this->save($s, ['0' => ['items' => [$tid => ['clips' => [['start' => 0, 'end' => 3, 'keep' => false]]]]]])->assertStatus(422);
        $this->save($s, ['0' => ['audio' => ['file_id' => $video->id]]])->assertStatus(422);
        $this->save($s, ['0' => ['audio' => ['file_id' => $foreign->id]]])->assertStatus(422);
        $this->save($s, ['0' => ['items' => [$tid => ['clips' => [['file_id' => $song->id, 'start' => 0, 'end' => 3]]]]]])->assertStatus(422);
        $this->assertNull($s['b']->fresh()->media_edits, 'nothing is saved after a failure');

        // a box that is not in the layout and a track that is not in the box are left out
        $this->save($s, ['7' => ['audio' => ['file_id' => $song->id]], '0' => ['items' => ['99999' => ['muted' => true], $tid => ['muted' => true]]]])->assertOk();
        $z = $s['b']->fresh()->media_edits['zones'];
        $this->assertSame(['0'], array_map('strval', array_keys($z)));
        $this->assertSame([$tid], array_map('strval', array_keys($z[0]['items'])));
    }

    public function test_only_users_who_manage_broadcasts_can_save(): void
    {
        $s = $this->scenario();
        $viewer = $this->subUser($s['owner'], []);
        $this->actingAs($viewer)->putJson(route('broadcasts.media-edits', $s['b']), ['zones' => []])->assertForbidden();
        $other = $this->owner();
        $this->actingAs($other)->putJson(route('broadcasts.media-edits', $s['b']), ['zones' => []])->assertNotFound();
    }

    public function test_editor_panel_is_on_the_content_tab(): void
    {
        $s = $this->scenario();
        $song = $this->mediaFile($s['owner'], ['name' => 'song.mp3', 'kind' => 'audio', 'mime' => 'audio/mpeg']);
        $page = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk()
            ->assertSee('id="media-editor"', false)->assertSee('Video and audio')->assertSee('js/clip-math.js', false)->assertSee('js/media-editor.js', false);
        $d = $page->viewData('mediaEditor');
        $this->assertSame([$song->id], array_column($d['audios'], 'id'));
        $this->assertSame('video', $d['zones'][0]['items'][0]['kind']);
        $this->assertSame(['video', 'url'], array_column($d['zones'][0]['items'], 'kind'), 'every item is listed so it can be removed; only video and audio get an Edit button');
        $this->assertSame(route('broadcasts.media-edits', $s['b']), $d['saveUrl']);
        $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'status']))->assertOk()->assertDontSee('id="media-editor"', false);
    }

    public function test_editor_js_and_markup_follow_the_design_rules(): void
    {
        $js = file_get_contents(public_path('js/media-editor.js'));
        $this->assertStringContainsString('window.ClipMath', $js);
        $this->assertStringContainsString("fetch(cfg.saveUrl, { method: 'PUT'", $js);
        $this->assertStringContainsString('X-CSRF-TOKEN', $js);
        $this->assertStringNotContainsString('innerHTML = ', str_replace('s.innerHTML = path', '', $js), 'text is set with textContent');
        $view = file_get_contents(resource_path('views/broadcasts/_media-editor.blade.php'));
        foreach (['me-play', 'me-split', 'me-tl', 'me-muted', 'me-vol', 'me-fin', 'me-fout', 'me-join', 'me-apply', 'me-clip-rows'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $view, $id);
        }
        $this->assertStringContainsString('<x-icon name="scissors"/>Split at playhead', $view, 'buttons have an icon and text');
    }

    public function test_server_and_js_agree_on_clip_maths(): void
    {
        $clips = [
            ['start' => 0, 'end' => 4, 'speed' => 1, 'keep' => true],
            ['start' => 4, 'end' => 8, 'speed' => 2, 'keep' => true],
            ['start' => 8, 'end' => 10, 'speed' => 1, 'keep' => false],
        ];
        $this->assertSame(6.0, MediaEdits::totalSeconds($clips));
        $this->assertSame(2.0, MediaEdits::clipSeconds($clips[1]));
        $this->assertNull(MediaEdits::clip(['start' => 3, 'end' => 3.05]));
        $this->assertSame(0.25, MediaEdits::clip(['start' => 0, 'end' => 1, 'speed' => 0])['speed']);
    }

    public function test_js_clip_maths_selftest(): void
    {
        $node = trim((string) @shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node is not installed.');
        }
        $first = strtok($node, "\r\n");
        $out = [];
        exec('"'.$first.'" '.escapeshellarg(base_path('tests/js/clip-math.test.cjs')).' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('all checks passed', implode("\n", $out));
    }

    public function test_deleting_a_file_used_as_box_audio_or_in_a_clip_is_safe_and_refreshes_screens(): void
    {
        $s = $this->scenario();
        $song = $this->mediaFile($s['owner'], ['name' => 'song.mp3', 'kind' => 'audio', 'mime' => 'audio/mpeg', 'extension' => 'mp3', 'duration_sec' => 30]);
        $other = $this->mediaFile($s['owner'], ['name' => 'other.mp4', 'kind' => 'video', 'mime' => 'video/mp4', 'extension' => 'mp4', 'duration_sec' => 8]);
        $tid = $this->videoTrackId($s);
        $this->save($s, ['0' => [
            'audio' => ['file_id' => $song->id, 'offset' => 0, 'volume' => 80, 'loop' => true, 'mute_video' => false],
            'items' => [(string) $tid => ['clips' => [['start' => 0, 'end' => 4, 'speed' => 1, 'keep' => true], ['file_id' => $other->id, 'start' => 0, 'end' => 8, 'speed' => 1, 'keep' => true]]]],
        ]])->assertOk();
        $s['b']->update(['status' => 'playing', 'version' => 5]);

        $this->actingAs($s['owner'])->delete(route('files.destroy-many'), ['ids' => [$song->id, $other->id]])->assertRedirect();
        $this->assertSame(6, (int) $s['b']->fresh()->version, 'a playing broadcast is refreshed');

        $m = app(ManifestBuilder::class)->build($s['d1']);
        $this->assertArrayNotHasKey('audio', $this->zone0($m));
        $row = $this->zone0($m)['loopback'][0]['tracks'][0];
        $this->assertSame([['start' => 0.0, 'end' => 4.0, 'speed' => 1.0]], $row['clips'], 'the clip of the deleted video is left out');
        $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk();
    }

    public function test_saving_with_no_edits_keeps_the_manifest_unchanged(): void
    {
        $s = $this->scenario();
        $before = json_encode($this->manifest($s));
        $this->save($s, ['0' => ['audio' => null, 'items' => []]])->assertOk();
        $this->assertSame($before, json_encode(app(ManifestBuilder::class)->build($s['d1'])));
    }

    public function test_a_removed_item_is_left_out_of_that_box_only_and_keeps_its_edits(): void
    {
        $s = $this->scenario();
        $tid = $this->videoTrackId($s);
        $before = $this->zone0($this->manifest($s))['loopback'][0]['tracks'];
        $this->assertNotEmpty(array_filter($before, fn ($t) => $t['id'] === $tid));

        $this->save($s, ['0' => ['items' => [(string) $tid => [
            'removed' => true, 'muted' => true, 'clips' => [['start' => 0, 'end' => 4, 'speed' => 1, 'keep' => true]],
        ]]]])->assertOk();

        $ids = array_column($this->zone0($this->manifest($s))['loopback'][0]['tracks'], 'id');
        $this->assertNotContains($tid, $ids, 'a removed item does not appear in the manifest');
        $stored = $s['b']->fresh()->media_edits['zones']['0']['items'][(string) $tid];
        $this->assertTrue($stored['removed']);
        $this->assertTrue($stored['muted'], 'its other edits are kept');
        $this->assertCount(1, $stored['clips']);
        $this->assertSame(1, $s['pl']->tracks()->where('id', $tid)->count(), 'the playlist itself is unchanged');

        // restoring brings the item and its edits back
        $this->save($s, ['0' => ['items' => [(string) $tid => ['removed' => false, 'muted' => true, 'clips' => [['start' => 0, 'end' => 4, 'speed' => 1, 'keep' => true]]]]]])->assertOk();
        $row = collect($this->zone0($this->manifest($s))['loopback'][0]['tracks'])->firstWhere('id', $tid);
        $this->assertTrue($row['muted']);
        $this->assertCount(1, $row['clips']);
    }

    public function test_removing_the_only_item_is_saved_and_a_removed_only_default_item_is_not_stored_when_restored(): void
    {
        $s = $this->scenario();
        $tid = $this->videoTrackId($s);
        $this->save($s, ['0' => ['items' => [(string) $tid => ['removed' => true]]]])->assertOk();
        $this->assertNotContains($tid, array_column($this->zone0($this->manifest($s))['loopback'][0]['tracks'], 'id'), 'saving is not blocked even when a box ends up with nothing to play');
        $this->save($s, ['0' => ['items' => [(string) $tid => ['removed' => false]]]])->assertOk();
        $this->assertNull($s['b']->fresh()->media_edits, 'restored with no other edits leaves no edit list');
    }

    public function test_removing_an_item_bumps_a_playing_broadcast_and_saving_again_does_not(): void
    {
        $s = $this->scenario();
        $tid = $this->videoTrackId($s);
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $zones = ['0' => ['items' => [(string) $tid => ['removed' => true]]]];
        $this->save($s, $zones)->assertOk();
        $this->assertSame(2, (int) $s['b']->fresh()->version);
        $this->save($s, $zones)->assertOk();
        $this->assertSame(2, (int) $s['b']->fresh()->version, 'saving the same removal again is a no-op');
    }

    public function test_the_editor_page_offers_remove_with_the_number_of_other_tracks(): void
    {
        $s = $this->scenario();
        $r = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk();
        $r->assertSee('"others"', false);
        $this->assertStringContainsString("'Restore'", file_get_contents(public_path('js/media-editor.js')));
    }

    public function test_pictures_pages_and_widgets_can_be_removed_from_a_box_too(): void
    {
        $s = $this->scenario();
        $vid = $this->videoTrackId($s);
        $poster = $s['pl']->tracks()->where('source', 'url')->value('id');

        // the panel lists them, with their kind
        $page = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk();
        $page->assertSee('"kind":"url"', false)->assertSee('"name":"Poster"', false);

        // only removal is kept for them, even if more is sent
        $this->save($s, ['0' => ['items' => [(string) $poster => ['removed' => true, 'muted' => true, 'volume' => 10, 'clips' => [['start' => 0, 'end' => 5]]]]]])->assertOk();
        $stored = $s['b']->fresh()->media_edits['zones']['0']['items'][(string) $poster];
        $this->assertTrue($stored['removed']);
        $this->assertFalse($stored['muted']);
        $this->assertSame([], $stored['clips']);
        $ids = array_column($this->zone0($this->manifest($s))['loopback'][0]['tracks'], 'id');
        $this->assertNotContains($poster, $ids);
        $this->assertContains($vid, $ids, 'the video is still played');

        // everything removed: saved, and the box has an empty playlist
        $this->save($s, ['0' => ['items' => [(string) $poster => ['removed' => true], (string) $vid => ['removed' => true]]]])->assertOk();
        $this->assertSame([], array_column($this->zone0($this->manifest($s))['loopback'][0]['tracks'], 'id'));

        // restore the page
        $this->save($s, ['0' => ['items' => [(string) $vid => ['removed' => true]]]])->assertOk();
        $this->assertSame([$poster], array_column($this->zone0($this->manifest($s))['loopback'][0]['tracks'], 'id'));
    }
}
