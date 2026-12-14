<?php

namespace App\Services\Player;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Pushes the player APK to Android devices with adb (Android Debug Bridge).
 *
 * adb runs on the machine that serves this web app. USB devices must be plugged into that machine;
 * wireless devices must be reachable from it. Pairing codes go to adb in one call only: they are never stored, logged or flashed.
 */
class AdbInstaller
{
    private const HOST_PATTERN = '/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/';

    public function __construct(private ?string $binary = null) {}

    public static function validHost(string $host): bool
    {
        return strlen($host) <= 253 && (bool) preg_match(self::HOST_PATTERN, $host);
    }

    public static function validPort(mixed $port): bool
    {
        return filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) !== false;
    }

    public static function validSerial(string $serial): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9._:\-]{1,80}$/', $serial);
    }

    /** @return array{ok:bool,version:?string,error:?string} */
    public function available(): array
    {
        $r = $this->run(['version'], 10);
        if (! $r['started']) {
            return ['ok' => false, 'version' => null, 'error' => 'adb was not found on this computer. Install Android platform-tools, or set SIGNAGE_ADB to the full path of adb, then restart the web app.'];
        }
        if (! $r['ok']) {
            return ['ok' => false, 'version' => null, 'error' => 'adb did not start: '.$this->summary($r['output'])];
        }

        return ['ok' => true, 'version' => $this->summary($r['output'], false), 'error' => null];
    }

    /** @return array{ok:bool,devices:list<array{serial:string,state:string,model:?string}>,error:?string} */
    public function devices(): array
    {
        $r = $this->run(['devices', '-l'], 15);
        if (! $r['ok']) {
            return ['ok' => false, 'devices' => [], 'error' => 'adb could not list devices: '.$this->summary($r['output'])];
        }

        // Only stdout is parsed. Lines that are not "serial state ..." (warnings, daemon notices) are skipped.
        $list = [];
        foreach (preg_split('/\r?\n/', $r['stdout']) as $line) {
            if (! preg_match('/^(\S+)\s+(device|offline|unauthorized|authorizing|connecting|recovery|sideload|rescue|bootloader|host|no permissions)\b(.*)$/', trim($line), $m)) {
                continue;
            }
            $model = preg_match('/\bmodel:(\S+)/', $m[3], $mm) ? str_replace('_', ' ', $mm[1]) : null;
            $list[] = ['serial' => $m[1], 'state' => $m[2], 'model' => $model];
        }

        return ['ok' => true, 'devices' => $list, 'error' => null];
    }

    /** @return array{ok:bool,message:string} */
    public function connect(string $host, int $port): array
    {
        $r = $this->run(['connect', $host.':'.$port], 20);
        $ok = $r['ok'] && (bool) preg_match('/^(already )?connected to/mi', $r['output']);

        return ['ok' => $ok, 'message' => $ok ? 'Connected to '.$host.':'.$port.'.' : $this->summary($r['output'])];
    }

    /** Pairs with a device that shows a pairing code (Android 11 and later). The code is used once and not kept. */
    public function pair(string $host, int $port, string $code): array
    {
        $r = $this->run(['pair', $host.':'.$port, $code], 30);
        $ok = $r['ok'] && str_contains(strtolower($r['output']), 'successfully paired');

        return ['ok' => $ok, 'message' => $ok ? 'Paired with '.$host.'.' : $this->summary($r['output'])];
    }

    /** @return array{ok:bool,message:string} */
    public function install(string $serial, string $apk): array
    {
        $r = $this->run(['-s', $serial, 'install', '-r', $apk], 180);
        $ok = $r['ok'] && str_contains($r['output'], 'Success');

        return ['ok' => $ok, 'message' => $ok ? 'Installed the player.' : $this->summary($r['output'])];
    }

    /**
     * Runs adb with an argument list (no shell). Never throws.
     *
     * @return array{started:bool,ok:bool,stdout:string,output:string}
     */
    private function run(array $args, int $timeout): array
    {
        try {
            $r = Process::timeout($timeout)->run([$this->binary ?? (string) config('signage.adb', 'adb'), ...$args]);
        } catch (\Throwable) {
            return ['started' => false, 'ok' => false, 'stdout' => '', 'output' => ''];
        }

        return ['started' => true, 'ok' => $r->successful(), 'stdout' => trim($r->output()), 'output' => trim($r->output()."\n".$r->errorOutput())];
    }

    /** The last useful line of adb output, short enough for a status line. */
    private function summary(string $output, bool $last = true): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $output)), fn ($l) => $l !== ''));
        $line = $lines ? ($last ? end($lines) : $lines[0]) : 'adb returned no output.';

        return Str::limit($line, 200);
    }
}
