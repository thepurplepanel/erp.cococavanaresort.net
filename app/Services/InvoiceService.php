<?php

namespace App\Services;

use App\Enums\FolioStatus;
use App\Enums\InvoiceStatus;
use App\Models\Branch;
use App\Models\Folio;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InvoiceService
{
    public function issue(Branch $branch, Folio $folio): Invoice
    {
        return DB::transaction(function () use ($branch, $folio): Invoice {
            $lockedFolio = $branch->folios()->lockForUpdate()->findOrFail($folio->getKey());
            $invoice = $branch->invoices()
                ->where('folio_id', $lockedFolio->getKey())
                ->lockForUpdate()
                ->first();

            if ($invoice !== null) {
                return $invoice->load('items');
            }

            if ($lockedFolio->status !== FolioStatus::Closed) {
                throw ValidationException::withMessages([
                    'folio' => 'Close the folio before issuing its invoice.',
                ]);
            }

            $folioItems = $lockedFolio->items()
                ->whereNull('voided_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $subtotal = (int) $folioItems->sum('amount');
            $taxTotal = (int) $folioItems->sum('tax_amount');
            $serviceTotal = (int) $folioItems->sum('service_amount');

            $invoice = $branch->invoices()->create([
                'folio_id' => $lockedFolio->getKey(),
                'invoice_no' => 'INV-'.$branch->getKey().'-'.Str::upper(Str::random(8)),
                'status' => InvoiceStatus::Issued,
                'issued_at' => now($branch->timezone),
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'service_total' => $serviceTotal,
                'total' => $subtotal + $taxTotal + $serviceTotal,
            ]);

            foreach ($folioItems as $folioItem) {
                $branch->invoiceItems()->create([
                    'invoice_id' => $invoice->getKey(),
                    'folio_item_id' => $folioItem->getKey(),
                    'description' => $folioItem->description,
                    'amount' => $folioItem->amount,
                    'tax_amount' => $folioItem->tax_amount,
                    'service_amount' => $folioItem->service_amount,
                ]);
            }

            return $invoice->load('items');
        }, attempts: 3);
    }
}
