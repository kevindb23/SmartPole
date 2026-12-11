<?php

namespace Database\Factories;

use App\Models\Playlist;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class PlaylistFactory extends Factory
{
    protected $model = Playlist::class;

    public function definition(): array
    {
        return [
            'account_id' => User::factory(),
            'name' => fake()->unique()->word().' playlist',
            'description' => null,
            'kind' => 'loopback',
            'mix_tracks' => false,
            'version' => 1,
        ];
    }
}
