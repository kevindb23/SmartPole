<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceCommand;

class DevicesTest extends FeatureTestCase
{
    public function test_index_and_show_render(): void
    {
        $s = $this->scenario();
        $r = $this->actingAs($s['owner'])->get(route('devices.index'))->assertOk();
        $r->assertViewHasAll(['devices', 'tab', 'defaults', 'deviceLimit', 'deviceCount']);
        $this->assertSame(2, $r->viewData('deviceCount'));
        $this->assertSame(10, $r->viewData('deviceLimit'));
        foreach (['device', 'tasks', 'manage'] as $tab) {
            $rr = $this->actingAs($s['owner'])->get(route('devices.show', [$s['d1'], 'tab' => $tab]))->assertOk();
            $this->assertSame($tab, $rr->viewData('tab'));
        }
        $this->actingAs($s['owner'])->get(route('devices.show', $s['d1']))->assertViewHasAll(['device', 'broadcast', 'tab', 'tasks', 'commands', 'commandTypes', 'defaults']);
        $this->actingAs($s['owner'])->get(route('devices.index', ['tab' => 'settings']))->assertOk();
    }

    public function test_register_via_api_then_activate_by_code(): void
    {
        $o = $this->owner();
        $reg = $this->postJson('/api/device/register')->assertSuccessful();
        $duid = $reg->json('duid');
        $this->actingAs($o)->postJson(route('devices.activate'), ['duid' => $duid, 'name' => 'Reception'])->assertSuccessful();
        $d = Device::where('duid', $duid)->first();
        $this->assertSame($o->id, $d->account_id);
        $this->assertSame('Reception', $d->name);
        $this->assertNotNull($d->activated_at);
        $this->assertNull($d->duid_expires_at);
        $this->assertSame(Device::DEFAULT_SETTINGS, $d->settings);
        $this->getJson('/api/device/status', ['Authorization' => 'Bearer '.$reg->json('token')])->assertOk()->assertJson(['activated' => true, 'name' => 'Reception']);
    }

    public function test_activate_with_expired_code_is_generic_422(): void
    {
        $o = $this->owner();
        $this->pendingDevice('111111', now()->subMinute());
        $r = $this->actingAs($o)->postJson(route('devices.activate'), ['duid' => '111111', 'name' => 'Late'])->assertStatus(422);
        $this->assertStringContainsString('Code not found or expired', $r->getContent());
        $this->assertNull(Device::where('duid', '111111')->first()->account_id);
    }

    public function test_activate_with_wrong_code_gives_same_generic_error(): void
    {
        $o = $this->owner();
        $this->pendingDevice('222222');
        $wrong = $this->actingAs($o)->postJson(route('devices.activate'), ['duid' => '999999', 'name' => 'X'])->assertStatus(422);
        $this->pendingDevice('333333', now()->subMinute());
        $exp = $this->actingAs($o)->postJson(route('devices.activate'), ['duid' => '333333', 'name' => 'X'])->assertStatus(422);
        $this->assertSame($wrong->json('message'), $exp->json('message'));
        $this->assertStringContainsString('Code not found or expired', $wrong->json('message').json_encode($wrong->json('errors')));
    }

    public function test_activate_cannot_steal_an_already_activated_device(): void
    {
        $a = $this->owner();
        $b = $this->owner();
        $d = $this->device($a, ['duid' => '444444', 'duid_expires_at' => now()->addMinutes(5)]);
        $this->actingAs($b)->postJson(route('devices.activate'), ['duid' => '444444', 'name' => 'Mine'])->assertStatus(422);
        $this->assertSame($a->id, $d->fresh()->account_id);
    }

    public function test_activate_requires_name_and_duid(): void
    {
        $o = $this->owner();
        $this->pendingDevice('555555');
        $this->actingAs($o)->postJson(route('devices.activate'), ['duid' => '555555'])->assertStatus(422);
        $this->actingAs($o)->postJson(route('devices.activate'), ['name' => 'x'])->assertStatus(422);
    }

    public function test_device_limit_enforced(): void
    {
        $o = $this->owner(['device_limit' => 1]);
        $this->device($o);
        $this->pendingDevice('666666');
        $this->actingAs($o)->postJson(route('devices.activate'), ['duid' => '666666', 'name' => 'Second'])->assertStatus(422);
        $this->assertNull(Device::where('duid', '666666')->first()->account_id);
    }

    public function test_device_limit_uses_owner_for_sub_user(): void
    {
        $o = $this->owner(['device_limit' => 1]);
        $s = $this->subUser($o, ['devices.view', 'devices.manage']);
        $this->device($o);
        $this->pendingDevice('777777');
        $this->actingAs($s)->postJson(route('devices.activate'), ['duid' => '777777', 'name' => 'Second'])->assertStatus(422);
    }

    public function test_sub_user_without_manage_cannot_activate(): void
    {
        $o = $this->owner();
        $s = $this->subUser($o, ['devices.view']);
        $this->pendingDevice('888888');
        $this->actingAs($s)->postJson(route('devices.activate'), ['duid' => '888888', 'name' => 'x'])->assertForbidden();
        $this->actingAs($s)->get(route('devices.index'))->assertOk();
    }

