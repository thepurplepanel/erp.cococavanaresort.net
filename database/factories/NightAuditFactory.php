<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\NightAudit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NightAudit>
 */
class NightAuditFactory extends Factory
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
            'business_date' => now()->toDateString(),
            'status' => 'running',
            'run_by' => null,
            'started_at' => now(),
            'completed_at' => null,
        ];
    }
}
