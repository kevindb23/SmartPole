<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class DeviceFactory extends Factory
{
    protected $model = Device::class;

    public function definition(): array
    {
        return [
            'account_id' => User::factory(),
            'name' => fake()->unique()->word().' tv',
            'duid' => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'token_hash' => hash('sha256', Str::random(40)),
            'activated_at' => now(),
            'last_seen_at' => now(),
            'state' => 'idle',
            'settings' => Device::DEFAULT_SETTINGS,
        ];
    }
}
