<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Models\Concerns\LogsBranchActivity;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['folio_id', 'invoice_no', 'status', 'issued_at', 'subtotal', 'tax_total', 'service_total', 'total', 'pdf_path'])]
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory, LogsBranchActivity;

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function folio(): BelongsTo
    {
        return $this->belongsTo(Folio::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'issued_at' => 'datetime',
            'subtotal' => 'integer',
            'tax_total' => 'integer',
            'service_total' => 'integer',
            'total' => 'integer',
        ];
    }
}
