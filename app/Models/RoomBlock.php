<?php

namespace App\Models;

use App\Enums\RoomBlockPeriod;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['room_id', 'block_date', 'period', 'reservation_room_id'])]
class RoomBlock extends Model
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
            'period' => RoomBlockPeriod::class,
            'block_date' => 'date',
        ];
    }
}
