<?php

namespace App\Models;

use App\Models\Concerns\LogsBranchActivity;
use Database\Factories\TaxRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['name', 'kind', 'rate_bps', 'applies_to', 'is_inclusive', 'is_active'])]
class TaxRule extends Model
{
    /** @use HasFactory<TaxRuleFactory> */
    use HasFactory, LogsBranchActivity;

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    protected function casts(): array
    {
        return [
            'rate_bps' => 'integer',
            'is_inclusive' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
