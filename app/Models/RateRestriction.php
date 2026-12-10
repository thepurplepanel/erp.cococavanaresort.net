<?php

namespace App\Models;

use App\Models\Concerns\LogsBranchActivity;
use Database\Factories\RateRestrictionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'room_id',
    'room_type_id',
    'rate_plan_id',
    'stay_type',
    'start_date',
    'end_date',
    'min_stay',
    'max_stay',
    'closed',
    'closed_to_arrival',
    'closed_to_departure',
])]
class RateRestriction extends Model
{
    /** @use HasFactory<RateRestrictionFactory> */
    use HasFactory, LogsBranchActivity;

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }

    public function ratePlan(): BelongsTo
    {
        return $this->belongsTo(RatePlan::class);
    }

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'min_stay' => 'integer',
            'max_stay' => 'integer',
            'closed' => 'boolean',
            'closed_to_arrival' => 'boolean',
            'closed_to_departure' => 'boolean',
        ];
    }
}
