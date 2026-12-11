<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\DeviceTask;
use Database\Factories\DeviceCommandFactory;
use Database\Factories\DeviceTaskFactory;

class DeviceApiTest extends FeatureTestCase
{
    private function playing(): array
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 3]);

        return $s;
    }

    public function test_register_shape(): void
    {
        $r = $this->postJson('/api/device/register', ['app_version' => '1.0', 'android_version' => '9'])->assertSuccessful();
        $r->assertJsonStructure(['duid', 'token', 'expires_at', 'poll_seconds']);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $r->json('duid'));
        $this->assertSame(40, strlen($r->json('token')));
        $d = Device::where('duid', $r->json('duid'))->first();
        $this->assertSame(hash('sha256', $r->json('token')), $d->token_hash);
        $this->assertNull($d->account_id);
        $this->assertNotNull($d->duid_expires_at);
        $this->assertSame('1.0', $d->app_version);
    }

    public function test_register_without_body_and_unique_duids_and_tokens(): void
    {
        $a = $this->postJson('/api/device/register')->assertSuccessful();
        $b = $this->postJson('/api/device/register')->assertSuccessful();
        $this->assertNotSame($a->json('duid'), $b->json('duid'));
        $this->assertNotSame($a->json('token'), $b->json('token'));
        $this->assertSame(2, Device::count());
    }

    public function test_register_expiry_follows_config(): void
    {
        $r = $this->postJson('/api/device/register')->assertSuccessful();
        $exp = \Carbon\Carbon::parse($r->json('expires_at'));
        $this->assertEqualsWithDelta(config('signage.pair_code_ttl_minutes') * 60, now()->diffInSeconds($exp, false), 30);
    }

    public function test_api_requires_valid_token(): void
    {
        $this->getJson('/api/device/status')->assertStatus(401);
        $this->getJson('/api/device/status', ['Authorization' => 'Bearer nope'])->assertStatus(401);
        $this->getJson('/api/device/manifest')->assertStatus(401);
        $this->postJson('/api/device/heartbeat')->assertStatus(401);
        $this->getJson('/api/device/media/abc')->assertStatus(401);
        $this->postJson('/api/device/commands/1/ack', ['status' => 'successful'])->assertStatus(401);
        $this->postJson('/api/device/tasks/1/ack', ['status' => 'successful'])->assertStatus(401);
    }

    public function test_status_for_activated_device(): void
    {
        $s = $this->scenario();
        $this->getJson('/api/device/status', $this->deviceHeaders($s['d1']))->assertOk()
            ->assertJson(['activated' => true, 'expired' => false, 'name' => 'Lobby'])->assertJsonStructure(['duid', 'poll_seconds']);
    }

    public function test_status_for_pending_device(): void
    {
        $d = $this->pendingDevice('987654');
        $this->getJson('/api/device/status', $this->deviceHeaders($d))->assertOk()
            ->assertJson(['activated' => false, 'expired' => false, 'duid' => '987654']);
    }

    public function test_status_rotates_expired_code(): void
    {
        $d = $this->pendingDevice('135790', now()->subMinutes(5));
        $r = $this->getJson('/api/device/status', $this->deviceHeaders($d))->assertOk();
        $this->assertNotSame('135790', $r->json('duid'));
        $this->assertMatchesRegularExpression('/^\d{6}$/', $r->json('duid'));
        $fresh = $d->fresh();
        $this->assertSame($r->json('duid'), $fresh->duid);
        $this->assertTrue($fresh->duid_expires_at->isFuture());
        $this->getJson('/api/device/status', $this->deviceHeaders($d))->assertJson(['duid' => $r->json('duid')]);
    }

    public function test_status_updates_last_seen(): void
    {
        $o = $this->owner();
        $d = $this->device($o, ['last_seen_at' => null]);
        $this->getJson('/api/device/status', $this->deviceHeaders($d))->assertOk();
        $this->assertNotNull($d->fresh()->last_seen_at);
    }

    public function test_heartbeat_updates_device_and_returns_tasks_and_commands(): void
    {
        $s = $this->scenario();
        $t = DeviceTaskFactory::new()->create(['device_id' => $s['d1']->id, 'broadcast_id' => $s['b']->id, 'action' => 'play', 'version' => 4]);
        $c = DeviceCommandFactory::new()->create(['device_id' => $s['d1']->id, 'type' => 'restart']);
        $r = $this->postJson('/api/device/heartbeat', [
            'app_version' => '2.1', 'android_version' => '11', 'state' => 'downloading', 'download_percent' => 42,
            'now_playing' => 'intro.mp4', 'storage_free_bytes' => 123456789, 'applied_version' => 2,
        ], $this->deviceHeaders($s['d1']))->assertOk();
        $r->assertJsonStructure(['manifest_version', 'poll_seconds', 'settings', 'tasks', 'commands']);
        $this->assertSame($t->id, $r->json('tasks.0.id'));
        $this->assertSame('play', $r->json('tasks.0.action'));
        $this->assertSame($c->id, $r->json('commands.0.id'));
        $this->assertSame('restart', $r->json('commands.0.type'));
        $d = $s['d1']->fresh();
        $this->assertSame('downloading', $d->state);
        $this->assertSame(42, (int) $d->download_percent);
        $this->assertSame('intro.mp4', $d->now_playing);
        $this->assertSame(123456789, (int) $d->storage_free_bytes);
        $this->assertSame('2.1', $d->app_version);
        $this->assertSame('11', $d->android_version);
        $this->assertSame(2, (int) $d->applied_version);
        $this->assertTrue($d->isOnline());
        $this->assertSame('sent', $t->fresh()->status);
        $this->assertSame('sent', $c->fresh()->status);
    }

    public function test_heartbeat_does_not_resend_sent_tasks(): void
    {
        $s = $this->scenario();
        DeviceTaskFactory::new()->create(['device_id' => $s['d1']->id, 'action' => 'play']);
        $this->postJson('/api/device/heartbeat', ['state' => 'idle'], $this->deviceHeaders($s['d1']))->assertOk();
        $r = $this->postJson('/api/device/heartbeat', ['state' => 'idle'], $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame([], $r->json('tasks'));
    }

    public function test_heartbeat_returns_only_own_tasks(): void
    {
        $s = $this->scenario();
        DeviceTaskFactory::new()->create(['device_id' => $s['d2']->id, 'action' => 'play']);
        $r = $this->postJson('/api/device/heartbeat', ['state' => 'idle'], $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame([], $r->json('tasks'));
    }

    public function test_heartbeat_409_when_not_activated(): void
    {
        $d = $this->pendingDevice();
        $this->postJson('/api/device/heartbeat', ['state' => 'idle'], $this->deviceHeaders($d))->assertStatus(409)->assertJson(['error' => 'not_activated']);
    }

    public function test_heartbeat_validates_state(): void
    {
        $s = $this->scenario();
        $this->postJson('/api/device/heartbeat', ['state' => 'on_fire', 'download_percent' => 500], $this->deviceHeaders($s['d1']))->assertStatus(422);
    }

    public function test_manifest_409_when_not_activated(): void
    {
        $d = $this->pendingDevice();
        $this->getJson('/api/device/manifest', $this->deviceHeaders($d))->assertStatus(409);
    }

    public function test_manifest_shape_for_playing_broadcast(): void
    {
        $s = $this->playing();
        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $r->assertJsonStructure([
            'version', 'action',
            'broadcast' => ['id', 'name', 'layout', 'zones' => [['index', 'rect', 'loopback', 'advertising']], 'schedule' => ['date_from', 'date_to', 'time_from', 'time_to', 'weekdays', 'timezone']],
            'files' => [['uuid', 'size', 'sha256', 'url']],
        ]);
        $this->assertSame('play', $r->json('action'));
        $this->assertSame($s['b']->id, $r->json('broadcast.id'));
        $this->assertSame('full', $r->json('broadcast.layout'));
        $this->assertSame([0, 0, 100, 100], $r->json('broadcast.zones.0.rect'));
        $pl = $r->json('broadcast.zones.0.loopback.0');
        $this->assertSame($s['pl']->id, $pl['id']);
        $this->assertArrayHasKey('mix', $pl);
        $this->assertCount(2, $pl['tracks']);
        $t0 = $pl['tracks'][0];
        foreach (['id', 'source', 'name', 'type', 'duration', 'resume', 'mute_others', 'interval_min', 'date_from', 'date_to', 'time_from', 'time_to', 'weekdays'] as $k) {
            $this->assertArrayHasKey($k, $t0);
        }
        $this->assertSame('file', $t0['source']);
        $this->assertSame($s['file']->uuid, $t0['uuid']);
        $this->assertSame('url', $pl['tracks'][1]['source']);
        $this->assertArrayHasKey('url', $pl['tracks'][1]);
        $this->assertSame($s['file']->uuid, $r->json('files.0.uuid'));
        $this->assertSame($s['file']->sha256, $r->json('files.0.sha256'));
        $this->assertSame((int) $s['file']->size, $r->json('files.0.size'));
        $this->assertStringContainsString($s['file']->uuid, $r->json('files.0.url'));
    }

    public function test_manifest_includes_widget_inline(): void
    {
        $s = $this->playing();
        $app = $this->widgetApp($s['owner'], 'scrolling_text', ['text' => 'Hello']);
        $this->urlTrack($s['pl'], ['position' => 5, 'source' => 'widget', 'app_id' => $app->id, 'url' => null, 'url_type' => null, 'name' => 'Ticker', 'duration_sec' => 20]);
        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $w = collect($r->json('broadcast.zones.0.loopback.0.tracks'))->firstWhere('source', 'widget');
        $this->assertNotNull($w);
        $this->assertSame('scrolling_text', $w['widget']['type']);
        $this->assertSame('Hello', $w['widget']['config']['text']);
    }

    public function test_manifest_advertising_zone(): void
    {
        $s = $this->playing();
        $ad = $this->playlist($s['owner'], 'advertising', ['name' => 'Ads']);
        $this->urlTrack($ad, ['interval_min' => 10]);
        \DB::table('broadcast_zone_playlists')->insert(['broadcast_id' => $s['b']->id, 'zone' => 0, 'playlist_id' => $ad->id, 'position' => 5]);
        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame($ad->id, $r->json('broadcast.zones.0.advertising.0.id'));
        $this->assertSame(10, $r->json('broadcast.zones.0.advertising.0.tracks.0.interval_min'));
        $this->assertCount(1, $r->json('broadcast.zones.0.loopback'));
    }

    public function test_manifest_version_is_stable_and_equal_across_devices(): void
    {
        $s = $this->playing();
        $a = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->json('version');
        $b = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->json('version');
        $c = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d2']))->json('version');
        $this->assertNotEmpty($a);
        $this->assertSame($a, $b);
        $this->assertSame($a, $c);
    }

    public function test_manifest_version_changes_on_edit(): void
    {
        $s = $this->playing();
        $before = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->json('version');
        $this->urlTrack($s['pl'], ['position' => 9, 'name' => 'New track']);
        $after = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->json('version');
        $this->assertNotSame($before, $after);
        $s['b']->update(['layout' => 'two_cols']);
        $third = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->json('version');
        $this->assertNotSame($after, $third);
    }

    public function test_manifest_when_not_playing_is_stop(): void
    {
        $s = $this->scenario();
        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame('stop', $r->json('action'));
        $this->assertNull($r->json('broadcast'));
        $this->assertSame([], $r->json('files'));
        $this->assertNotEmpty($r->json('version'));
    }

    public function test_manifest_for_device_without_broadcast_is_stop(): void
    {
        $o = $this->owner();
        $d = $this->device($o);
        $this->assertSame('stop', $this->getJson('/api/device/manifest', $this->deviceHeaders($d))->json('action'));
    }

    public function test_media_full_response(): void
    {
        $s = $this->playing();
        $r = $this->get('/api/device/media/'.$s['file']->uuid, $this->deviceHeaders($s['d1']))->assertOk();
        $body = $r->streamedContent();
        $this->assertSame($this->mp4Bytes(), $body);
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->assertStringNotContainsString('public', (string) $r->headers->get('Cache-Control'));
        $this->assertSame('bytes', $r->headers->get('Accept-Ranges'));
    }

    public function test_media_range_206(): void
    {
        $s = $this->playing();
        $h = $this->deviceHeaders($s['d1']) + ['Range' => 'bytes=0-9'];
        $r = $this->get('/api/device/media/'.$s['file']->uuid, $h)->assertStatus(206);
        $this->assertSame(substr($this->mp4Bytes(), 0, 10), $r->streamedContent());
        $total = strlen($this->mp4Bytes());
        $this->assertSame("bytes 0-9/$total", $r->headers->get('Content-Range'));
    }

    public function test_media_open_ended_range(): void
    {
        $s = $this->playing();
        $total = strlen($this->mp4Bytes());
        $h = $this->deviceHeaders($s['d1']) + ['Range' => 'bytes=20-'];
        $r = $this->get('/api/device/media/'.$s['file']->uuid, $h)->assertStatus(206);
        $this->assertSame(substr($this->mp4Bytes(), 20), $r->streamedContent());
        $this->assertSame('bytes 20-'.($total - 1).'/'.$total, $r->headers->get('Content-Range'));
    }

    public function test_media_unsatisfiable_range_is_416(): void
    {
        $s = $this->playing();
        $h = $this->deviceHeaders($s['d1']) + ['Range' => 'bytes=99999-100000'];
        $this->get('/api/device/media/'.$s['file']->uuid, $h)->assertStatus(416);
    }

    public function test_media_404_for_file_not_in_manifest(): void
    {
        $s = $this->playing();
        $unused = $this->mediaFile($s['owner'], ['name' => 'unused.mp4']);
        $this->get('/api/device/media/'.$unused->uuid, $this->deviceHeaders($s['d1']))->assertNotFound();
        $this->get('/api/device/media/'.\Illuminate\Support\Str::uuid(), $this->deviceHeaders($s['d1']))->assertNotFound();
    }

    public function test_media_404_when_broadcast_stopped(): void
    {
        $s = $this->scenario();
        $this->get('/api/device/media/'.$s['file']->uuid, $this->deviceHeaders($s['d1']))->assertNotFound();
    }

    public function test_media_not_available_to_another_accounts_device(): void
    {
        $s = $this->playing();
        $other = $this->device($this->owner());
        $this->get('/api/device/media/'.$s['file']->uuid, $this->deviceHeaders($other))->assertNotFound();
        $this->get('/api/device/media/'.$s['file']->uuid)->assertStatus(401);
    }

    public function test_media_not_served_to_device_of_other_broadcast_same_account(): void
    {
        $s = $this->playing();
        $d3 = $this->device($s['owner']);
        $b2 = $this->broadcast($s['owner'], [$d3], [], ['status' => 'playing']);
        $this->get('/api/device/media/'.$s['file']->uuid, $this->deviceHeaders($d3))->assertNotFound();
    }

    public function test_ack_command(): void
    {
        $s = $this->scenario();
        $c = DeviceCommandFactory::new()->create(['device_id' => $s['d1']->id, 'type' => 'log', 'status' => 'sent']);
        $this->postJson("/api/device/commands/{$c->id}/ack", ['status' => 'successful', 'result' => 'done'], $this->deviceHeaders($s['d1']))->assertSuccessful();
        $c->refresh();
        $this->assertSame('successful', $c->status);
        $this->assertSame('done', $c->result);
        $this->assertNotNull($c->finished_at);
    }

    public function test_ack_command_failed_and_validation(): void
    {
        $s = $this->scenario();
        $c = DeviceCommandFactory::new()->create(['device_id' => $s['d1']->id, 'status' => 'sent']);
        $this->postJson("/api/device/commands/{$c->id}/ack", ['status' => 'maybe'], $this->deviceHeaders($s['d1']))->assertStatus(422);
        $this->postJson("/api/device/commands/{$c->id}/ack", ['status' => 'failed', 'result' => 'boom'], $this->deviceHeaders($s['d1']))->assertSuccessful();
        $this->assertSame('failed', $c->fresh()->status);
    }

    public function test_ack_command_with_file_upload(): void
    {
        $s = $this->scenario();
        $c = DeviceCommandFactory::new()->create(['device_id' => $s['d1']->id, 'type' => 'screenshot', 'status' => 'sent']);
        $r = $this->post("/api/device/commands/{$c->id}/ack", ['status' => 'successful', 'file' => $this->upload('shot.png', $this->pngBytes())], $this->deviceHeaders($s['d1']))->assertSuccessful();
        \Storage::disk('local')->assertExists('device-files/'.$s['d1']->id.'/'.$c->id);
        $this->actingAs($s['owner'])->get(route('devices.commands.file', [$s['d1'], $c]))->assertOk();
    }

    public function test_cannot_ack_other_devices_command(): void
    {
        $s = $this->scenario();
        $c = DeviceCommandFactory::new()->create(['device_id' => $s['d2']->id, 'status' => 'sent']);
        $this->postJson("/api/device/commands/{$c->id}/ack", ['status' => 'successful'], $this->deviceHeaders($s['d1']))->assertNotFound();
        $this->assertSame('sent', $c->fresh()->status);
    }

    public function test_ack_task(): void
    {
        $s = $this->scenario();
        $t = DeviceTaskFactory::new()->create(['device_id' => $s['d1']->id, 'status' => 'sent', 'action' => 'play']);
        $this->postJson("/api/device/tasks/{$t->id}/ack", ['status' => 'successful'], $this->deviceHeaders($s['d1']))->assertSuccessful();
        $t->refresh();
        $this->assertSame('successful', $t->status);
        $this->assertNotNull($t->finished_at);
        $t2 = DeviceTaskFactory::new()->create(['device_id' => $s['d1']->id, 'status' => 'sent']);
        $this->postJson("/api/device/tasks/{$t2->id}/ack", ['status' => 'failed', 'message' => 'disk full'], $this->deviceHeaders($s['d1']))->assertSuccessful();
        $this->assertSame('failed', $t2->fresh()->status);
        $this->assertSame('disk full', $t2->fresh()->message);
    }

    public function test_cannot_ack_other_devices_task(): void
    {
        $s = $this->scenario();
        $t = DeviceTaskFactory::new()->create(['device_id' => $s['d2']->id, 'status' => 'sent']);
        $this->postJson("/api/device/tasks/{$t->id}/ack", ['status' => 'successful'], $this->deviceHeaders($s['d1']))->assertNotFound();
        $this->assertSame('sent', $t->fresh()->status);
    }

    public function test_device_lifecycle_end_to_end(): void
    {
        $o = $this->owner();
        $reg = $this->postJson('/api/device/register')->assertSuccessful();
        $h = ['Authorization' => 'Bearer '.$reg->json('token')];
        $this->actingAs($o)->postJson(route('devices.activate'), ['duid' => $reg->json('duid'), 'name' => 'E2E'])->assertSuccessful();
        $pl = $this->playlist($o);
        $this->urlTrack($pl);
        $d = Device::where('duid', $reg->json('duid'))->first();
        $b = $this->broadcast($o, [$d], [$pl]);
        $this->actingAs($o)->post(route('broadcasts.play', $b))->assertRedirect();
        $hb = $this->postJson('/api/device/heartbeat', ['state' => 'idle'], $h)->assertOk();
        $this->assertSame('play', $hb->json('tasks.0.action'));
        $this->postJson('/api/device/tasks/'.$hb->json('tasks.0.id').'/ack', ['status' => 'successful'], $h)->assertSuccessful();
        $m = $this->getJson('/api/device/manifest', $h)->assertOk();
        $this->assertSame('play', $m->json('action'));
        $this->assertSame($m->json('version'), $this->postJson('/api/device/heartbeat', ['state' => 'playing'], $h)->json('manifest_version'));
    }
}
