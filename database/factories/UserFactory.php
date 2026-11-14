<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * Code secret commun aux comptes générés (2580).
     */
    protected static ?string $pinHash;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => null,
            // Numéro burkinabè fictif, déjà vérifié
            'phone' => '+2267' . fake()->unique()->numerify('#######'),
            'phone_verified_at' => now(),
            'pin_hash' => static::$pinHash ??= Hash::make('2580'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Numéro pas encore vérifié par SMS.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'phone_verified_at' => null,
        ]);
    }
}
