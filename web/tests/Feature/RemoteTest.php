<?php

namespace Tests\Feature;

use App\Models\DeviceCommand;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class RemoteTest extends FeatureTestCase
{
    private function jpeg(): string
    {
        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00".str_repeat('x', 200)."\xFF\xD9";
    }

    private function asDevice($d): array
    {
        return ['Authorization' => 'Bearer '.$this->token($d)];
    }

    public function test_remote_page_lists_screens_with_status(): void
    {
        $owner = $this->owner();
        $d = $this->device($owner, ['name' => 'Lobby TV', 'last_seen_at' => now(), 'now_playing' => 'Welcome loop']);
        $this->actingAs($owner)->get(route('remote.index'))
            ->assertOk()
            ->assertSee('Lobby TV')
            ->assertSee('Welcome loop')
            ->assertSee('Online')
            ->assertSee('Show message');
    }

    public function test_remote_page_needs_sign_in(): void
    {
        $this->get(route('remote.index'))->assertRedirect();
    }

    public function test_commands_are_queued_for_the_screen(): void
    {
        $owner = $this->owner();
        $d = $this->device($owner, ['name' => 'Lobby TV']);
        $this->actingAs($owner)->post(route('remote.command', $d), ['type' => 'refresh'])->assertRedirect(route('remote.index'));
        $this->actingAs($owner)->post(route('remote.command', $d), ['type' => 'message', 'text' => '  Fire drill at 3 pm  '])->assertRedirect();

        $this->assertDatabaseHas('device_commands', ['device_id' => $d->id, 'type' => 'refresh', 'payload' => null, 'status' => 'new']);
        $this->assertDatabaseHas('device_commands', ['device_id' => $d->id, 'type' => 'message', 'payload' => 'Fire drill at 3 pm', 'status' => 'new']);
    }

    public function test_message_needs_text_and_unknown_types_are_refused(): void
    {
        $owner = $this->owner();
        $d = $this->device($owner);
        $this->actingAs($owner)->post(route('remote.command', $d), ['type' => 'message', 'text' => ''])->assertSessionHasErrors('text');
        $this->actingAs($owner)->post(route('remote.command', $d), ['type' => 'clear_cache'])->assertSessionHasErrors('type');
        $this->assertSame(0, DeviceCommand::count());
    }

    public function test_screens_of_another_account_cannot_be_commanded(): void
    {
        $owner = $this->owner();
        $other = $this->owner();
        $theirs = $this->device($other);
        $this->actingAs($owner)->post(route('remote.command', $theirs), ['type' => 'refresh'])->assertNotFound();
        $this->actingAs($owner)->get(route('remote.snapshot', $theirs))->assertNotFound();
        $this->assertSame(0, DeviceCommand::count());
    }

    public function test_heartbeat_hands_out_the_message_text(): void
    {
        $owner = $this->owner();
        $d = $this->device($owner);
        $this->actingAs($owner)->post(route('remote.command', $d), ['type' => 'message', 'text' => 'Hello lobby']);

        $r = $this->withHeaders($this->asDevice($d))->postJson('/api/device/heartbeat', ['state' => 'playing'])->assertOk();
        $r->assertJsonPath('commands.0.type', 'message');
        $r->assertJsonPath('commands.0.payload', 'Hello lobby');
    }

    public function test_snapshot_upload_is_stored_and_served_to_the_account_only(): void
    {
        Storage::fake('local');
        $owner = $this->owner();
        $d = $this->device($owner);
        $this->assertNull($d->fresh()->snapshot_at);

        $this->withHeaders($this->asDevice($d))
            ->post('/api/device/snapshot', ['file' => UploadedFile::fake()->createWithContent('snapshot.jpg', $this->jpeg())])
            ->assertOk()->assertJson(['ok' => true]);

        $this->assertNotNull($d->fresh()->snapshot_at);
        Storage::disk('local')->assertExists('device-snapshots/'.$d->id.'.jpg');

        $res = $this->actingAs($owner)->get(route('remote.snapshot', $d))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('private', $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->actingAs($this->owner())->get(route('remote.snapshot', $d))->assertNotFound();
    }

    public function test_snapshot_refuses_other_file_types(): void
    {
        Storage::fake('local');
        $d = $this->device($this->owner());
        $this->withHeaders($this->asDevice($d))
            ->post('/api/device/snapshot', ['file' => UploadedFile::fake()->createWithContent('snapshot.png', "\x89PNG\r\n\x1a\n".str_repeat('x', 50))])
            ->assertStatus(422);
        Storage::disk('local')->assertMissing('device-snapshots/'.$d->id.'.jpg');
    }

    public function test_snapshot_now_on_the_screen_updates_the_latest_snapshot(): void
    {
        Storage::fake('local');
        $owner = $this->owner();
        $d = $this->device($owner);
        $this->actingAs($owner)->post(route('remote.command', $d), ['type' => 'screenshot']);
        $c = DeviceCommand::where('device_id', $d->id)->firstOrFail();
        $this->withHeaders($this->asDevice($d))
            ->post('/api/device/commands/'.$c->id.'/ack', ['status' => 'successful', 'file' => UploadedFile::fake()->createWithContent('screenshot.jpg', $this->jpeg())])
            ->assertOk();
        $this->assertNotNull($d->fresh()->snapshot_at);
        Storage::disk('local')->assertExists('device-snapshots/'.$d->id.'.jpg');
    }
}
