<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

class DeviceRegistry
{
    /** @return array{0: Device, 1: string} device and the plain token (shown once) */
    public function register(array $info = [], ?string $ip = null): array
    {
        // Housekeeping: abandoned, never-activated registrations older than a day.
        Device::whereNull('account_id')->whereNull('activated_at')
            ->where('duid_expires_at', '<', now()->subDay())->delete();

        for ($i = 0; $i < 8; $i++) {
            $token = Str::random(40);
            try {
                $device = Device::create([
                    'duid' => $this->newCode(),
                    'duid_expires_at' => now()->addMinutes((int) config('signage.pair_code_ttl_minutes')),
                    'token_hash' => hash('sha256', $token),
                    'app_version' => $info['app_version'] ?? null,
                    'android_version' => $info['android_version'] ?? null,
                    'ip' => $ip,
                    'state' => 'idle',
                ]);

                return [$device, $token];
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }
        throw new \RuntimeException('Could not allocate a pairing code.');
    }

    /** Give an unactivated, expired device a fresh code and expiry (token unchanged). */
    public function rotate(Device $device): void
    {
        $device->forceFill([
            'duid' => $this->newCode(),
            'duid_expires_at' => now()->addMinutes((int) config('signage.pair_code_ttl_minutes')),
        ])->save();
    }

    public function newCode(): string
    {
        do {
            $code = (string) random_int(100000, 999999);
        } while (Device::where('duid', $code)->exists());

        return $code;
    }
}
