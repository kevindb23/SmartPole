<?php

namespace Database\Factories;

use App\Models\Broadcast;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class BroadcastFactory extends Factory
{
    protected $model = Broadcast::class;

    public function definition(): array
    {
        return [
            'account_id' => User::factory(),
            'name' => fake()->unique()->word().' broadcast',
            'status' => 'stopped',
            'layout' => 'full',
            'version' => 1,
            'timezone' => 'UTC',
            'weekdays' => 127,
        ];
    }
}
