<?php

namespace Database\Factories;

use App\Models\Rate;
use App\Models\RatePlan;
use App\Models\RoomType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Rate>
 */
class RateFactory extends Factory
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
            'room_id' => null,
            'room_type_id' => null,
            'rate_plan_id' => RatePlan::factory(),
            'stay_type' => 'night',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'days_of_week' => 127,
            'price' => 0,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Rate $rate): void {
            $branchId = RatePlan::query()->whereKey($rate->rate_plan_id)->value('branch_id');
            $rate->branch_id = $branchId;

            if ($rate->room_id === null && $rate->room_type_id === null) {
                $rate->room_type_id = RoomType::factory()->create(['branch_id' => $branchId])->id;
            }
        });
    }
}
