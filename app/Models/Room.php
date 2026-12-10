<?php

namespace App\Models;

use App\Models\Concerns\LogsBranchActivity;
use Database\Factories\RoomFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'room_type_id',
    'name',
    'number',
    'floor',
    'building',
    'description',
    'max_adults',
    'max_children',
    'max_occupancy',
    'base_rate',
    'included_max',
    'extra_adult_fee',
    'extra_child_fee',
    'stay_types',
    'status',
    'is_active',
    'notes',
])]
class Room extends Model
{
    /** @use HasFactory<RoomFactory> */
    use HasFactory, LogsBranchActivity, SoftDeletes;

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }

    public function amenities(): BelongsToMany
    {
        return $this->belongsToMany(Amenity::class, 'amenity_room')
            ->withPivot('branch_id');
    }

    public function rates(): HasMany
    {
        return $this->hasMany(Rate::class);
    }

    public function rateRestrictions(): HasMany
    {
        return $this->hasMany(RateRestriction::class);
    }

    public function reservationRooms(): HasMany
    {
        return $this->hasMany(ReservationRoom::class);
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
            'max_adults' => 'integer',
            'max_children' => 'integer',
            'max_occupancy' => 'integer',
            'base_rate' => 'integer',
            'included_max' => 'integer',
            'extra_adult_fee' => 'integer',
            'extra_child_fee' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
