<?php

namespace App\Http\Controllers;

use App\Services\Player\AdbInstaller;
use Illuminate\Http\Request;

/** Push-installs the player APK onto Android devices with adb, over USB or wireless debugging. Administrators only. */
class PlayerInstallController extends Controller
{
    private const MAX_DEVICES = 10;

    public function check(AdbInstaller $adb)
    {
        $status = $adb->available();
        if (! $status['ok']) {
            return back()->with('adb', ['available' => false, 'error' => $status['error']]);
        }

        $devices = $adb->devices();

        return back()->with('adb', ['available' => true, 'version' => $status['version'], 'devices' => $devices['devices'], 'error' => $devices['error']]);
    }

    public function install(Request $request, AdbInstaller $adb)
    {
        $data = $request->validate([
            'mode' => ['required', 'in:usb,wireless'],
            'serials' => ['nullable', 'array', 'max:'.self::MAX_DEVICES],
            'serials.*' => ['string', 'max:80'],
            'host' => ['nullable', 'string', 'max:253'],
            'port' => ['nullable', 'integer', 'between:1,65535'],
            'pair_port' => ['nullable', 'integer', 'between:1,65535'],
            'pair_code' => ['nullable', 'digits:6'],
        ]);

        // All input is checked before any adb process starts.
        $apk = storage_path('app/player/signage-player.apk');
        if (! is_file($apk)) {
            return back()->with('error', 'Get the player APK first, then install it on a device.');
        }

        if ($data['mode'] === 'usb') {
            $serials = array_values(array_unique(array_filter($data['serials'] ?? [], fn ($s) => AdbInstaller::validSerial($s))));
            if (! $serials) {
                return back()->with('error', 'Check devices first, then tick the device to install on.');
            }
        } else {
            $host = trim((string) ($data['host'] ?? ''));
            if (! AdbInstaller::validHost($host)) {
                return back()->with('error', 'Enter the device IP address, for example 192.168.1.50.');
            }
            $port = (int) ($data['port'] ?? 5555);
            if (! empty($data['pair_code']) && empty($data['pair_port'])) {
                return back()->with('error', 'Enter the pairing port shown on the device.');
            }
        }

        $status = $adb->available();
        if (! $status['ok']) {
            return back()->with('error', $status['error']);
        }

        if ($data['mode'] === 'usb') {
            $results = [];
            foreach ($serials as $serial) {
                $results[] = ['target' => $serial] + $adb->install($serial, $apk);
            }
        } else {
            if (! empty($data['pair_code'])) {
                $paired = $adb->pair($host, (int) $data['pair_port'], $data['pair_code']);
                if (! $paired['ok']) {
                    return back()->with('error', 'Pairing failed: '.$paired['message']);
                }
            }

            $connected = $adb->connect($host, $port);
            if (! $connected['ok']) {
                return back()->with('error', 'Could not connect: '.$connected['message']);
            }
            $results = [['target' => $host.':'.$port] + $adb->install($host.':'.$port, $apk)];
        }

        $failed = count(array_filter($results, fn ($r) => ! $r['ok']));

        return back()
            ->with('adb_log', $results)
            ->with($failed ? 'error' : 'status', $failed
                ? $failed.' of '.count($results).' install(s) failed. See the list below.'
                : 'Player installed on '.count($results).' device(s).');
    }
}
