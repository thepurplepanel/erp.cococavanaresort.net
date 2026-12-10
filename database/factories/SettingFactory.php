<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Setting>
 */
class SettingFactory extends Factory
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
            'key' => fake()->unique()->slug(2),
            'value' => ['enabled' => true],
        ];
    }
}
