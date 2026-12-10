<?php

namespace Database\Factories;

use App\Models\Folio;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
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
            'invoice_no' => 'INV-'.fake()->unique()->numerify('######'),
            'status' => 'issued',
            'issued_at' => now(),
            'subtotal' => 10_000,
            'tax_total' => 0,
            'service_total' => 0,
            'total' => 10_000,
            'pdf_path' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Invoice $invoice): void {
            $folio = Folio::query()->findOrFail($invoice->folio_id);
            $invoice->branch_id = $folio->branch_id;
        });
    }
}
