<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\CancellationPolicy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CancellationPolicy>
 */
class CancellationPolicyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'name' => fake()->unique()->words(2, true),
            'free_cancel_days' => 1,
            'penalty_type' => 'none',
            'penalty_value' => 0,
            'no_show_penalty' => 0,
        ];
    }
}
