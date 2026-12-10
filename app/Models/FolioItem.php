<?php

namespace App\Models;

use App\Enums\FolioItemType;
use App\Models\Concerns\LogsBranchActivity;
use Database\Factories\FolioItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'folio_id',
    'type',
    'description',
    'quantity',
    'unit_amount',
    'amount',
    'tax_amount',
    'service_amount',
    'source_module',
    'source_type',
    'source_id',
    'posted_on',
    'reverses_item_id',
    'voided_at',
    'voided_by',
    'void_reason',
])]
class FolioItem extends Model
{
    public const UPDATED_AT = null;

    /** @use HasFactory<FolioItemFactory> */
    use HasFactory, LogsBranchActivity;

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function folio(): BelongsTo
    {
        return $this->belongsTo(Folio::class);
    }

    public function reversesItem(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_item_id');
    }

    public function reversalItems(): HasMany
    {
        return $this->hasMany(self::class, 'reverses_item_id');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    protected function casts(): array
    {
        return [
            'type' => FolioItemType::class,
            'quantity' => 'decimal:2',
            'unit_amount' => 'integer',
            'amount' => 'integer',
            'tax_amount' => 'integer',
            'service_amount' => 'integer',
            'posted_on' => 'date',
            'voided_at' => 'datetime',
        ];
    }
}
