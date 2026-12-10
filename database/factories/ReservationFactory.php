<?php

namespace Database\Factories;

use App\Enums\ReservationSource;
use App\Enums\ReservationStatus;
use App\Models\Branch;
use App\Models\Guest;
use App\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Reservation>
 */
class ReservationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $checkIn = CarbonImmutable::tomorrow();

        return [
            'branch_id' => Branch::factory(),
            'guest_id' => Guest::factory(),
            'code' => 'RES-'.Str::upper(Str::random(12)),
            'source' => ReservationSource::WalkIn,
            'status' => ReservationStatus::Pending,
            'check_in' => $checkIn->toDateString(),
            'check_out' => $checkIn->addDay()->toDateString(),
            'adults' => 1,
            'children' => 0,
            'total_amount' => 0,
            'discount_amount' => 0,
            'deposit_required' => 0,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Reservation $reservation): void {
            $branch = Branch::query()->findOrFail($reservation->branch_id);
            $guest = Guest::query()->findOrFail($reservation->guest_id);

            if ($guest->organization_id !== $branch->organization_id) {
                $guest->forceFill(['organization_id' => $branch->organization_id])->save();
            }
        });
    }
}
