<?php

namespace Database\Factories;

use App\Models\WidgetApp;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class WidgetAppFactory extends Factory
{
    protected $model = WidgetApp::class;

    public function definition(): array
    {
        return [
            'account_id' => User::factory(),
            'name' => fake()->unique()->word().' app',
            'type' => 'clock',
            'config' => ['format' => '24h'],
        ];
    }
}
