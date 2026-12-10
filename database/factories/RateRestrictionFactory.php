<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\RoomType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RateRestriction>
 */
class RateRestrictionFactory extends Factory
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
            'room_id' => null,
            'room_type_id' => null,
            'rate_plan_id' => null,
            'stay_type' => 'night',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'min_stay' => null,
            'max_stay' => null,
            'closed' => false,
            'closed_to_arrival' => false,
            'closed_to_departure' => false,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (RateRestriction $restriction): void {
            if ($restriction->rate_plan_id !== null) {
                $restriction->branch_id = RatePlan::query()
                    ->whereKey($restriction->rate_plan_id)
                    ->value('branch_id');
            }

            if ($restriction->room_id === null && $restriction->room_type_id === null) {
                $restriction->room_type_id = RoomType::factory()
                    ->create(['branch_id' => $restriction->branch_id])
                    ->id;
            }
        });
    }
}
