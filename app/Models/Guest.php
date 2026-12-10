<?php

namespace App\Models;

use Database\Factories\GuestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'organization_id',
    'first_name',
    'last_name',
    'email',
    'phone',
    'nationality',
    'id_type',
    'id_number',
    'birth_date',
    'address',
    'notes',
])]
class Guest extends Model
{
    /** @use HasFactory<GuestFactory> */
    use HasFactory, SoftDeletes;

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function reservationRooms(): BelongsToMany
    {
        return $this->belongsToMany(ReservationRoom::class, 'reservation_guests')
            ->withPivot('is_primary');
    }

    public function folios(): HasMany
    {
        return $this->hasMany(Folio::class);
    }

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
        ];
    }
}
