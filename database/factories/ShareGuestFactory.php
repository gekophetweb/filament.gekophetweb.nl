<?php

namespace Database\Factories;

use App\Models\ShareGuest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ShareGuest>
 */
class ShareGuestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->state(fn () => ['share_token' => Str::random(40)]),
            'email' => Str::lower(fake()->unique()->safeEmail()),
            'name' => fake()->firstName(),
            // Filled in from the owner once it exists, so the guest belongs to the owner's current link.
            'share_token_hash' => fn (array $attributes) => ShareGuest::hashShareToken((string) User::find($attributes['user_id'])?->share_token),
        ];
    }
}
