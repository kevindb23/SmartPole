<?php

namespace Tests\Feature;

use App\Models\Broadcast;
use App\Models\DeviceTask;

class BroadcastsTest extends FeatureTestCase
{
    public function test_index_and_show_tabs_render(): void
    {
        $s = $this->scenario();
        $r = $this->actingAs($s['owner'])->get(route('broadcasts.index'))->assertOk();
        $r->assertViewHas('broadcasts')->assertSee('Everything');
        foreach (['status', 'content', 'properties', 'devices', 'history'] as $tab) {
            $rr = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => $tab]))->assertOk();
            $this->assertSame($tab, $rr->viewData('tab'));
        }
        $this->actingAs($s['owner'])->get(route('broadcasts.show', $s['b']))->assertViewHasAll([
            'broadcast', 'tab', 'layouts', 'zones', 'loopbackPlaylists', 'advertisingPlaylists', 'devices', 'assignedIds', 'busyIds', 'tasks', 'timezones',
        ]);
    }

    public function test_show_zones_structure(): void
    {
        $s = $this->scenario();
        $zones = $this->actingAs($s['owner'])->get(route('broadcasts.show', $s['b']))->viewData('zones');
        $this->assertCount(1, $zones);
        $this->assertSame([0, 0, 100, 100], $zones[0]['rect']);
        $this->assertCount(1, $zones[0]['loopback']);
        $this->assertCount(0, $zones[0]['advertising']);
    }

    public function test_create_with_all_devices(): void
    {
        $o = $this->owner();
        $d1 = $this->device($o);
        $d2 = $this->device($o);
        $this->device($o, ['activated_at' => null, 'account_id' => null]);
        $this->actingAs($o)->post(route('broadcasts.store'), ['name' => 'All', 'description' => 'x', 'devices' => 'all'])->assertRedirect();
        $b = Broadcast::where('name', 'All')->first();
        $this->assertSame('stopped', $b->status);
        $this->assertSame('full', $b->layout);
        $this->assertEqualsCanonicalizing([$d1->id, $d2->id], $b->devices()->pluck('devices.id')->all());
    }

    public function test_create_with_no_devices(): void
    {
        $o = $this->owner();
        $this->device($o);
        $this->actingAs($o)->post(route('broadcasts.store'), ['name' => 'None', 'devices' => 'none'])->assertRedirect();
        $this->assertSame(0, Broadcast::where('name', 'None')->first()->devices()->count());
    }

    public function test_create_validates(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->post(route('broadcasts.store'), ['name' => '', 'devices' => 'none'])->assertSessionHasErrors('name');
        $this->actingAs($o)->post(route('broadcasts.store'), ['name' => 'x', 'devices' => 'some'])->assertSessionHasErrors('devices');
    }

    public function test_create_with_all_skips_busy_devices(): void
    {
        $s = $this->scenario();
        $free = $this->device($s['owner']);
        $this->actingAs($s['owner'])->post(route('broadcasts.store'), ['name' => 'Second', 'devices' => 'all'])->assertRedirect();
        $b = Broadcast::where('name', 'Second')->first();
        $this->assertSame([$free->id], $b->devices()->pluck('devices.id')->all());
        $this->assertSame(2, $s['b']->devices()->count());
    }

    public function test_busy_device_rule_on_devices_update(): void
    {
        $s = $this->scenario();
        $other = $this->broadcast($s['owner'], [], [], ['name' => 'Other']);
        $r = $this->actingAs($s['owner'])->put(route('broadcasts.devices', $other), ['device_ids' => [$s['d1']->id]]);
        $this->assertTrue(in_array($r->status(), [302, 422]));
        $this->assertDatabaseMissing('broadcast_device', ['broadcast_id' => $other->id, 'device_id' => $s['d1']->id]);
        $this->assertDatabaseHas('broadcast_device', ['broadcast_id' => $s['b']->id, 'device_id' => $s['d1']->id]);
        $this->assertTrue(session()->has('error') || session('errors') !== null || $r->status() === 422);
    }

    public function test_busy_ids_exposed_on_devices_tab(): void
    {
        $s = $this->scenario();
        $other = $this->broadcast($s['owner'], [], [], ['name' => 'Other']);
        $r = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$other, 'tab' => 'devices']))->assertOk();
        $this->assertEqualsCanonicalizing([$s['d1']->id, $s['d2']->id], collect($r->viewData('busyIds'))->values()->all());
        $this->assertSame([], collect($r->viewData('assignedIds'))->values()->all());
    }

    public function test_assign_and_remove_devices_while_stopped(): void
    {
        $o = $this->owner();
        $d1 = $this->device($o);
        $d2 = $this->device($o);
        $b = $this->broadcast($o, [$d1]);
        $this->actingAs($o)->put(route('broadcasts.devices', $b), ['device_ids' => [$d2->id]])->assertRedirect();
        $this->assertSame([$d2->id], $b->devices()->pluck('devices.id')->all());
        $this->assertDatabaseCount('device_tasks', 0);
    }

    public function test_removing_device_from_playing_broadcast_queues_stop(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing']);
        $this->actingAs($s['owner'])->put(route('broadcasts.devices', $s['b']), ['device_ids' => [$s['d2']->id]])->assertRedirect();
        $this->assertDatabaseHas('device_tasks', ['device_id' => $s['d1']->id, 'action' => 'stop', 'status' => 'queued']);
    }

    public function test_layout_change(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['owner'])->put(route('broadcasts.layout', $s['b']), ['layout' => 'two_cols'])->assertRedirect();
        $this->assertSame('two_cols', $s['b']->fresh()->layout);
        $zones = $this->actingAs($s['owner'])->get(route('broadcasts.show', $s['b']))->viewData('zones');
        $this->assertCount(2, $zones);
        $this->assertSame([50, 0, 50, 100], $zones[1]['rect']);
    }

    public function test_layout_rejects_unknown_key(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['owner'])->put(route('broadcasts.layout', $s['b']), ['layout' => 'wacky'])->assertSessionHasErrors('layout');
        $this->assertSame('full', $s['b']->fresh()->layout);
    }

    public function test_layout_change_to_fewer_zones_drops_extra_zone_playlists(): void
    {
        $o = $this->owner();
        $p0 = $this->playlist($o);
        $p1 = $this->playlist($o);
        $b = $this->broadcast($o, [], [$p0], ['layout' => 'two_cols']);
        \DB::table('broadcast_zone_playlists')->insert(['broadcast_id' => $b->id, 'zone' => 1, 'playlist_id' => $p1->id, 'position' => 0]);
        $this->actingAs($o)->put(route('broadcasts.layout', $b), ['layout' => 'full'])->assertRedirect();
        $this->assertDatabaseMissing('broadcast_zone_playlists', ['broadcast_id' => $b->id, 'zone' => 1]);
        $this->assertDatabaseHas('broadcast_zone_playlists', ['broadcast_id' => $b->id, 'zone' => 0, 'playlist_id' => $p0->id]);
    }

    public function test_zones_update_assigns_playlists_in_order(): void
    {
        $o = $this->owner();
        $l1 = $this->playlist($o);
        $l2 = $this->playlist($o);
        $ad = $this->playlist($o, 'advertising');
        $b = $this->broadcast($o, [], [], ['layout' => 'two_cols']);
        $this->actingAs($o)->put(route('broadcasts.zones', $b), ['zones' => [0 => [$l2->id, $l1->id], 1 => [$ad->id]]])->assertRedirect()->assertSessionHasNoErrors();
        $rows = \DB::table('broadcast_zone_playlists')->where('broadcast_id', $b->id)->orderBy('zone')->orderBy('position')->get();
        $this->assertSame([$l2->id, $l1->id, $ad->id], $rows->pluck('playlist_id')->all());
        $this->assertSame([0, 0, 1], $rows->pluck('zone')->all());
        $this->assertSame([0, 1, 0], $rows->pluck('position')->all());
    }

    public function test_zones_update_replaces_previous_assignment(): void
    {
        $s = $this->scenario();
        $new = $this->playlist($s['owner']);
        $this->actingAs($s['owner'])->put(route('broadcasts.zones', $s['b']), ['zones' => [0 => [$new->id]]])->assertRedirect();
        $this->assertSame([$new->id], \DB::table('broadcast_zone_playlists')->where('broadcast_id', $s['b']->id)->pluck('playlist_id')->all());
    }

    public function test_properties_schedule_update(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['owner'])->put(route('broadcasts.update', $s['b']), [
            'name' => 'Scheduled', 'description' => 'd', 'date_from' => '2026-03-01', 'date_to' => '2026-03-31',
            'time_from' => '09:00', 'time_to' => '17:00', 'weekdays' => [0, 1, 2], 'timezone' => 'Europe/Paris',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $b = $s['b']->fresh();
        $this->assertSame('Scheduled', $b->name);
        $this->assertSame('2026-03-01', $b->date_from->format('Y-m-d'));
        $this->assertStringStartsWith('09:00', $b->time_from);
        $this->assertSame(7, (int) $b->weekdays);
        $this->assertSame('Europe/Paris', $b->timezone);
    }

    public function test_schedule_validation(): void
    {
        $s = $this->scenario();
        $u = $this->actingAs($s['owner']);
        $u->put(route('broadcasts.update', $s['b']), ['name' => '', ])->assertSessionHasErrors('name');
        $u->put(route('broadcasts.update', $s['b']), ['name' => 'x', 'date_from' => '2026-05-10', 'date_to' => '2026-05-01'])->assertSessionHasErrors();
        $u->put(route('broadcasts.update', $s['b']), ['name' => 'x', 'date_from' => 'bad'])->assertSessionHasErrors();
        $u->put(route('broadcasts.update', $s['b']), ['name' => 'x', 'weekdays' => [8]])->assertSessionHasErrors();
        $u->put(route('broadcasts.update', $s['b']), ['name' => 'x', 'timezone' => 'Nowhere/Land'])->assertSessionHasErrors();
        $this->assertSame('Everything', $s['b']->fresh()->name);
    }

    public function test_play_queues_play_task_per_device(): void
    {
        $s = $this->scenario();
        $v = $s['b']->version;
        $this->actingAs($s['owner'])->post(route('broadcasts.play', $s['b']))->assertRedirect();
        $b = $s['b']->fresh();
        $this->assertSame('playing', $b->status);
        $this->assertGreaterThan($v, $b->version);
        $tasks = DeviceTask::where('broadcast_id', $b->id)->get();
        $this->assertCount(2, $tasks);
        $this->assertSame(['play'], $tasks->pluck('action')->unique()->values()->all());
        $this->assertSame(['queued'], $tasks->pluck('status')->unique()->values()->all());
        $this->assertEqualsCanonicalizing([$s['d1']->id, $s['d2']->id], $tasks->pluck('device_id')->all());
        $this->assertSame('Everything', $tasks->first()->broadcast_name);
    }

    public function test_stop_queues_stop_task_per_device(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing']);
        $this->actingAs($s['owner'])->post(route('broadcasts.stop', $s['b']))->assertRedirect();
        $this->assertSame('stopped', $s['b']->fresh()->status);
        $this->assertSame(2, DeviceTask::where('action', 'stop')->where('status', 'queued')->count());
    }

    public function test_push_queues_update_only_when_playing(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['owner'])->post(route('broadcasts.push', $s['b']))->assertRedirect();
        $this->assertSame(0, DeviceTask::where('action', 'update')->count());
        $s['b']->update(['status' => 'playing']);
        $v = $s['b']->version;
        $this->actingAs($s['owner'])->post(route('broadcasts.push', $s['b']))->assertRedirect();
        $this->assertGreaterThan($v, $s['b']->fresh()->version);
        $this->assertSame(2, DeviceTask::where('action', 'update')->where('status', 'queued')->count());
    }

    public function test_update_all_pushes_every_playing_broadcast(): void
    {
        $o = $this->owner();
        $d1 = $this->device($o);
        $d2 = $this->device($o);
        $d3 = $this->device($o);
        $playing = $this->broadcast($o, [$d1, $d2], [], ['status' => 'playing']);
        $stopped = $this->broadcast($o, [$d3]);
        $this->actingAs($o)->post(route('broadcasts.update-all'))->assertRedirect();
        $this->assertSame(2, DeviceTask::where('action', 'update')->count());
        $this->assertSame(0, DeviceTask::where('device_id', $d3->id)->count());
    }

    public function test_editing_playing_broadcast_auto_bumps_and_queues_update(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing']);
        $v = $s['b']->version;
        $this->actingAs($s['owner'])->put(route('broadcasts.layout', $s['b']), ['layout' => 'two_cols'])->assertRedirect();
        $this->assertGreaterThan($v, $s['b']->fresh()->version);
        $this->assertSame(2, DeviceTask::where('action', 'update')->where('status', 'queued')->count());
        $v2 = $s['b']->fresh()->version;
        $new = $this->playlist($s['owner']);
        $this->actingAs($s['owner'])->put(route('broadcasts.zones', $s['b']), ['zones' => [0 => [$new->id]]]);
        $this->assertGreaterThan($v2, $s['b']->fresh()->version);
        $v3 = $s['b']->fresh()->version;
        $this->actingAs($s['owner'])->put(route('broadcasts.update', $s['b']), ['name' => 'Renamed', 'time_from' => '10:00', 'time_to' => '11:00']);
        $this->assertGreaterThan($v3, $s['b']->fresh()->version);
    }

    public function test_editing_stopped_broadcast_does_not_queue(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['owner'])->put(route('broadcasts.layout', $s['b']), ['layout' => 'two_cols']);
        $this->assertDatabaseCount('device_tasks', 0);
    }

    public function test_delete_stopped_broadcast(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['owner'])->delete(route('broadcasts.destroy', $s['b']))->assertRedirect();
        $this->assertDatabaseMissing('broadcasts', ['id' => $s['b']->id]);
        $this->assertDatabaseMissing('broadcast_device', ['broadcast_id' => $s['b']->id]);
        $this->assertDatabaseHas('playlists', ['id' => $s['pl']->id]);
        $this->assertDatabaseHas('devices', ['id' => $s['d1']->id]);
    }

    public function test_delete_playing_broadcast_queues_stop_and_keeps_name(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing']);
        $this->actingAs($s['owner'])->delete(route('broadcasts.destroy', $s['b']))->assertRedirect();
        $this->assertDatabaseMissing('broadcasts', ['id' => $s['b']->id]);
        $tasks = DeviceTask::where('action', 'stop')->get();
        $this->assertCount(2, $tasks);
        $this->assertSame('Everything', $tasks->first()->broadcast_name);
        $this->assertNull($tasks->first()->broadcast_id);
    }

    public function test_bulk_delete(): void
    {
        $o = $this->owner();
        $a = $this->broadcast($o);
        $b = $this->broadcast($o);
        $c = $this->broadcast($o);
        $this->actingAs($o)->delete(route('broadcasts.destroy-many'), ['ids' => [$a->id, $b->id]])->assertRedirect();
        $this->assertSame([$c->id], Broadcast::pluck('id')->all());
    }

    public function test_history_tab_shows_tasks(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['owner'])->post(route('broadcasts.play', $s['b']));
        $r = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'history']))->assertOk();
        $this->assertCount(2, $r->viewData('tasks'));
        $r->assertSee('Lobby');
    }

    public function test_sub_user_with_view_only_cannot_play(): void
    {
        $s = $this->scenario();
        $sub = $this->subUser($s['owner'], ['devices.view']);
        $this->actingAs($sub)->get(route('broadcasts.show', $s['b']))->assertOk();
        $this->actingAs($sub)->post(route('broadcasts.play', $s['b']))->assertForbidden();
        $this->assertSame('stopped', $s['b']->fresh()->status);
    }

    public function test_dashboard_attention_counts_playing_broadcast_without_devices(): void
    {
        $o = $this->owner();
        $this->broadcast($o, [], [], ['status' => 'playing']);
        $c = $this->actingAs($o)->get(route('dashboard'))->viewData('counts');
        $this->assertSame(1, $c['broadcasts_playing']);
        $this->assertSame(1, $c['broadcasts_attention']);
    }
}
