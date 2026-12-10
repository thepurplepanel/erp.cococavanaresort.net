<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Folio;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Folio>
 */
class FolioFactory extends Factory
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
            'folio_no' => 'FOL-'.fake()->unique()->numerify('######'),
            'reservation_id' => null,
            'guest_id' => null,
            'company_id' => null,
            'type' => 'guest',
            'status' => 'open',
            'currency' => 'PHP',
            'opened_at' => now(),
            'closed_at' => null,
        ];
    }
}
