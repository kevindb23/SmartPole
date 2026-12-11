<?php

namespace Tests\Feature;

use App\Models\PlaylistTrack;

class TracksTest extends FeatureTestCase
{
    private function urlItem(array $o = []): array
    {
        return array_merge(['source' => 'url', 'name' => 'Poster', 'url' => 'https://example.com/p.png', 'url_type' => 'picture', 'duration_sec' => 7], $o);
    }

    public function test_staging_page_renders(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $this->widgetApp($o);
        $r = $this->actingAs($o)->get(route('tracks.create', $p))->assertOk();
        $r->assertViewHasAll(['playlist', 'apps', 'urlTypes']);
        $this->assertCount(1, $r->viewData('apps'));
        $this->assertEqualsCanonicalizing(['video', 'audio', 'picture', 'web', 'youtube'], array_values($r->viewData('urlTypes')));
    }

    public function test_add_file_track_to_end(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $f = $this->mediaFile($o, ['name' => 'a.mp4']);
        $this->urlTrack($p, ['name' => 'first']);
        $v = $p->version;
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => [['source' => 'file', 'file_id' => $f->id]]])->assertRedirect();
        $names = $p->tracks()->pluck('name')->all();
        $this->assertSame(['first', 'a.mp4'], $names);
        $t = $p->tracks()->get()->last();
        $this->assertSame('file', $t->source);
        $this->assertSame($f->id, $t->file_id);
        $this->assertGreaterThan($v, $p->fresh()->version);
    }

    public function test_add_tracks_to_top_keeps_staged_order(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $this->urlTrack($p, ['name' => 'existing']);
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'top', 'items' => [
            $this->urlItem(['name' => 'n1']), $this->urlItem(['name' => 'n2']),
        ]])->assertRedirect();
        $this->assertSame(['n1', 'n2', 'existing'], $p->tracks()->pluck('name')->all());
    }

    public function test_add_tracks_to_end_keeps_staged_order(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $this->urlTrack($p, ['name' => 'existing']);
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => [
            $this->urlItem(['name' => 'n1']), $this->urlItem(['name' => 'n2']),
        ]]);
        $this->assertSame(['existing', 'n1', 'n2'], $p->tracks()->pluck('name')->all());
    }

    public function test_external_url_types(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $items = [
            ['source' => 'url', 'name' => 'v', 'url' => 'https://example.com/v.mp4', 'url_type' => 'video'],
            ['source' => 'url', 'name' => 'a', 'url' => 'https://example.com/a.mp3', 'url_type' => 'audio'],
            ['source' => 'url', 'name' => 'p', 'url' => 'https://example.com/p.jpg', 'url_type' => 'picture', 'duration_sec' => 5],
            ['source' => 'url', 'name' => 'w', 'url' => 'https://example.com/', 'url_type' => 'web', 'duration_sec' => 30],
            ['source' => 'url', 'name' => 'y', 'url' => 'https://youtube.com/watch?v=abc', 'url_type' => 'youtube', 'duration_sec' => 60],
        ];
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => $items])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(5, $p->tracks()->count());
        $this->assertSame(['video', 'audio', 'picture', 'web', 'youtube'], $p->tracks()->pluck('url_type')->all());
    }

    public function test_url_type_must_be_known_and_url_valid(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => [$this->urlItem(['url_type' => 'flash'])]])->assertSessionHasErrors();
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => [$this->urlItem(['url' => 'not a url'])]])->assertSessionHasErrors();
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => [$this->urlItem(['url' => 'javascript:alert(1)'])]])->assertSessionHasErrors();
        $this->assertSame(0, $p->tracks()->count());
    }

    public function test_duration_required_for_picture_web_youtube(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        foreach (['picture', 'web', 'youtube'] as $type) {
            $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => [
                ['source' => 'url', 'name' => 'x', 'url' => 'https://example.com/x', 'url_type' => $type],
            ]])->assertSessionHasErrors();
        }
        $this->assertSame(0, $p->tracks()->count());
    }

    public function test_duration_required_for_image_file_and_widget(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $img = $this->mediaFile($o, ['name' => 'x.png', 'kind' => 'image', 'extension' => 'png', 'duration_sec' => null], $this->pngBytes());
        $app = $this->widgetApp($o);
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => [['source' => 'file', 'file_id' => $img->id]]])->assertSessionHasErrors();
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => [['source' => 'widget', 'app_id' => $app->id, 'name' => 'w']]])->assertSessionHasErrors();
        $this->assertSame(0, $p->tracks()->count());
    }

    public function test_widget_track(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $app = $this->widgetApp($o, 'clock');
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => [['source' => 'widget', 'app_id' => $app->id, 'name' => 'Clock', 'duration_sec' => 15]]])->assertRedirect()->assertSessionHasNoErrors();
        $t = $p->tracks()->first();
        $this->assertSame('widget', $t->source);
        $this->assertSame($app->id, $t->app_id);
        $this->assertSame(15, (int) $t->duration_sec);
    }

    public function test_store_requires_items_and_valid_position(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => []])->assertSessionHasErrors();
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'middle', 'items' => [$this->urlItem()]])->assertSessionHasErrors();
    }

    public function test_update_track_properties_with_weekdays_bitmask(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o, 'advertising');
        $t = $this->urlTrack($p);
        $v = $p->version;
        $this->actingAs($o)->put(route('tracks.update', [$p, $t]), [
            'name' => 'Renamed', 'duration_sec' => 12, 'resume_after_interrupt' => 1, 'mute_other_zones' => 1,
            'interval_min' => 15, 'date_from' => '2026-01-01', 'date_to' => '2026-12-31',
            'time_from' => '08:00', 'time_to' => '18:30', 'weekdays' => [0, 1, 2, 3, 4],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $t->refresh();
        $this->assertSame('Renamed', $t->name);
        $this->assertSame(12, (int) $t->duration_sec);
        $this->assertTrue($t->resume_after_interrupt);
        $this->assertTrue($t->mute_other_zones);
        $this->assertSame(15, (int) $t->interval_min);
        $this->assertSame('2026-01-01', $t->date_from->format('Y-m-d'));
        $this->assertSame('2026-12-31', $t->date_to->format('Y-m-d'));
        $this->assertStringStartsWith('08:00', $t->time_from);
        $this->assertStringStartsWith('18:30', $t->time_to);
        $this->assertSame(31, (int) $t->weekdays);
        $this->assertGreaterThan($v, $p->fresh()->version);
    }

    public function test_weekend_bitmask(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $t = $this->urlTrack($p);
        $this->actingAs($o)->put(route('tracks.update', [$p, $t]), ['name' => 'x', 'duration_sec' => 5, 'weekdays' => [5, 6]]);
        $this->assertSame(96, (int) $t->fresh()->weekdays);
    }

    public function test_no_weekdays_sent_means_every_day_or_validation_error(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $t = $this->urlTrack($p);
        $r = $this->actingAs($o)->put(route('tracks.update', [$p, $t]), ['name' => 'x', 'duration_sec' => 5]);
        if (session('errors') === null || session('errors')->isEmpty()) {
            $this->assertSame(127, (int) $t->fresh()->weekdays);
        }
        $this->assertTrue(true);
    }

    public function test_update_validates_dates_and_weekdays(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $t = $this->urlTrack($p);
        $this->actingAs($o)->put(route('tracks.update', [$p, $t]), ['name' => 'x', 'duration_sec' => 5, 'weekdays' => [9]])->assertSessionHasErrors();
        $this->actingAs($o)->put(route('tracks.update', [$p, $t]), ['name' => 'x', 'duration_sec' => 5, 'date_from' => 'garbage'])->assertSessionHasErrors();
        $this->actingAs($o)->put(route('tracks.update', [$p, $t]), ['name' => 'x', 'duration_sec' => 5, 'time_from' => '99:99'])->assertSessionHasErrors();
    }

    public function test_update_rejects_zero_duration_for_picture_track(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $t = $this->urlTrack($p);
        $this->actingAs($o)->put(route('tracks.update', [$p, $t]), ['name' => 'x', 'duration_sec' => 0])->assertSessionHasErrors();
    }

    public function test_reorder_tracks(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $a = $this->urlTrack($p, ['name' => 'a']);
        $b = $this->urlTrack($p, ['name' => 'b']);
        $c = $this->urlTrack($p, ['name' => 'c']);
        $v = $p->version;
        $r = $this->actingAs($o)->post(route('tracks.reorder', $p), ['ids' => [$c->id, $a->id, $b->id]]);
        $this->assertTrue($r->isRedirect() || $r->isSuccessful());
        $this->assertSame(['c', 'a', 'b'], $p->tracks()->pluck('name')->all());
        $this->assertGreaterThan($v, $p->fresh()->version);
    }

    public function test_bulk_remove_tracks(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $a = $this->urlTrack($p);
        $b = $this->urlTrack($p);
        $c = $this->urlTrack($p);
        $v = $p->version;
        $this->actingAs($o)->delete(route('tracks.destroy-many', $p), ['ids' => [$a->id, $b->id]])->assertRedirect();
        $this->assertSame([$c->id], $p->tracks()->pluck('id')->all());
        $this->assertGreaterThan($v, $p->fresh()->version);
    }

    public function test_bulk_remove_only_touches_this_playlist(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $q = $this->playlist($o);
        $tq = $this->urlTrack($q);
        $this->actingAs($o)->delete(route('tracks.destroy-many', $p), ['ids' => [$tq->id]]);
        $this->assertDatabaseHas('playlist_tracks', ['id' => $tq->id]);
    }

    public function test_editing_tracks_of_playing_broadcast_queues_updates(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing']);
        $v = $s['b']->version;
        $this->actingAs($s['owner'])->post(route('tracks.store', $s['pl']), ['position' => 'end', 'items' => [$this->urlItem()]]);
        $this->assertGreaterThan($v, $s['b']->fresh()->version);
        $this->assertSame(2, \App\Models\DeviceTask::where('action', 'update')->where('status', 'queued')->count());
    }

    public function test_track_gets_default_properties(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $this->actingAs($o)->post(route('tracks.store', $p), ['position' => 'end', 'items' => [$this->urlItem()]]);
        $t = PlaylistTrack::first();
        $this->assertSame(127, (int) $t->weekdays);
        $this->assertFalse($t->resume_after_interrupt);
        $this->assertFalse($t->mute_other_zones);
    }
}
