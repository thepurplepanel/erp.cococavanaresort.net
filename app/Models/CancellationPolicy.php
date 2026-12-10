<?php

namespace App\Models;

use App\Models\Concerns\LogsBranchActivity;
use Database\Factories\CancellationPolicyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'free_cancel_days', 'penalty_type', 'penalty_value', 'no_show_penalty'])]
class CancellationPolicy extends Model
{
    /** @use HasFactory<CancellationPolicyFactory> */
    use HasFactory, LogsBranchActivity;

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function ratePlans(): HasMany
    {
        return $this->hasMany(RatePlan::class);
    }

    protected function casts(): array
    {
        return [
            'free_cancel_days' => 'integer',
            'penalty_value' => 'integer',
            'no_show_penalty' => 'integer',
        ];
    }
}
