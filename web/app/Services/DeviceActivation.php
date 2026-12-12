<?php

namespace App\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Claims a pairing code for a user's account. Shared by the dashboard and the user API. */
class DeviceActivation
{
    public const GENERIC = 'Code not found or expired';

    /** @return array{0:string,1:?Device} status is activated | notfound | limit */
    public function activate(User $user, string $duid, string $name): array
    {
        $account = $user->accountId();

        return DB::transaction(function () use ($user, $account, $duid, $name) {
            $device = Device::whereNull('account_id')->whereNull('activated_at')
                ->where('duid', $duid)->where('duid_expires_at', '>', now())->lockForUpdate()->first();
            if (! $device) {
                return ['notfound', null];
            }
            $count = Device::where('account_id', $account)->whereNotNull('activated_at')->count();
            if ($count >= (int) $user->account()->device_limit) {
                return ['limit', null];
            }
            $device->forceFill([
                'account_id' => $account,
                'name' => $name,
                'activated_at' => now(),
                'duid_expires_at' => null,
                'settings' => Device::DEFAULT_SETTINGS,
            ])->save();

            return ['activated', $device];
        });
    }

    /** Claims this very device (already authenticated by its token) into the user's account. @return string activated | already | limit */
    public function claim(User $user, Device $device, string $name): string
    {
        $account = $user->accountId();

        return DB::transaction(function () use ($user, $account, $device, $name) {
            $locked = Device::whereKey($device->id)->lockForUpdate()->first();
            if (! $locked || $locked->activated_at !== null || $locked->account_id !== null) {
                return 'already';
            }
            $count = Device::where('account_id', $account)->whereNotNull('activated_at')->count();
            if ($count >= (int) $user->account()->device_limit) {
                return 'limit';
            }
            $locked->forceFill([
                'account_id' => $account,
                'name' => $name,
                'activated_at' => now(),
                'duid_expires_at' => null,
                'settings' => Device::DEFAULT_SETTINGS,
            ])->save();

            return 'activated';
        });
    }
}
