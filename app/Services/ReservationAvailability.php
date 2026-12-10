<?php

namespace App\Services;

use App\Enums\ReservationStayType;
use App\Enums\RoomBlockPeriod;
use App\Models\Branch;
use App\Models\Rate;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\Room;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class ReservationAvailability
{
    /**
     * @return array<int, array{date: CarbonImmutable, period: RoomBlockPeriod}>
     */
    public function blockSlots(
        ReservationStayType $stayType,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
    ): array {
        $slots = [];

        if ($stayType === ReservationStayType::Day) {
            return [
                ['date' => $checkIn, 'period' => RoomBlockPeriod::Am],
                ['date' => $checkIn, 'period' => RoomBlockPeriod::Pm],
            ];
        }

        for ($date = $checkIn; $date->lessThan($checkOut); $date = $date->addDay()) {
            $slots[] = ['date' => $date, 'period' => RoomBlockPeriod::Pm];
            $slots[] = ['date' => $date->addDay(), 'period' => RoomBlockPeriod::Am];
        }

        return $slots;
    }

    public function assertAvailable(
        Branch $branch,
        Room $room,
        ReservationStayType $stayType,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
    ): void {
        foreach ($this->blockSlots($stayType, $checkIn, $checkOut) as $slot) {
            $isBlocked = $branch->roomBlocks()
                ->where('room_id', $room->getKey())
                ->whereDate('block_date', $slot['date']->toDateString())
                ->where('period', $slot['period']->value)
                ->exists();

            if ($isBlocked) {
                throw ValidationException::withMessages([
                    'rooms' => "Room {$room->number} is not available for the selected stay.",
                ]);
            }
        }
    }

    /**
     * @return array{
     *     amount: int,
     *     extra_amount: int,
     *     extra_adults: int,
     *     extra_children: int,
     *     stay_dates: array<int, array{date: CarbonImmutable, amount: int}>
     * }
     */
    public function quote(
        Branch $branch,
        Room $room,
        RatePlan $ratePlan,
        ReservationStayType $stayType,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
        int $adults,
        int $children,
    ): array {
        $this->assertRestrictions($branch, $room, $ratePlan, $stayType, $checkIn, $checkOut);

        $nights = $stayType === ReservationStayType::Day
            ? 1
            : (int) $checkIn->diffInDays($checkOut);
        $includedAdults = min($adults, $room->included_max);
        $includedChildren = max(0, $room->included_max - $includedAdults);
        $extraAdults = max(0, $adults - $includedAdults);
        $extraChildren = max(0, $children - $includedChildren);
        $extraPerStayDate = ($extraAdults * $room->extra_adult_fee)
            + ($extraChildren * $room->extra_child_fee);
        $stayDates = [];
        $amount = 0;

        for ($date = $checkIn; $date->lessThan($checkOut) || $stayType === ReservationStayType::Day; $date = $date->addDay()) {
            $rateAmount = $this->rateAmountForDate($branch, $room, $ratePlan, $stayType, $date);
            $nightAmount = $rateAmount + $extraPerStayDate;
            $stayDates[] = ['date' => $date, 'amount' => $nightAmount];
            $amount += $nightAmount;

            if ($stayType === ReservationStayType::Day) {
                break;
            }
        }

        return [
            'amount' => $amount,
            'extra_amount' => $extraPerStayDate * $nights,
            'extra_adults' => $extraAdults,
            'extra_children' => $extraChildren,
            'stay_dates' => $stayDates,
        ];
    }

    private function assertRestrictions(
        Branch $branch,
        Room $room,
        RatePlan $ratePlan,
        ReservationStayType $stayType,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
    ): void {
        $restrictions = RateRestriction::query()
            ->where('branch_id', $branch->getKey())
            ->where('stay_type', $stayType->value)
            ->where(function ($query) use ($room): void {
                $query->where('room_id', $room->getKey());

                if ($room->room_type_id !== null) {
                    $query->orWhere(function ($query) use ($room): void {
                        $query->whereNull('room_id')
                            ->where('room_type_id', $room->room_type_id);
                    });
                }
            })
            ->where(function ($query) use ($ratePlan): void {
                $query->whereNull('rate_plan_id')
                    ->orWhere('rate_plan_id', $ratePlan->getKey());
            })
            ->whereDate('start_date', '<=', $checkOut->toDateString())
            ->whereDate('end_date', '>=', $checkIn->toDateString())
            ->get();

        $nights = $stayType === ReservationStayType::Day
            ? 1
            : (int) $checkIn->diffInDays($checkOut);

        foreach ($restrictions as $restriction) {
            if (
                $restriction->closed
                && $this->rangeOverlapsStay($restriction, $stayType, $checkIn, $checkOut)
            ) {
                throw ValidationException::withMessages([
                    'rooms' => 'The selected room is closed for the requested dates.',
                ]);
            }

            if (
                $restriction->closed_to_arrival
                && $this->dateIsWithin($checkIn, $restriction)
            ) {
                throw ValidationException::withMessages([
                    'check_in' => 'Arrivals are closed for the selected date.',
                ]);
            }

            if (
                $restriction->closed_to_departure
                && $this->dateIsWithin($checkOut, $restriction)
            ) {
                throw ValidationException::withMessages([
                    'check_out' => 'Departures are closed for the selected date.',
                ]);
            }

            if ($restriction->min_stay !== null && $nights < $restriction->min_stay) {
                throw ValidationException::withMessages([
                    'check_out' => "The selected rate requires a minimum stay of {$restriction->min_stay} nights.",
                ]);
            }

            if ($restriction->max_stay !== null && $nights > $restriction->max_stay) {
                throw ValidationException::withMessages([
                    'check_out' => "The selected rate allows a maximum stay of {$restriction->max_stay} nights.",
                ]);
            }
        }
    }

    private function rangeOverlapsStay(
        RateRestriction $restriction,
        ReservationStayType $stayType,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
    ): bool {
        $lastStayDate = $stayType === ReservationStayType::Day
            ? $checkIn
            : $checkOut->subDay();

        return $restriction->start_date->startOfDay()->lessThanOrEqualTo($lastStayDate)
            && $restriction->end_date->startOfDay()->greaterThanOrEqualTo($checkIn);
    }

    private function dateIsWithin(CarbonImmutable $date, RateRestriction $restriction): bool
    {
        return $restriction->start_date->startOfDay()->lessThanOrEqualTo($date)
            && $restriction->end_date->startOfDay()->greaterThanOrEqualTo($date);
    }

    private function rateAmountForDate(
        Branch $branch,
        Room $room,
        RatePlan $ratePlan,
        ReservationStayType $stayType,
        CarbonImmutable $date,
    ): int {
        $dayBit = 1 << ($date->dayOfWeekIso - 1);

        $rate = Rate::query()
            ->where('branch_id', $branch->getKey())
            ->where('rate_plan_id', $ratePlan->getKey())
            ->where('stay_type', $stayType->value)
            ->whereDate('start_date', '<=', $date->toDateString())
            ->whereDate('end_date', '>=', $date->toDateString())
            ->whereRaw('(days_of_week & ?) != 0', [$dayBit])
            ->where(function ($query) use ($room): void {
                $query->where('room_id', $room->getKey());

                if ($room->room_type_id !== null) {
                    $query->orWhere(function ($query) use ($room): void {
                        $query->whereNull('room_id')
                            ->where('room_type_id', $room->room_type_id);
                    });
                }
            })
            ->orderByRaw('CASE WHEN room_id = ? THEN 0 ELSE 1 END', [$room->getKey()])
            ->first();

        return $rate?->price ?? $room->base_rate;
    }
}
