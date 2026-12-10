<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->city().' Resort',
            'code' => fake()->unique()->bothify('BR-####'),
            'timezone' => 'Asia/Manila',
            'currency' => 'PHP',
            'is_active' => true,
        ];
    }
}
