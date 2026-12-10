<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\RatePlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RatePlan>
 */
class RatePlanFactory extends Factory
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
            'cancellation_policy_id' => null,
            'name' => fake()->unique()->words(2, true),
            'code' => fake()->unique()->bothify('RP-###'),
            'type' => 'rack',
            'meal_plan' => 'room_only',
            'is_public' => false,
            'is_active' => true,
        ];
    }
}
