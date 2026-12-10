<?php

namespace Database\Factories;

use App\Enums\ReservationRoomStatus;
use App\Enums\ReservationStayType;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReservationRoom>
 */
class ReservationRoomFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => null,
            'reservation_id' => Reservation::factory(),
            'room_id' => null,
            'rate_plan_id' => null,
            'stay_type' => ReservationStayType::Night,
            'check_in' => now()->addDay()->toDateString(),
            'check_out' => now()->addDays(2)->toDateString(),
            'adults' => 1,
            'children' => 0,
            'infants' => 0,
            'extra_adults' => 0,
            'extra_children' => 0,
            'extra_amount' => 0,
            'total_amount' => 0,
            'status' => ReservationRoomStatus::Reserved,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (ReservationRoom $reservationRoom): void {
            $reservation = Reservation::query()->findOrFail($reservationRoom->reservation_id);
            $branchId = $reservation->branch_id;

            $reservationRoom->branch_id = $branchId;
            $reservationRoom->room_id = Room::factory()->create(['branch_id' => $branchId])->getKey();
            $reservationRoom->rate_plan_id = RatePlan::factory()->create(['branch_id' => $branchId])->getKey();
        });
    }
}
