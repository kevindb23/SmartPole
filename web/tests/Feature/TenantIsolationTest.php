<?php

namespace Tests\Feature;

use App\Models\DeviceCommand;
use Database\Factories\DeviceCommandFactory;

class TenantIsolationTest extends FeatureTestCase
{
    private $a;
    private $b;
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->s = $this->scenario();       // belongs to A
        $this->a = $this->s['owner'];
        $this->b = $this->owner();          // intruder
    }

    public function test_other_account_cannot_view_file_resources(): void
    {
        $f = $this->s['file'];
        $this->actingAs($this->b)->get(route('files.download', $f))->assertNotFound();
        $this->actingAs($this->b)->get(route('files.preview', $f))->assertNotFound();
        $this->actingAs($this->b)->put(route('files.update', $f), ['name' => 'hax.mp4'])->assertNotFound();
        $this->assertNotSame('hax.mp4', $f->fresh()->name);
    }

    public function test_other_account_cannot_delete_files_or_folders(): void
    {
        $f = $this->s['file'];
        $folder = \Database\Factories\FolderFactory::new()->create(['account_id' => $this->a->id]);
        $this->actingAs($this->b)->delete(route('files.destroy-many'), ['ids' => [$f->id], 'folder_ids' => [$folder->id]]);
        $this->assertDatabaseHas('files', ['id' => $f->id]);
        $this->assertDatabaseHas('folders', ['id' => $folder->id]);
        $this->assertTrue(\Storage::disk('media')->exists($f->path));
        $this->actingAs($this->b)->put(route('files.folders.update', $folder), ['name' => 'x'])->assertNotFound();
    }

    public function test_other_account_cannot_browse_foreign_folder(): void
    {
        $folder = \Database\Factories\FolderFactory::new()->create(['account_id' => $this->a->id]);
        $this->actingAs($this->b)->getJson(route('files.picker', ['folder' => $folder->id]))->assertNotFound();
        $this->actingAs($this->b)->get(route('files.index', ['folder' => $folder->id]))->assertNotFound();
    }

    public function test_other_account_cannot_upload_into_foreign_folder(): void
    {
        $folder = \Database\Factories\FolderFactory::new()->create(['account_id' => $this->a->id]);
        $r = $this->actingAs($this->b)->postJson(route('files.upload'), ['file' => $this->upload('a.png', $this->pngBytes()), 'folder_id' => $folder->id]);
        $this->assertContains($r->status(), [404, 422]);
        $this->assertDatabaseCount('files', 1);
    }

    public function test_other_account_cannot_access_playlist(): void
    {
        $p = $this->s['pl'];
        $this->actingAs($this->b)->get(route('playlists.show', $p))->assertNotFound();
        $this->actingAs($this->b)->put(route('playlists.update', $p), ['name' => 'hax'])->assertNotFound();
        $this->actingAs($this->b)->delete(route('playlists.destroy', $p))->assertNotFound();
        $this->actingAs($this->b)->post(route('playlists.push', $p))->assertNotFound();
        $this->actingAs($this->b)->get(route('tracks.create', $p))->assertNotFound();
        $this->assertDatabaseHas('playlists', ['id' => $p->id, 'name' => 'Main loop']);
    }

    public function test_other_account_cannot_access_tracks(): void
    {
        $p = $this->s['pl'];
        $t = $p->tracks()->first();
        $this->actingAs($this->b)->post(route('tracks.store', $p), ['position' => 'end', 'items' => [['source' => 'url', 'name' => 'x', 'url' => 'https://x.test/a.png', 'url_type' => 'picture', 'duration_sec' => 5]]])->assertNotFound();
        $this->actingAs($this->b)->put(route('tracks.update', [$p, $t]), ['name' => 'hax'])->assertNotFound();
        $this->actingAs($this->b)->delete(route('tracks.destroy-many', $p), ['ids' => [$t->id]])->assertNotFound();
        $this->actingAs($this->b)->post(route('tracks.reorder', $p), ['ids' => [$t->id]])->assertNotFound();
        $this->assertSame(2, $p->tracks()->count());
    }

    public function test_track_cannot_be_addressed_through_own_playlist(): void
    {
        $mine = $this->playlist($this->b);
        $foreignTrack = $this->s['pl']->tracks()->first();
        $this->actingAs($this->b)->put(route('tracks.update', [$mine, $foreignTrack]), ['name' => 'hax'])->assertNotFound();
        $this->assertNotSame('hax', $foreignTrack->fresh()->name);
    }

    public function test_other_account_cannot_use_foreign_file_or_app_in_own_playlist(): void
    {
        $mine = $this->playlist($this->b);
        $appA = $this->widgetApp($this->a);
        $r = $this->actingAs($this->b)->post(route('tracks.store', $mine), ['position' => 'end', 'items' => [['source' => 'file', 'file_id' => $this->s['file']->id]]]);
        $this->assertSame(0, $mine->tracks()->count());
        $this->actingAs($this->b)->post(route('tracks.store', $mine), ['position' => 'end', 'items' => [['source' => 'widget', 'app_id' => $appA->id, 'name' => 'w', 'duration_sec' => 5]]]);
        $this->assertSame(0, $mine->tracks()->count());
    }

    public function test_other_account_cannot_access_app(): void
    {
        $app = $this->widgetApp($this->a);
        $this->actingAs($this->b)->get(route('apps.show', $app))->assertNotFound();
        $this->actingAs($this->b)->put(route('apps.update', $app), ['name' => 'hax', 'type' => 'clock'])->assertNotFound();
        $this->actingAs($this->b)->delete(route('apps.destroy', $app))->assertNotFound();
        $this->actingAs($this->b)->post(route('apps.playlist', $app))->assertNotFound();
        $this->assertDatabaseHas('apps', ['id' => $app->id]);
    }

    public function test_other_account_cannot_access_device(): void
    {
        $d = $this->s['d1'];
        $this->actingAs($this->b)->get(route('devices.show', $d))->assertNotFound();
        $this->actingAs($this->b)->put(route('devices.update', $d), ['name' => 'hax'])->assertNotFound();
        $this->actingAs($this->b)->delete(route('devices.destroy', $d))->assertNotFound();
        $this->actingAs($this->b)->post(route('devices.command', $d), ['type' => 'restart'])->assertNotFound();
        $this->assertSame('Lobby', $d->fresh()->name);
        $this->assertDatabaseCount('device_commands', 0);
    }

    public function test_other_account_cannot_access_command_file(): void
    {
        $cmd = DeviceCommandFactory::new()->create(['device_id' => $this->s['d1']->id, 'type' => 'screenshot']);
        $this->actingAs($this->b)->get(route('devices.commands.file', [$this->s['d1'], $cmd]))->assertNotFound();
    }

    public function test_command_cannot_be_reached_via_own_device(): void
    {
        $mine = $this->device($this->b);
        $cmd = DeviceCommandFactory::new()->create(['device_id' => $this->s['d1']->id, 'type' => 'screenshot', 'result' => 'x']);
        $this->actingAs($this->b)->get(route('devices.commands.file', [$mine, $cmd]))->assertNotFound();
    }

    public function test_other_account_cannot_access_broadcast(): void
    {
        $bc = $this->s['b'];
        $u = $this->actingAs($this->b);
        $u->get(route('broadcasts.show', $bc))->assertNotFound();
        $u->put(route('broadcasts.update', $bc), ['name' => 'hax'])->assertNotFound();
        $u->delete(route('broadcasts.destroy', $bc))->assertNotFound();
        $u->put(route('broadcasts.layout', $bc), ['layout' => 'two_cols'])->assertNotFound();
        $u->put(route('broadcasts.zones', $bc), ['zones' => [0 => []]])->assertNotFound();
        $u->put(route('broadcasts.devices', $bc), ['device_ids' => []])->assertNotFound();
        $u->post(route('broadcasts.play', $bc))->assertNotFound();
        $u->post(route('broadcasts.stop', $bc))->assertNotFound();
        $u->post(route('broadcasts.push', $bc))->assertNotFound();
        $this->assertSame('Everything', $bc->fresh()->name);
        $this->assertSame('stopped', $bc->fresh()->status);
        $this->assertDatabaseCount('device_tasks', 0);
    }

    public function test_cannot_attach_foreign_playlists_to_own_broadcast(): void
    {
        $mine = $this->broadcast($this->b);
        $this->actingAs($this->b)->put(route('broadcasts.zones', $mine), ['zones' => [0 => [$this->s['pl']->id]]]);
        $this->assertDatabaseMissing('broadcast_zone_playlists', ['broadcast_id' => $mine->id, 'playlist_id' => $this->s['pl']->id]);
    }

    public function test_cannot_attach_foreign_devices_to_own_broadcast(): void
    {
        $mine = $this->broadcast($this->b);
        $other = $this->device($this->a);
        $this->actingAs($this->b)->put(route('broadcasts.devices', $mine), ['device_ids' => [$other->id]]);
        $this->assertDatabaseMissing('broadcast_device', ['broadcast_id' => $mine->id, 'device_id' => $other->id]);
    }

    public function test_bulk_deletes_ignore_foreign_ids(): void
    {
        $this->actingAs($this->b)->delete(route('playlists.destroy-many'), ['ids' => [$this->s['pl']->id]]);
        $this->actingAs($this->b)->delete(route('broadcasts.destroy-many'), ['ids' => [$this->s['b']->id]]);
        $this->assertDatabaseHas('playlists', ['id' => $this->s['pl']->id]);
        $this->assertDatabaseHas('broadcasts', ['id' => $this->s['b']->id]);
    }

    public function test_lists_never_leak_other_accounts_rows(): void
    {
        $this->actingAs($this->b)->get(route('playlists.index', 'loopback'))->assertOk()->assertDontSee('Main loop');
        $this->actingAs($this->b)->get(route('devices.index'))->assertOk()->assertDontSee('Lobby');
        $this->actingAs($this->b)->get(route('broadcasts.index'))->assertOk()->assertDontSee('Everything');
        $this->actingAs($this->b)->get(route('files.index'))->assertOk()->assertDontSee('intro.mp4');
        $this->actingAs($this->b)->getJson(route('files.picker'))->assertOk()->assertJsonMissing(['name' => 'intro.mp4']);
        $this->actingAs($this->b)->getJson(route('devices.poll'))->assertOk()->assertDontSee('Lobby');
    }

    public function test_cannot_activate_with_poll_leaking_foreign_pending_state(): void
    {
        $this->actingAs($this->b)->getJson(route('devices.activate.check', ['duid' => '000000']))->assertOk()->assertJson(['activated' => false]);
    }

    public function test_device_api_tokens_are_isolated_by_device(): void
    {
        $this->getJson('/api/device/manifest', $this->deviceHeaders($this->s['d1']))->assertOk();
        $other = $this->device($this->b);
        $m = $this->getJson('/api/device/manifest', $this->deviceHeaders($other))->assertOk();
        $this->assertSame('stop', $m->json('action'));
        $this->getJson('/api/device/media/'.$this->s['file']->uuid, $this->deviceHeaders($other))->assertNotFound();
    }
}
