<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Quotation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Quotation>
 */
class QuotationFactory extends Factory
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
            'guest_name' => fake()->name(),
            'check_in' => now()->addDays(7)->toDateString(),
            'check_out' => now()->addDays(8)->toDateString(),
            'currency' => 'PHP',
            'options' => [
                'A' => [
                    'rooms' => [[
                        'room_id' => null,
                        'name' => 'Sample room (demo only)',
                        'rate_plan' => 'Sample rate',
                        'stay_type' => 'night',
                        'adults' => 1,
                        'children' => 0,
                        'infants' => 0,
                        'extra_adults' => 0,
                        'extra_children' => 0,
                        'extra_amount' => 0,
                        'total' => 10_000,
                        'dates' => [['date' => now()->addDays(7)->toDateString(), 'amount' => 10_000, 'original' => 10_000]],
                    ]],
                    'promo' => null,
                    'discount' => 0,
                    'total' => 10_000,
                    'deposit' => 5_000,
                ],
            ],
        ];
    }
}
