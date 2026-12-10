<?php

namespace Database\Factories;

use App\Models\FolioItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvoiceItem>
 */
class InvoiceItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invoice_id' => Invoice::factory(),
            'folio_item_id' => FolioItem::factory(),
            'description' => fake()->sentence(4),
            'amount' => 10_000,
            'tax_amount' => 0,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (InvoiceItem $invoiceItem): void {
            $invoice = Invoice::query()->findOrFail($invoiceItem->invoice_id);
            $folioItem = FolioItem::query()->findOrFail($invoiceItem->folio_item_id);
            $folioItem->forceFill([
                'branch_id' => $invoice->branch_id,
                'folio_id' => $invoice->folio_id,
            ])->save();
            $invoiceItem->branch_id = $invoice->branch_id;
        });
    }
}
