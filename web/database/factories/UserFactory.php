<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'company' => null,
            'timezone' => 'UTC',
            'parent_id' => null,
            'permissions' => null,
            'quota_bytes' => 1073741824,
            'device_limit' => 10,
        ];
    }

    /** A virtual (sub) user of the given owner with the given permission keys. */
    public function virtualOf(User $owner, array $permissions = []): static
    {
        return $this->state(fn () => ['parent_id' => $owner->id, 'permissions' => $permissions, 'role' => 'member', 'source' => 'team']);
    }

    public function admin(): static
    {
        return $this->state(fn () => ['role' => 'admin', 'source' => 'admin']);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
