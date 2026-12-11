<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\ReservationRoomStatus;
use App\Enums\ReservationSource;
use App\Enums\ReservationStatus;
use App\Enums\ReservationStayType;
use App\Enums\RoomNightStatus;
use App\Events\GuestCheckedIn;
use App\Events\GuestCheckedOut;
use App\Events\ReservationConfirmed;
use App\Events\ReservationCreated;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Guest;
use App\Models\PromoCode;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Models\RoomNight;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReservationBookingService
{
    public function __construct(private readonly ReservationAvailability $availability) {}

    /**
     * @param  array<int, array{room_id: int, rate_plan_id: int, stay_type: string, adults: int, children: int, infants: int}>  $roomSelections
     * @return array<string, mixed>
     */
    public function previewQuotation(
        Branch $branch,
        array $roomSelections,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
        ?int $promoCodeId,
        User $user,
    ): array {
        return DB::transaction(function () use ($branch, $roomSelections, $checkIn, $checkOut, $promoCodeId, $user): array {
            $this->assertBranchMember($branch, $user);
            $prepared = $this->prepareRoomSelections($branch, $roomSelections, $checkIn, $checkOut);
            $rooms = $prepared['prepared_rooms'];
            $promo = $this->resolvePromoCode($branch, $promoCodeId, $rooms, $checkIn, $checkOut, lock: false);
            $discount = $this->applyPromotion($rooms, $promo, $prepared['gross_total']);
            $total = $prepared['gross_total'] - $discount;

            return [
                'rooms' => array_map(static fn (array $room): array => [
                    'room_id' => $room['room']->id,
                    'name' => $room['room']->number.' - '.$room['room']->name,
                    'rate_plan' => $room['rate_plan']->name,
                    'stay_type' => $room['stay_type']->value,
                    'adults' => $room['adults'],
                    'children' => $room['children'],
                    'infants' => $room['infants'],
                    'extra_adults' => $room['quote']['extra_adults'],
                    'extra_children' => $room['quote']['extra_children'],
                    'extra_amount' => $room['quote']['extra_amount'],
                    'total' => $room['discounted_amount'],
                    'dates' => array_map(static fn (array $date, array $original): array => [
                        'date' => $date['date']->toDateString(),
                        'amount' => $date['amount'],
                        'original' => $original['amount'],
                    ], $room['discounted_stay_dates'], $room['quote']['stay_dates']),
                ], $rooms),
                'promo' => $promo?->code,
                'discount' => $discount,
                'total' => $total,
                'deposit' => intdiv($total, 2) + $total % 2,
            ];
        });
    }

    /**
     * @param array{
     *     guest_id: int,
     *     company_id?: int|null,
     *     promo_code_id?: int|null,
     *     source?: string,
     *     status?: string,
     *     check_in: string,
     *     check_out: string,
     *     deposit_required?: int,
     *     auto_calculate_deposit?: bool,
     *     special_requests?: string|null
     * } $reservationData
     * @param array<int, array{
     *     room_id: int,
     *     rate_plan_id: int,
     *     stay_type: string,
     *     adults: int,
     *     children?: int,
     *     infants?: int,
     *     guest_ids?: array<int, int>
     * }> $roomSelections
     */
    public function create(
        Branch $branch,
        array $reservationData,
        array $roomSelections,
        ?User $createdBy = null,
    ): Reservation {
        return DB::transaction(function () use ($branch, $reservationData, $roomSelections, $createdBy): Reservation {
            $this->assertBranchMember($branch, $createdBy);

            $checkIn = CarbonImmutable::parse($reservationData['check_in'])->startOfDay();
            $checkOut = CarbonImmutable::parse($reservationData['check_out'])->startOfDay();
            $guest = Guest::query()
                ->where('organization_id', $branch->organization_id)
                ->findOrFail($reservationData['guest_id']);

            if (isset($reservationData['company_id'])) {
                Company::query()
                    ->where('organization_id', $branch->organization_id)
                    ->findOrFail($reservationData['company_id']);
            }

            $source = $this->reservationSource($reservationData['source'] ?? ReservationSource::WalkIn->value, $branch);
            $status = $this->initialReservationStatus($reservationData['status'] ?? ReservationStatus::Pending->value);
            $prepared = $this->prepareRoomSelections($branch, $roomSelections, $checkIn, $checkOut);
            $preparedRooms = $prepared['prepared_rooms'];

            $promoCode = $this->resolvePromoCode(
                $branch,
                $reservationData['promo_code_id'] ?? null,
                $preparedRooms,
                $checkIn,
                $checkOut,
            );
            $discount = $this->applyPromotion($preparedRooms, $promoCode, $prepared['gross_total']);
            $totalAmount = $prepared['gross_total'] - $discount;
            $depositRequired = ($reservationData['auto_calculate_deposit'] ?? false)
                ? intdiv($totalAmount, 2) + $totalAmount % 2
                : max(0, (int) ($reservationData['deposit_required'] ?? 0));

            if ($depositRequired > $totalAmount) {
                throw ValidationException::withMessages([
                    'deposit_required' => 'The required down payment cannot exceed the reservation total.',
                ]);
            }

            if ($status === ReservationStatus::Confirmed && $depositRequired > 0) {
                throw ValidationException::withMessages([
                    'status' => 'A reservation with a required down payment must remain pending until payment is received.',
                ]);
            }

            $reservation = $branch->reservations()->create([
                'guest_id' => $guest->getKey(),
                'company_id' => $reservationData['company_id'] ?? null,
                'promo_code_id' => $promoCode?->getKey(),
                'code' => 'RES-'.Str::upper((string) Str::uuid()),
                'source' => $source,
                'status' => $status,
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'adults' => $prepared['total_adults'],
                'children' => $prepared['total_children'],
                'total_amount' => $totalAmount,
                'discount_amount' => $discount,
                'deposit_required' => $depositRequired,
                'special_requests' => $reservationData['special_requests'] ?? null,
                'created_by' => $createdBy?->getKey(),
            ]);

            $this->persistRoomSelections($branch, $reservation, $preparedRooms, $guest, $checkIn, $checkOut);

            if ($promoCode !== null) {
                $promoCode->increment('used_count');
            }

            if ($status === ReservationStatus::Confirmed) {
                ReservationConfirmed::dispatch($reservation);
            } else {
                ReservationCreated::dispatch($reservation);
            }

            return $reservation->load(['guest', 'company', 'rooms.room', 'rooms.ratePlan']);
        }, attempts: 3);
    }

    /**
     * @param array{
     *     guest_id: int,
     *     company_id?: int|null,
     *     promo_code_id?: int|null,
     *     source?: string,
     *     check_in: string,
     *     check_out: string,
     *     deposit_required?: int,
     *     special_requests?: string|null
     * } $reservationData
     * @param array<int, array{
     *     room_id: int,
     *     rate_plan_id: int,
     *     stay_type: string,
     *     adults: int,
     *     children?: int,
     *     infants?: int,
     *     guest_ids?: array<int, int>
     * }> $roomSelections
     */
    public function update(
        Branch $branch,
        Reservation $reservation,
        array $reservationData,
        array $roomSelections,
        ?User $updatedBy = null,
    ): Reservation {
        return DB::transaction(function () use ($branch, $reservation, $reservationData, $roomSelections, $updatedBy): Reservation {
            $this->assertBranchMember($branch, $updatedBy);

            $lockedReservation = $branch->reservations()
                ->lockForUpdate()
                ->findOrFail($reservation->getKey());

            if (! in_array($lockedReservation->status, [ReservationStatus::Pending, ReservationStatus::Confirmed], true)) {
                throw ValidationException::withMessages([
                    'reservation' => 'Only pending or confirmed reservations can be edited.',
                ]);
            }

            if ($branch->folios()
                ->where('reservation_id', $lockedReservation->getKey())
                ->whereHas('items')
                ->exists()) {
                throw ValidationException::withMessages([
                    'reservation' => 'Reservations with posted folio items cannot be edited.',
                ]);
            }

            $checkIn = CarbonImmutable::parse($reservationData['check_in'])->startOfDay();
            $checkOut = CarbonImmutable::parse($reservationData['check_out'])->startOfDay();
            $guest = Guest::query()
                ->where('organization_id', $branch->organization_id)
                ->findOrFail($reservationData['guest_id']);

            if (isset($reservationData['company_id'])) {
                Company::query()
                    ->where('organization_id', $branch->organization_id)
                    ->findOrFail($reservationData['company_id']);
            }

            $source = $this->reservationSource($reservationData['source'] ?? null, $branch, $lockedReservation->source);
            $existingPromoCodeId = $lockedReservation->promo_code_id === null
                ? null
                : (int) $lockedReservation->promo_code_id;
            $existingRooms = $lockedReservation->rooms()->with('guests:id')->get();
            $existingRoomIds = $existingRooms
                ->pluck('room_id')
                ->map(static fn (int|string $id): int => (int) $id)
                ->all();
            $existingRatePlanIds = $existingRooms
                ->pluck('rate_plan_id')
                ->map(static fn (int|string $id): int => (int) $id)
                ->all();
            $existingGuestIdsByRoom = $existingRooms->mapWithKeys(
                static fn (ReservationRoom $room): array => [
                    (int) $room->room_id => $room->guests
                        ->pluck('id')
                        ->map(static fn (int|string $id): int => (int) $id)
                        ->all(),
                ],
            );
            $previousGuestId = (int) $lockedReservation->guest_id;

            foreach ($roomSelections as $index => $selection) {
                $roomId = (int) $selection['room_id'];

                if (! array_key_exists('guest_ids', $selection) && $existingGuestIdsByRoom->has($roomId)) {
                    $guestIds = $existingGuestIdsByRoom->get($roomId, []);

                    if ($guest->getKey() !== $previousGuestId && ! in_array($guest->getKey(), $guestIds, true)) {
                        $guestIds[] = $guest->getKey();
                    }

                    $roomSelections[$index]['guest_ids'] = $guestIds;
                }
            }

            $reservationRoomIds = $existingRooms->modelKeys();
            $branch->roomBlocks()->whereIn('reservation_room_id', $reservationRoomIds)->delete();
            $branch->roomNights()->whereIn('reservation_room_id', $reservationRoomIds)->delete();
            $lockedReservation->rooms()->delete();

            $prepared = $this->prepareRoomSelections(
                $branch,
                $roomSelections,
                $checkIn,
                $checkOut,
                $existingRoomIds,
                $existingRatePlanIds,
            );
            $preparedRooms = $prepared['prepared_rooms'];
            $promoCode = $this->resolvePromoCode(
                $branch,
                $reservationData['promo_code_id'] ?? null,
                $preparedRooms,
                $checkIn,
                $checkOut,
                $existingPromoCodeId,
            );
            $discount = $this->applyPromotion($preparedRooms, $promoCode, $prepared['gross_total']);
            $totalAmount = $prepared['gross_total'] - $discount;
            $depositRequired = max(0, (int) ($reservationData['deposit_required'] ?? 0));

            if ($depositRequired > $totalAmount) {
                throw ValidationException::withMessages([
                    'deposit_required' => 'The required down payment cannot exceed the reservation total.',
                ]);
            }

            $lockedReservation->update([
                'guest_id' => $guest->getKey(),
                'company_id' => $reservationData['company_id'] ?? null,
                'promo_code_id' => $promoCode?->getKey(),
                'source' => $source,
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'adults' => $prepared['total_adults'],
                'children' => $prepared['total_children'],
                'total_amount' => $totalAmount,
                'discount_amount' => $discount,
                'deposit_required' => $depositRequired,
                'special_requests' => $reservationData['special_requests'] ?? null,
            ]);

            $this->persistRoomSelections($branch, $lockedReservation, $preparedRooms, $guest, $checkIn, $checkOut);

            if ($existingPromoCodeId !== $promoCode?->getKey()) {
                if ($existingPromoCodeId !== null) {
                    $existingPromoCode = PromoCode::query()
                        ->where('branch_id', $branch->getKey())
                        ->lockForUpdate()
                        ->findOrFail($existingPromoCodeId);

                    if ($existingPromoCode->used_count > 0) {
                        $existingPromoCode->decrement('used_count');
                    }
                }

                $promoCode?->increment('used_count');
            }

            return $lockedReservation->refresh()->load(['guest', 'company', 'rooms.room', 'rooms.ratePlan']);
        }, attempts: 3);
    }

    public function confirm(Branch $branch, Reservation $reservation): Reservation
    {
        return $this->transition($branch, $reservation, ReservationStatus::Confirmed);
    }

    public function checkIn(Branch $branch, Reservation $reservation): Reservation
    {
        return $this->transition($branch, $reservation, ReservationStatus::CheckedIn);
    }

    public function checkOut(Branch $branch, Reservation $reservation): Reservation
    {
        return $this->transition($branch, $reservation, ReservationStatus::CheckedOut);
    }

    public function cancel(Branch $branch, Reservation $reservation): Reservation
    {
        return $this->transition($branch, $reservation, ReservationStatus::Cancelled);
    }

    public function markNoShow(Branch $branch, Reservation $reservation): Reservation
    {
        return $this->transition($branch, $reservation, ReservationStatus::NoShow);
    }

    /**
     * @param array<int, array{
     *     room_id: int,
     *     rate_plan_id: int,
     *     stay_type: string,
     *     adults: int,
     *     children?: int,
     *     infants?: int,
     *     guest_ids?: array<int, int>
     * }> $roomSelections
     * @param  array<int, int>  $existingRoomIds
     * @param  array<int, int>  $existingRatePlanIds
     * @return array{
     *     prepared_rooms: array<int, array<string, mixed>>,
     *     gross_total: int,
     *     total_adults: int,
     *     total_children: int
     * }
     */
    private function prepareRoomSelections(
        Branch $branch,
        array $roomSelections,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
        array $existingRoomIds = [],
        array $existingRatePlanIds = [],
    ): array {
        if ($roomSelections === []) {
            throw ValidationException::withMessages([
                'rooms' => 'Select at least one room.',
            ]);
        }

        $roomIds = array_map(static fn (array $selection): int => (int) $selection['room_id'], $roomSelections);

        if (count($roomIds) !== count(array_unique($roomIds))) {
            throw ValidationException::withMessages([
                'rooms' => 'A room can only be selected once for a reservation.',
            ]);
        }

        $preparedRooms = [];
        $grossTotal = 0;
        $totalAdults = 0;
        $totalChildren = 0;

        foreach ($roomSelections as $selection) {
            $stayType = $this->stayType($selection['stay_type'] ?? null);
            $this->assertValidDates($stayType, $checkIn, $checkOut);

            $roomQuery = $branch->rooms()
                ->where('is_active', true);

            if (! in_array((int) $selection['room_id'], $existingRoomIds, true)) {
                $roomQuery->where('status', 'available');
            }

            $room = $roomQuery
                ->lockForUpdate()
                ->findOrFail($selection['room_id']);
            $ratePlanQuery = $branch->ratePlans();

            if (! in_array((int) $selection['rate_plan_id'], $existingRatePlanIds, true)) {
                $ratePlanQuery->where('is_active', true);
            }

            $ratePlan = $ratePlanQuery
                ->lockForUpdate()
                ->findOrFail($selection['rate_plan_id']);

            if ($room->stay_types !== 'both' && $room->stay_types !== $stayType->value) {
                throw ValidationException::withMessages([
                    'stay_type' => "Room {$room->number} does not support the selected stay type.",
                ]);
            }

            $adults = (int) $selection['adults'];
            $children = (int) ($selection['children'] ?? 0);
            $infants = (int) ($selection['infants'] ?? 0);
            $this->assertCapacity($room, $adults, $children, $infants);
            $this->availability->assertAvailable($branch, $room, $stayType, $checkIn, $checkOut);

            $quote = $this->availability->quote(
                $branch,
                $room,
                $ratePlan,
                $stayType,
                $checkIn,
                $checkOut,
                $adults,
                $children,
            );

            $preparedRooms[] = [
                'room' => $room,
                'rate_plan' => $ratePlan,
                'stay_type' => $stayType,
                'adults' => $adults,
                'children' => $children,
                'infants' => $infants,
                'quote' => $quote,
                'guest_ids' => $selection['guest_ids'] ?? [],
            ];
            $grossTotal += $quote['amount'];
            $totalAdults += $adults;
            $totalChildren += $children;
        }

        return [
            'prepared_rooms' => $preparedRooms,
            'gross_total' => $grossTotal,
            'total_adults' => $totalAdults,
            'total_children' => $totalChildren,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $preparedRooms
     */
    public function applyPromotion(array &$preparedRooms, ?PromoCode $promoCode, int $grossTotal): int
    {
        if ($promoCode === null || $promoCode->application_scope === 'whole_stay') {
            $discount = $this->discountAmount($promoCode, $grossTotal);
            $this->allocateDiscount($preparedRooms, $discount, $grossTotal);

            return $discount;
        }

        if ($promoCode->application_scope !== 'matching_nights') {
            throw ValidationException::withMessages(['promo_code_id' => 'This promotion has an invalid application scope.']);
        }

        $totalDiscount = 0;
        foreach ($preparedRooms as $index => $preparedRoom) {
            $roomDiscount = 0;
            $discountedDates = [];
            foreach ($preparedRoom['quote']['stay_dates'] as $stayDate) {
                $date = $stayDate['date'];
                $eligible = ($promoCode->valid_from === null || $date->greaterThanOrEqualTo($promoCode->valid_from->startOfDay()))
                    && ($promoCode->valid_to === null || $date->lessThanOrEqualTo($promoCode->valid_to->startOfDay()));
                $discount = $eligible ? $this->discountAmount($promoCode, $stayDate['amount']) : 0;
                $roomDiscount += $discount;
                $discountedDates[] = ['date' => $date, 'amount' => $stayDate['amount'] - $discount];
            }
            $totalDiscount += $roomDiscount;
            $preparedRooms[$index]['discounted_amount'] = $preparedRoom['quote']['amount'] - $roomDiscount;
            $preparedRooms[$index]['discounted_stay_dates'] = $discountedDates;
        }

        return $totalDiscount;
    }

    /**
     * @param  array<int, array<string, mixed>>  $preparedRooms
     */
    private function allocateDiscount(array &$preparedRooms, int $discount, int $grossTotal): void
    {
        $remainingDiscount = $discount;
        $remainingGross = $grossTotal;

        foreach ($preparedRooms as $index => $preparedRoom) {
            $roomDiscount = 0;
            $discountedStayDates = [];

            foreach ($preparedRoom['quote']['stay_dates'] as $stayDate) {
                $stayDateDiscount = $remainingGross === $stayDate['amount']
                    ? $remainingDiscount
                    : ($remainingGross === 0
                        ? 0
                        : intdiv($remainingDiscount * $stayDate['amount'], $remainingGross));
                $remainingDiscount -= $stayDateDiscount;
                $remainingGross -= $stayDate['amount'];
                $roomDiscount += $stayDateDiscount;
                $discountedStayDates[] = [
                    'date' => $stayDate['date'],
                    'amount' => $stayDate['amount'] - $stayDateDiscount,
                ];
            }

            $preparedRooms[$index]['discounted_amount'] = $preparedRoom['quote']['amount'] - $roomDiscount;
            $preparedRooms[$index]['discounted_stay_dates'] = $discountedStayDates;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $preparedRooms
     */
    private function persistRoomSelections(
        Branch $branch,
        Reservation $reservation,
        array $preparedRooms,
        Guest $leadGuest,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
    ): void {
        foreach ($preparedRooms as $preparedRoom) {
            /** @var Room $room */
            $room = $preparedRoom['room'];
            /** @var ReservationStayType $stayType */
            $stayType = $preparedRoom['stay_type'];
            $quote = $preparedRoom['quote'];

            $reservationRoom = $branch->reservationRooms()->create([
                'reservation_id' => $reservation->getKey(),
                'room_id' => $room->getKey(),
                'rate_plan_id' => $preparedRoom['rate_plan']->getKey(),
                'stay_type' => $stayType,
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'adults' => $preparedRoom['adults'],
                'children' => $preparedRoom['children'],
                'infants' => $preparedRoom['infants'],
                'extra_adults' => $quote['extra_adults'],
                'extra_children' => $quote['extra_children'],
                'extra_amount' => $quote['extra_amount'],
                'total_amount' => $preparedRoom['discounted_amount'],
                'status' => ReservationRoomStatus::Reserved,
            ]);

            $guestIds = $preparedRoom['guest_ids'] ?: [$leadGuest->getKey()];
            $this->attachGuests($branch, $reservationRoom, $guestIds, $leadGuest);

            foreach ($this->availability->blockSlots($stayType, $checkIn, $checkOut) as $slot) {
                $branch->roomBlocks()->create([
                    'room_id' => $room->getKey(),
                    'block_date' => $slot['date']->toDateString(),
                    'period' => $slot['period'],
                    'reservation_room_id' => $reservationRoom->getKey(),
                ]);
            }

            foreach ($preparedRoom['discounted_stay_dates'] as $stayDate) {
                $branch->roomNights()->create([
                    'room_id' => $room->getKey(),
                    'stay_date' => $stayDate['date']->toDateString(),
                    'reservation_room_id' => $reservationRoom->getKey(),
                    'rate_amount' => $stayDate['amount'],
                    'status' => RoomNightStatus::Held,
                ]);
            }
        }
    }

    private function assertBranchMember(Branch $branch, ?User $user): void
    {
        if ($user !== null && ! $branch->users()->whereKey($user->getKey())->exists()) {
            throw new AuthorizationException('You are not assigned to this branch.');
        }
    }

    private function assertRequiredDownPaymentReceived(Branch $branch, Reservation $reservation): void
    {
        $requiredAmount = (int) $reservation->deposit_required;

        if ($requiredAmount === 0) {
            return;
        }

        $folio = $branch->folios()
            ->where('reservation_id', $reservation->getKey())
            ->lockForUpdate()
            ->first();
        $receivedAmount = $folio === null
            ? 0
            : (int) $folio->payments()
                ->where('status', PaymentStatus::Completed->value)
                ->whereIn('type', [PaymentType::Payment->value, PaymentType::Deposit->value])
                ->sum('amount');
        $refundedAmount = $folio === null
            ? 0
            : (int) $folio->payments()
                ->where('status', PaymentStatus::Completed->value)
                ->where('type', PaymentType::Refund->value)
                ->sum('amount');
        $remainingAmount = max(0, $requiredAmount - ($receivedAmount - $refundedAmount));

        if ($remainingAmount > 0) {
            $formattedRequiredAmount = number_format($requiredAmount / 100, 2);
            $formattedRemainingAmount = number_format($remainingAmount / 100, 2);

            throw ValidationException::withMessages([
                'status' => "A down payment of {$branch->currency} {$formattedRequiredAmount} is required before confirmation; {$branch->currency} {$formattedRemainingAmount} more is due.",
            ]);
        }
    }

    private function transition(
        Branch $branch,
        Reservation $reservation,
        ReservationStatus $target,
    ): Reservation {
        return DB::transaction(function () use ($branch, $reservation, $target): Reservation {
            Branch::query()->lockForUpdate()->findOrFail($branch->getKey());
            $lockedReservation = $branch->reservations()
                ->lockForUpdate()
                ->findOrFail($reservation->getKey());
            $current = $lockedReservation->status;

            $allowedTransitions = [
                ReservationStatus::Pending->value => [
                    ReservationStatus::Confirmed,
                    ReservationStatus::Cancelled,
                    ReservationStatus::NoShow,
                ],
                ReservationStatus::Confirmed->value => [
                    ReservationStatus::CheckedIn,
                    ReservationStatus::Cancelled,
                    ReservationStatus::NoShow,
                ],
                ReservationStatus::CheckedIn->value => [
                    ReservationStatus::CheckedOut,
                ],
            ];

            if (! in_array($target, $allowedTransitions[$current->value] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => "A reservation cannot move from {$current->value} to {$target->value}.",
                ]);
            }

            if ($target === ReservationStatus::Confirmed) {
                $this->assertRequiredDownPaymentReceived($branch, $lockedReservation);
            }

            $lockedReservation->status = $target;
            $lockedReservation->save();
            $roomIds = $lockedReservation->rooms()->pluck('id');

            if ($target === ReservationStatus::CheckedIn) {
                $lockedReservation->rooms()->update(['status' => ReservationRoomStatus::InHouse->value]);
                RoomNight::query()
                    ->where('branch_id', $branch->getKey())
                    ->whereIn('reservation_room_id', $roomIds)
                    ->update(['status' => RoomNightStatus::Occupied->value]);
                GuestCheckedIn::dispatch($lockedReservation);
            } elseif ($target === ReservationStatus::CheckedOut) {
                $lockedReservation->rooms()->update(['status' => ReservationRoomStatus::Completed->value]);
                RoomBlock::query()
                    ->where('branch_id', $branch->getKey())
                    ->whereIn('reservation_room_id', $roomIds)
                    ->delete();
                GuestCheckedOut::dispatch($lockedReservation);
            } elseif (in_array($target, [ReservationStatus::Cancelled, ReservationStatus::NoShow], true)) {
                $lockedReservation->rooms()->update(['status' => ReservationRoomStatus::Cancelled->value]);
                RoomBlock::query()
                    ->where('branch_id', $branch->getKey())
                    ->whereIn('reservation_room_id', $roomIds)
                    ->delete();
                RoomNight::query()
                    ->where('branch_id', $branch->getKey())
                    ->whereIn('reservation_room_id', $roomIds)
                    ->delete();
            } elseif ($target === ReservationStatus::Confirmed) {
                ReservationConfirmed::dispatch($lockedReservation);
            }

            return $lockedReservation->refresh()->load(['guest', 'company', 'rooms.room', 'rooms.ratePlan']);
        }, attempts: 3);
    }

    /**
     * @param  array<int, array{rate_plan: RatePlan}>  $preparedRooms
     */
    public function resolvePromoCode(
        Branch $branch,
        ?int $promoCodeId,
        array $preparedRooms,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
        ?int $existingPromoCodeId = null,
        bool $lock = true,
    ): ?PromoCode {
        if ($promoCodeId === null) {
            return null;
        }

        $query = PromoCode::query()->where('branch_id', $branch->getKey());

        if ($lock) {
            $query->lockForUpdate();
        }

        $promoCode = $query->findOrFail($promoCodeId);

        $ratePlanIds = array_unique(array_map(
            static fn (array $preparedRoom): int => (int) $preparedRoom['rate_plan']->getKey(),
            $preparedRooms,
        ));

        $isExistingPromoCode = $existingPromoCodeId === (int) $promoCode->getKey();

        if (! $isExistingPromoCode && ! $promoCode->is_active) {
            throw ValidationException::withMessages(['promo_code_id' => 'This promo code is inactive.']);
        }

        $lastStayDate = $checkOut->greaterThan($checkIn) ? $checkOut->subDay() : $checkIn;
        $outsidePeriod = $promoCode->application_scope === 'matching_nights'
            ? (($promoCode->valid_from !== null && $lastStayDate->lessThan($promoCode->valid_from->startOfDay()))
                || ($promoCode->valid_to !== null && $checkIn->greaterThan($promoCode->valid_to->startOfDay())))
            : (($promoCode->valid_from !== null && $checkIn->lessThan($promoCode->valid_from->startOfDay()))
                || ($promoCode->valid_to !== null && $checkOut->greaterThan($promoCode->valid_to->endOfDay())));
        if (! $isExistingPromoCode && $outsidePeriod) {
            throw ValidationException::withMessages(['promo_code_id' => 'This promo code is not valid for the selected dates.']);
        }

        if (! $isExistingPromoCode && $promoCode->book_by !== null
            && now($branch->timezone)->toDateString() > $promoCode->book_by->toDateString()) {
            throw ValidationException::withMessages(['promo_code_id' => 'The booking deadline for this promo code has passed.']);
        }

        if (
            ! $isExistingPromoCode
            && $promoCode->usage_limit !== null
            && $promoCode->used_count >= $promoCode->usage_limit
        ) {
            throw ValidationException::withMessages(['promo_code_id' => 'This promo code has reached its usage limit.']);
        }

        if (count($ratePlanIds) !== 1 || reset($ratePlanIds) !== (int) $promoCode->rate_plan_id) {
            throw ValidationException::withMessages([
                'promo_code_id' => 'This promo code does not apply to the selected rate plans.',
            ]);
        }

        return $promoCode;
    }

    public function discountAmount(?PromoCode $promoCode, int $grossTotal): int
    {
        if ($promoCode === null) {
            return 0;
        }

        if ($promoCode->discount_type === 'percent') {
            if ($promoCode->discount_value > 100) {
                throw ValidationException::withMessages([
                    'promo_code_id' => 'The promo code discount cannot exceed 100 percent.',
                ]);
            }

            return intdiv($grossTotal, 100) * $promoCode->discount_value
                + intdiv(($grossTotal % 100) * $promoCode->discount_value, 100);
        }

        return min($grossTotal, $promoCode->discount_value);
    }

    /**
     * @param  array<int, int>  $guestIds
     */
    private function attachGuests(
        Branch $branch,
        ReservationRoom $reservationRoom,
        array $guestIds,
        Guest $leadGuest,
    ): void {
        $guestIds = array_values(array_unique(array_map('intval', $guestIds)));

        if ($guestIds === []) {
            throw ValidationException::withMessages([
                'guest_ids' => 'Select at least one guest for each room.',
            ]);
        }

        $validGuestIds = Guest::query()
            ->where('organization_id', $branch->organization_id)
            ->whereIn('id', $guestIds)
            ->pluck('id')
            ->map(static fn (int|string $id): int => (int) $id)
            ->all();

        if (count($validGuestIds) !== count($guestIds)) {
            throw ValidationException::withMessages([
                'guest_ids' => 'Guests must belong to the same organization as the selected branch.',
            ]);
        }

        $pivot = [];

        foreach ($guestIds as $guestId) {
            $pivot[$guestId] = ['is_primary' => $guestId === $leadGuest->getKey()];
        }

        if (! in_array($leadGuest->getKey(), $guestIds, true)) {
            $firstGuestId = $guestIds[0];
            $pivot[$firstGuestId]['is_primary'] = true;
        }

        $reservationRoom->guests()->sync($pivot);
    }

    private function assertCapacity(Room $room, int $adults, int $children, int $infants): void
    {
        if (
            $adults < 1
            || $children < 0
            || $infants < 0
            || $adults > $room->max_adults
            || $children > $room->max_children
            || $adults + $children + $infants > $room->max_occupancy
        ) {
            throw ValidationException::withMessages([
                'rooms' => 'The selected room does not have capacity for the requested guests.',
            ]);
        }
    }

    private function assertValidDates(
        ReservationStayType $stayType,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
    ): void {
        if (
            ($stayType === ReservationStayType::Night && $checkOut->lessThanOrEqualTo($checkIn))
            || ($stayType === ReservationStayType::Day && ! $checkOut->equalTo($checkIn))
        ) {
            throw ValidationException::withMessages([
                'check_out' => 'The check-out date is invalid for the selected stay type.',
            ]);
        }
    }

    private function reservationSource(mixed $source, Branch $branch, ?ReservationSource $existingSource = null): ReservationSource
    {
        if (! is_string($source) || ($enum = ReservationSource::tryFrom($source)) === null) {
            throw ValidationException::withMessages(['source' => 'Select a valid reservation source.']);
        }

        if ($enum !== $existingSource && ! $enum->availableFor($branch)) {
            throw ValidationException::withMessages(['source' => 'This booking source is not configured for the current branch.']);
        }

        return $enum;
    }

    private function initialReservationStatus(mixed $status): ReservationStatus
    {
        if (! is_string($status)) {
            throw ValidationException::withMessages(['status' => 'Select a valid reservation status.']);
        }

        $enum = ReservationStatus::tryFrom($status);

        if (! in_array($enum, [ReservationStatus::Pending, ReservationStatus::Confirmed], true)) {
            throw ValidationException::withMessages([
                'status' => 'A new reservation must be pending or confirmed.',
            ]);
        }

        return $enum;
    }

    private function stayType(mixed $stayType): ReservationStayType
    {
        if (! is_string($stayType) || ($enum = ReservationStayType::tryFrom($stayType)) === null) {
            throw ValidationException::withMessages(['stay_type' => 'Select a valid stay type.']);
        }

        return $enum;
    }
}
