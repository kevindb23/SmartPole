<?php

namespace Database\Factories;

use App\Models\Folder;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class FolderFactory extends Factory
{
    protected $model = Folder::class;

    public function definition(): array
    {
        return [
            'account_id' => User::factory(),
            'parent_id' => null,
            'name' => fake()->unique()->word().' folder',
        ];
    }
}
