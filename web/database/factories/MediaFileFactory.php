<?php

namespace Database\Factories;

use App\Models\MediaFile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class MediaFileFactory extends Factory
{
    protected $model = MediaFile::class;

    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'account_id' => User::factory(),
            'folder_id' => null,
            'name' => fake()->unique()->word().'.mp4',
            'kind' => 'video',
            'mime' => 'video/mp4',
            'extension' => 'mp4',
            'path' => '0/'.Str::uuid(),
            'size' => 1024,
            'sha256' => hash('sha256', Str::random(8)),
            'duration_sec' => 10,
        ];
    }
}
