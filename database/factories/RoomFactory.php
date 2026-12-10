<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Room;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Room>
 */
class RoomFactory extends Factory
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
            'room_type_id' => null,
            'name' => 'Room '.fake()->unique()->numerify('###'),
            'number' => fake()->unique()->numerify('###'),
            'max_adults' => 2,
            'max_children' => 0,
            'max_occupancy' => 2,
            'base_rate' => 0,
            'included_max' => 2,
            'extra_adult_fee' => 0,
            'extra_child_fee' => 0,
            'stay_types' => 'night',
            'status' => 'available',
            'is_active' => true,
        ];
    }
}
