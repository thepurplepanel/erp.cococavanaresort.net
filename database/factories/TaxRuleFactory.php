<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\TaxRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaxRule>
 */
class TaxRuleFactory extends Factory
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
            'kind' => 'tax',
            'rate_bps' => 1200,
            'applies_to' => 'room',
            'is_inclusive' => false,
            'is_active' => true,
        ];
    }
}
