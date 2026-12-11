<?php

namespace Database\Factories;

use App\Models\PlaylistTrack;
use App\Models\Playlist;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class PlaylistTrackFactory extends Factory
{
    protected $model = PlaylistTrack::class;

    public function definition(): array
    {
        return [
            'playlist_id' => PlaylistFactory::new(),
            'position' => 0,
            'source' => 'url',
            'name' => fake()->unique()->word().' track',
            'url' => 'https://example.com/a.png',
            'url_type' => 'picture',
            'duration_sec' => 8,
            'weekdays' => 127,
        ];
    }
}
