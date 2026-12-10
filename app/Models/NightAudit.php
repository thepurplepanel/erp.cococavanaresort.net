<?php

namespace App\Models;

use App\Enums\NightAuditStatus;
use App\Models\Concerns\LogsBranchActivity;
use Database\Factories\NightAuditFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['business_date', 'status', 'run_by', 'started_at', 'completed_at'])]
class NightAudit extends Model
{
    /** @use HasFactory<NightAuditFactory> */
    use HasFactory, LogsBranchActivity;

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function runBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'run_by');
    }

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'status' => NightAuditStatus::class,
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
