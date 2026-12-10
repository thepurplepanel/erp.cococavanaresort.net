<?php

namespace App\Models;

use App\Enums\ReservationRoomStatus;
use App\Enums\ReservationStayType;
use Database\Factories\ReservationRoomFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'reservation_id',
    'room_id',
    'rate_plan_id',
    'stay_type',
    'check_in',
    'check_out',
    'adults',
    'children',
    'infants',
    'extra_adults',
    'extra_children',
    'extra_amount',
    'total_amount',
    'status',
])]
class ReservationRoom extends Model
{
    /** @use HasFactory<ReservationRoomFactory> */
    use HasFactory;

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function ratePlan(): BelongsTo
    {
        return $this->belongsTo(RatePlan::class);
    }

    public function guests(): BelongsToMany
    {
        return $this->belongsToMany(Guest::class, 'reservation_guests')
            ->withPivot('is_primary');
    }

    public function roomBlocks(): HasMany
    {
        return $this->hasMany(RoomBlock::class);
    }

    public function roomNights(): HasMany
    {
        return $this->hasMany(RoomNight::class);
    }

    protected function casts(): array
    {
        return [
            'stay_type' => ReservationStayType::class,
            'status' => ReservationRoomStatus::class,
            'check_in' => 'date',
            'check_out' => 'date',
            'adults' => 'integer',
            'children' => 'integer',
            'infants' => 'integer',
            'extra_adults' => 'integer',
            'extra_children' => 'integer',
            'extra_amount' => 'integer',
            'total_amount' => 'integer',
        ];
    }
}
