<?php

namespace App\Models;

use App\Enums\RoomNightStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['room_id', 'stay_date', 'reservation_room_id', 'rate_amount', 'status'])]
class RoomNight extends Model
{
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function reservationRoom(): BelongsTo
    {
        return $this->belongsTo(ReservationRoom::class);
    }

    protected function casts(): array
    {
        return [
            'stay_date' => 'date',
            'rate_amount' => 'integer',
            'status' => RoomNightStatus::class,
        ];
    }
}
