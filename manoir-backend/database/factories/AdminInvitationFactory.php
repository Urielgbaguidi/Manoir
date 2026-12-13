<?php

namespace Database\Factories;

use App\Models\AdminInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AdminInvitation>
 */
class AdminInvitationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => fake()->unique()->safeEmail(),
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'invited_by' => User::factory()->state(['is_super_admin' => true, 'is_admin' => true]),
            'expires_at' => now()->addHours(AdminInvitation::DUREE_HEURES),
        ];
    }

    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => now()->subHour()]);
    }
}
