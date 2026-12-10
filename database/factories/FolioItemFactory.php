<?php

namespace Database\Factories;

use App\Models\Folio;
use App\Models\FolioItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FolioItem>
 */
class FolioItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'folio_id' => Folio::factory(),
            'type' => 'charge',
            'description' => fake()->sentence(4),
            'quantity' => 1,
            'unit_amount' => 10_000,
            'amount' => 10_000,
            'tax_amount' => 0,
            'service_amount' => 0,
            'source_module' => null,
            'source_type' => null,
            'source_id' => null,
            'posted_on' => now()->toDateString(),
            'reverses_item_id' => null,
            'voided_at' => null,
            'voided_by' => null,
            'void_reason' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (FolioItem $folioItem): void {
            $folio = Folio::query()->findOrFail($folioItem->folio_id);
            $folioItem->branch_id = $folio->branch_id;
        });
    }
}