    public function test_activate_check_reports_device_seen_after_status_call(): void
    {
        $o = $this->owner();
        $reg = $this->postJson('/api/device/register')->assertSuccessful();
        $duid = $reg->json('duid');
        $this->actingAs($o)->getJson(route('devices.activate.check', ['duid' => $duid]))->assertOk()->assertJson(['activated' => false, 'device_seen' => false]);
        $this->actingAs($o)->postJson(route('devices.activate'), ['duid' => $duid, 'name' => 'TV'])->assertSuccessful();
        $this->actingAs($o)->getJson(route('devices.activate.check', ['duid' => $duid]))->assertOk()->assertJson(['activated' => true, 'device_seen' => false]);
        $this->getJson('/api/device/status', ['Authorization' => 'Bearer '.$reg->json('token')])->assertOk();
        $this->actingAs($o)->getJson(route('devices.activate.check', ['duid' => $duid]))->assertOk()->assertJson(['activated' => true, 'device_seen' => true]);
    }

    public function test_rename_and_update_settings(): void
    {
        $o = $this->owner();
        $d = $this->device($o);
        $this->actingAs($o)->put(route('devices.update', $d), ['name' => 'Renamed TV', 'brightness' => 40, 'max_volume' => 1, 'start_on_boot' => 0])
            ->assertRedirect()->assertSessionHasNoErrors();
        $d->refresh();
        $this->assertSame('Renamed TV', $d->name);
        $this->assertEquals(40, $d->settings['brightness']);
        $this->assertTrue((bool) $d->settings['max_volume']);
        $this->assertFalse((bool) $d->settings['start_on_boot']);
    }

    public function test_update_validates(): void
    {
        $o = $this->owner();
        $d = $this->device($o);
        $this->actingAs($o)->put(route('devices.update', $d), ['name' => ''])->assertSessionHasErrors('name');
        $this->actingAs($o)->put(route('devices.update', $d), ['name' => 'ok', 'brightness' => 500])->assertSessionHasErrors();
    }

    public function test_bulk_settings_update_for_all_devices(): void
    {
        $s = $this->scenario();
        $other = $this->device($this->owner(), ['settings' => ['brightness' => 77]]);
        $this->actingAs($s['owner'])->put(route('devices.settings.all'), ['brightness' => 55, 'auto_restart' => 0])->assertRedirect()->assertSessionHasNoErrors();
        foreach (['d1', 'd2'] as $k) {
            $this->assertEquals(55, $s[$k]->fresh()->settings['brightness']);
        }
        $this->assertEquals(77, $other->fresh()->settings['brightness']);
    }

    public function test_command_queue(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['owner'])->post(route('devices.command', $s['d1']), ['type' => 'screenshot'])->assertRedirect();
        $c = DeviceCommand::first();
        $this->assertSame('screenshot', $c->type);
        $this->assertSame('new', $c->status);
        $this->assertSame($s['d1']->id, $c->device_id);
        $this->assertSame($s['owner']->id, $c->user_id);
        $this->actingAs($s['owner'])->post(route('devices.command', $s['d1']), ['type' => 'self_destruct'])->assertSessionHasErrors('type');
        $this->assertDatabaseCount('device_commands', 1);
    }

    public function test_deactivate_deletes_device_and_token_is_401(): void
    {
        $s = $this->scenario();
        $this->getJson('/api/device/status', $this->deviceHeaders($s['d1']))->assertOk();
        $this->actingAs($s['owner'])->delete(route('devices.destroy', $s['d1']))->assertRedirect();
        $this->assertDatabaseMissing('devices', ['id' => $s['d1']->id]);
        $this->assertDatabaseMissing('broadcast_device', ['device_id' => $s['d1']->id]);
        $this->assertDatabaseHas('broadcast_device', ['device_id' => $s['d2']->id]);
        $this->getJson('/api/device/status', $this->deviceHeaders($s['d1']))->assertStatus(401);
    }

    public function test_bulk_delete_removes_own_devices_only(): void
    {
        $s = $this->scenario();
        $foreign = $this->device($this->owner(), ['name' => 'Foreign']);
        $this->actingAs($s['owner'])->delete(route('devices.destroy-many'), ['ids' => [$s['d1']->id, $s['d2']->id, $foreign->id]])->assertRedirect(route('devices.index'));
        $this->assertDatabaseMissing('devices', ['id' => $s['d1']->id]);
        $this->assertDatabaseMissing('devices', ['id' => $s['d2']->id]);
        $this->assertDatabaseMissing('broadcast_device', ['device_id' => $s['d1']->id]);
        $this->assertDatabaseMissing('broadcast_device', ['device_id' => $s['d2']->id]);
        $this->assertDatabaseHas('devices', ['id' => $foreign->id]);
        $this->getJson('/api/device/status', $this->deviceHeaders($s['d1']))->assertStatus(401);
    }

    public function test_bulk_delete_validation_and_permission(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['owner'])->delete(route('devices.destroy-many'), [])->assertSessionHasErrors('ids');
        $viewer = $this->subUser($s['owner'], ['devices.view']);
        $this->actingAs($viewer)->delete(route('devices.destroy-many'), ['ids' => [$s['d1']->id]])->assertForbidden();
        $this->assertDatabaseHas('devices', ['id' => $s['d1']->id]);
    }

    public function test_index_shows_bulk_controls_only_with_manage(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['owner'])->get(route('devices.index'))->assertOk()
            ->assertSee('data-select-all', false)->assertSee('Delete selected')->assertSee(route('devices.destroy', $s['d1']), false);
        $viewer = $this->subUser($s['owner'], ['devices.view']);
        $this->actingAs($viewer)->get(route('devices.index'))->assertOk()->assertDontSee('Delete selected');
    }

    public function test_poll_json(): void
    {
        $s = $this->scenario();
        $r = $this->actingAs($s['owner'])->getJson(route('devices.poll'))->assertOk();
        $this->assertStringContainsString('Lobby', $r->getContent());
        $this->assertStringContainsString('Cafe', $r->getContent());
    }
}
