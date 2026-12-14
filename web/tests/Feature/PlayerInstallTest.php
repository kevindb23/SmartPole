<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Player\AdbInstaller;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

class PlayerInstallTest extends FeatureTestCase
{
    private const DEVICES = "List of devices attached\nR52N30ABC\tdevice product:gts model:SM_T510 device:gts transport_id:1\n10.0.0.5:5555\toffline\n\n";

    protected function setUp(): void
    {
        parent::setUp();
        $tmp = sys_get_temp_dir().'/signage-adb-test-'.getmypid();
        File::deleteDirectory($tmp);
        @mkdir($tmp.'/app/player', 0775, true);
        $this->app->useStoragePath($tmp);
        file_put_contents(storage_path('app/player/signage-player.apk'), 'APKDATA');
        config(['signage.adb' => 'adb']);
    }

    private function fakeAdb(array $extra = []): void
    {
        Process::fake(array_merge([
            '*version*' => Process::result("Android Debug Bridge version 1.0.41\n"),
            '*devices*' => Process::result(self::DEVICES),
            '*install*' => Process::result("Performing Streamed Install\nSuccess\n"),
            '*connect*' => Process::result("connected to 10.0.0.5:5555\n"),
            '*pair*' => Process::result("Successfully paired to 10.0.0.5:37123 [guid=adb-test]\n"),
        ], $extra));
    }

    public function test_check_lists_devices_with_their_state(): void
    {
        $this->fakeAdb();
        $this->actingAs(User::factory()->admin()->create())->from('/player')
            ->post('/player/adb/check')->assertRedirect('/player')
            ->assertSessionHas('adb.available', true)
            ->assertSessionHas('adb.devices.0.serial', 'R52N30ABC')
            ->assertSessionHas('adb.devices.0.model', 'SM T510')
            ->assertSessionHas('adb.devices.1.state', 'offline');
        $this->actingAs(User::factory()->admin()->create())->get('/player')->assertOk()->assertSee('Install on a device');
    }

    public function test_usb_install_pushes_the_apk_to_the_selected_device(): void
    {
        $this->fakeAdb();
        $this->actingAs(User::factory()->admin()->create())->from('/player')
            ->post('/player/adb/install', ['mode' => 'usb', 'serials' => ['R52N30ABC']])
            ->assertRedirect('/player')
            ->assertSessionHas('status')
            ->assertSessionHas('adb_log.0.target', 'R52N30ABC')
            ->assertSessionHas('adb_log.0.ok', true);
        Process::assertRan(fn ($p) => str_contains(implode(' ', (array) $p->command), 'install -r'));
    }

    public function test_usb_install_needs_a_selected_device(): void
    {
        $this->fakeAdb();
        $this->actingAs(User::factory()->admin()->create())->from('/player')
            ->post('/player/adb/install', ['mode' => 'usb'])
            ->assertSessionHas('error');
        Process::assertNotRan(fn ($p) => str_contains(implode(' ', (array) $p->command), 'install'));
    }

    public function test_wireless_pairs_connects_then_installs_and_never_keeps_the_code(): void
    {
        $this->fakeAdb();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->from('/player')
            ->post('/player/adb/install', ['mode' => 'wireless', 'host' => '10.0.0.5', 'port' => 5555, 'pair_port' => 37123, 'pair_code' => '123456'])
            ->assertRedirect('/player')
            ->assertSessionHas('status')
            ->assertSessionHas('adb_log.0.target', '10.0.0.5:5555');
        Process::assertRan(fn ($p) => str_contains(implode(' ', (array) $p->command), 'pair 10.0.0.5:37123 123456'));
        Process::assertRan(fn ($p) => str_contains(implode(' ', (array) $p->command), 'connect 10.0.0.5:5555'));
        $this->assertNull(session('pair_code'));
    }

    public function test_failed_connect_stops_before_install(): void
    {
        $this->fakeAdb(['*connect*' => Process::result("failed to connect to '10.0.0.9:5555': Connection refused\n", '', 1)]);
        $this->actingAs(User::factory()->admin()->create())->from('/player')
            ->post('/player/adb/install', ['mode' => 'wireless', 'host' => '10.0.0.9'])
            ->assertSessionHas('error');
        Process::assertNotRan(fn ($p) => str_contains(implode(' ', (array) $p->command), 'install'));
    }

    public function test_bad_host_is_refused_without_running_adb(): void
    {
        $this->fakeAdb();
        $this->actingAs(User::factory()->admin()->create())->from('/player')
            ->post('/player/adb/install', ['mode' => 'wireless', 'host' => '10.0.0.5; rm -rf /'])
            ->assertSessionHas('error');
        Process::assertNothingRan();
    }

    public function test_install_needs_the_player_apk_first(): void
    {
        $this->fakeAdb();
        unlink(storage_path('app/player/signage-player.apk'));
        $this->actingAs(User::factory()->admin()->create())->from('/player')
            ->post('/player/adb/install', ['mode' => 'usb', 'serials' => ['R52N30ABC']])
            ->assertSessionHas('error');
        Process::assertNothingRan();
    }

    public function test_members_cannot_push_installs(): void
    {
        $this->fakeAdb();
        $this->actingAs(User::factory()->create())->post('/player/adb/check')->assertForbidden();
        $this->actingAs(User::factory()->create())->post('/player/adb/install', ['mode' => 'usb', 'serials' => ['R52N30ABC']])->assertForbidden();
        Process::assertNothingRan();
    }

    public function test_validators(): void
    {
        $this->assertTrue(AdbInstaller::validHost('192.168.1.50'));
        $this->assertTrue(AdbInstaller::validHost('tv-lounge.local'));
        $this->assertFalse(AdbInstaller::validHost('bad host'));
        $this->assertFalse(AdbInstaller::validHost('10.0.0.5;ls'));
        $this->assertTrue(AdbInstaller::validPort(5555));
        $this->assertFalse(AdbInstaller::validPort(0));
        $this->assertFalse(AdbInstaller::validPort(70000));
        $this->assertTrue(AdbInstaller::validSerial('10.0.0.5:5555'));
        $this->assertFalse(AdbInstaller::validSerial('R5; rm'));
    }

    public function test_garbled_adb_output_is_not_listed_as_devices(): void
    {
        $this->fakeAdb(['*devices*' => Process::result("", "adb.exe: could not open the device list\n", 1)]);
        $this->actingAs(User::factory()->admin()->create())->from('/player')
            ->post('/player/adb/check')
            ->assertSessionHas('adb.devices', [])
            ->assertSessionHas('adb.error');
    }
}
