<?php

namespace Database\Factories;

use App\Models\PromoCode;
use App\Models\RatePlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PromoCode>
 */
class PromoCodeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => null,
            'rate_plan_id' => RatePlan::factory(),
            'code' => fake()->unique()->bothify('PROMO-###'),
            'discount_type' => 'percent',
            'discount_value' => 10,
            'valid_from' => now()->toDateString(),
            'valid_to' => now()->addMonth()->toDateString(),
            'usage_limit' => null,
            'used_count' => 0,
            'is_active' => true,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (PromoCode $promoCode): void {
            $promoCode->branch_id = RatePlan::query()
                ->whereKey($promoCode->rate_plan_id)
                ->value('branch_id');
        });
    }
}
