<?php

namespace Tests\Feature;

use App\Models\Playlist;

class PlaylistsTest extends FeatureTestCase
{
    public function test_index_renders_for_both_kinds(): void
    {
        $o = $this->owner();
        $this->playlist($o, 'loopback', ['name' => 'LB one']);
        $this->playlist($o, 'advertising', ['name' => 'AD one']);
        $r = $this->actingAs($o)->get(route('playlists.index', 'loopback'))->assertOk()->assertSee('LB one')->assertDontSee('AD one');
        $this->assertSame('loopback', $r->viewData('kind'));
        $this->actingAs($o)->get(route('playlists.index', 'advertising'))->assertOk()->assertSee('AD one')->assertDontSee('LB one');
    }

    public function test_kind_route_constraint(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->get('/playlists/bogus')->assertNotFound();
        $this->actingAs($o)->post('/playlists/bogus', ['name' => 'x'])->assertStatus(404);
    }

    public function test_create_loopback_playlist(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->post(route('playlists.store', 'loopback'), ['name' => 'Morning', 'description' => 'desc'])->assertRedirect();
        $this->assertDatabaseHas('playlists', ['name' => 'Morning', 'kind' => 'loopback', 'account_id' => $o->id, 'description' => 'desc']);
    }

    public function test_create_advertising_playlist(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->post(route('playlists.store', 'advertising'), ['name' => 'Promos'])->assertRedirect();
        $this->assertDatabaseHas('playlists', ['name' => 'Promos', 'kind' => 'advertising']);
    }

    public function test_create_requires_name(): void
    {
        $this->actingAs($this->owner())->post(route('playlists.store', 'loopback'), ['name' => ''])->assertSessionHasErrors('name');
        $this->assertDatabaseCount('playlists', 0);
    }

    public function test_create_redirects_to_playlist_page(): void
    {
        $o = $this->owner();
        $r = $this->actingAs($o)->post(route('playlists.store', 'loopback'), ['name' => 'Go']);
        $p = Playlist::first();
        $r->assertRedirect(route('playlists.show', $p));
    }

    public function test_show_tabs_render(): void
    {
        $o = $this->owner();
        $f = $this->mediaFile($o);
        $p = $this->playlist($o);
        $this->fileTrack($p, $f);
        foreach (['info', 'content', 'properties'] as $tab) {
            $r = $this->actingAs($o)->get(route('playlists.show', [$p, 'tab' => $tab]))->assertOk();
            $this->assertSame($tab, $r->viewData('tab'));
        }
        $this->actingAs($o)->get(route('playlists.show', $p))->assertViewHasAll(['playlist', 'tab', 'broadcasts']);
    }

    public function test_show_lists_broadcasts_using_playlist(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $this->broadcast($o, [], [$p], ['name' => 'Uses It']);
        $r = $this->actingAs($o)->get(route('playlists.show', $p))->assertOk();
        $this->assertCount(1, $r->viewData('broadcasts'));
    }

    public function test_update_edit_and_mix_flag(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $v = $p->version;
        $this->actingAs($o)->put(route('playlists.update', $p), ['name' => 'Renamed', 'description' => 'D', 'mix_tracks' => 1])->assertRedirect();
        $p->refresh();
        $this->assertSame('Renamed', $p->name);
        $this->assertTrue($p->mix_tracks);
        $this->assertGreaterThan($v, $p->version);
        $this->actingAs($o)->put(route('playlists.update', $p), ['name' => 'Renamed'])->assertRedirect();
        $this->assertFalse($p->fresh()->mix_tracks);
    }

    public function test_update_validates_name(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $this->actingAs($o)->put(route('playlists.update', $p), ['name' => ''])->assertSessionHasErrors('name');
    }

    public function test_playlist_push_bumps_versions_and_queues_updates_for_playing_broadcasts(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing']);
        $pv = $s['pl']->version;
        $bv = $s['b']->version;
        $this->actingAs($s['owner'])->post(route('playlists.push', $s['pl']))->assertRedirect();
        $this->assertGreaterThan($pv, $s['pl']->fresh()->version);
        $this->assertGreaterThan($bv, $s['b']->fresh()->version);
        $this->assertSame(2, \App\Models\DeviceTask::where('action', 'update')->where('status', 'queued')->count());
    }

    public function test_playlist_push_does_not_queue_for_stopped_broadcast(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['owner'])->post(route('playlists.push', $s['pl']))->assertRedirect();
        $this->assertDatabaseCount('device_tasks', 0);
    }

    public function test_delete_playlist_removes_it_and_tracks(): void
    {
        $o = $this->owner();
        $p = $this->playlist($o);
        $this->urlTrack($p);
        $this->actingAs($o)->delete(route('playlists.destroy', $p))->assertRedirect();
        $this->assertDatabaseMissing('playlists', ['id' => $p->id]);
        $this->assertDatabaseCount('playlist_tracks', 0);
    }

    public function test_delete_playlist_detaches_from_zones_and_bumps_broadcast(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing']);
        $v = $s['b']->version;
        $this->actingAs($s['owner'])->delete(route('playlists.destroy', $s['pl']))->assertRedirect();
        $this->assertDatabaseHas('broadcasts', ['id' => $s['b']->id]);
        $this->assertDatabaseMissing('broadcast_zone_playlists', ['playlist_id' => $s['pl']->id]);
        $this->assertGreaterThan($v, $s['b']->fresh()->version);
    }

    public function test_bulk_delete_playlists(): void
    {
        $o = $this->owner();
        $a = $this->playlist($o);
        $b = $this->playlist($o);
        $c = $this->playlist($o);
        $this->actingAs($o)->delete(route('playlists.destroy-many'), ['ids' => [$a->id, $b->id]])->assertRedirect();
        $this->assertDatabaseMissing('playlists', ['id' => $a->id]);
        $this->assertDatabaseMissing('playlists', ['id' => $b->id]);
        $this->assertDatabaseHas('playlists', ['id' => $c->id]);
    }

    public function test_list_page_has_usage_counts(): void
    {
        $s = $this->scenario();
        $r = $this->actingAs($s['owner'])->get(route('playlists.index', 'loopback'))->assertOk();
        $p = $r->viewData('playlists')->first();
        $this->assertSame(2, (int) $p->tracks_count);
        $this->assertSame(1, (int) $p->broadcasts_count);
    }
}
