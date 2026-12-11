<?php

namespace App\Services;

use App\Enums\FolioItemType;
use App\Enums\FolioStatus;
use App\Enums\FolioType;
use App\Enums\ReservationStatus;
use App\Enums\ReservationStayType;
use App\Enums\RoomNightStatus;
use App\Models\Branch;
use App\Models\Folio;
use App\Models\FolioItem;
use App\Models\Reservation;
use App\Models\RoomNight;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FolioService
{
    public function __construct(private AccountingBilling $accounting) {}

    public function openForReservation(Branch $branch, Reservation $reservation): Folio
    {
        return DB::transaction(function () use ($branch, $reservation): Folio {
            $lockedReservation = $branch->reservations()
                ->lockForUpdate()
                ->findOrFail($reservation->getKey());

            $folio = $branch->folios()
                ->where('reservation_id', $lockedReservation->getKey())
                ->lockForUpdate()
                ->first();

            if ($folio !== null) {
                return $folio;
            }

            return $branch->folios()->create([
                'folio_no' => 'FOL-'.$branch->getKey().'-'.Str::upper(Str::random(8)),
                'reservation_id' => $lockedReservation->getKey(),
                'guest_id' => $lockedReservation->guest_id,
                'company_id' => $lockedReservation->company_id,
                'type' => $lockedReservation->company_id === null ? FolioType::Guest : FolioType::Company,
                'status' => FolioStatus::Open,
                'currency' => $branch->currency,
                'opened_at' => now($branch->timezone),
            ]);
        }, attempts: 3);
    }

    public function prepareForCheckIn(Branch $branch, Reservation $reservation): Folio
    {
        $folio = $this->openForReservation($branch, $reservation);

        $dayStayNights = $branch->roomNights()
            ->whereHas('reservationRoom', function ($query) use ($reservation): void {
                $query->where('reservation_id', $reservation->getKey())
                    ->where('stay_type', ReservationStayType::Day->value);
            })
            ->where('status', RoomNightStatus::Occupied->value)
            ->with(['reservationRoom.room'])
            ->orderBy('stay_date')
            ->orderBy('id')
            ->get();

        foreach ($dayStayNights as $roomNight) {
            $this->postRoomNightCharge($branch, $folio, $roomNight, 'reservations');
        }

        return $folio;
    }

    public function prepareForCheckOut(Branch $branch, Reservation $reservation): Folio
    {
        $lockedReservation = $branch->reservations()->findOrFail($reservation->getKey());

        if ($lockedReservation->status !== ReservationStatus::CheckedOut) {
            throw ValidationException::withMessages([
                'reservation' => 'Room-night charges can only be finalized after checkout.',
            ]);
        }

        $folio = $branch->folios()
            ->where('reservation_id', $lockedReservation->getKey())
            ->first() ?? $this->openForReservation($branch, $lockedReservation);

        $nightStayNights = $branch->roomNights()
            ->whereDate('stay_date', '<', $lockedReservation->check_out->toDateString())
            ->whereHas('reservationRoom', function ($query) use ($lockedReservation): void {
                $query->where('reservation_id', $lockedReservation->getKey())
                    ->where('stay_type', ReservationStayType::Night->value);
            })
            ->where('status', RoomNightStatus::Occupied->value)
            ->with(['reservationRoom.room'])
            ->orderBy('stay_date')
            ->orderBy('id')
            ->get();

        foreach ($nightStayNights as $roomNight) {
            $this->postRoomNightCharge($branch, $folio, $roomNight, 'night_audit');
        }

        return $folio;
    }

    public function postRoomNightCharge(
        Branch $branch,
        Folio $folio,
        RoomNight $roomNight,
        string $sourceModule,
        ?User $actor = null,
    ): FolioItem {
        if ($actor !== null && ! $branch->users()->whereKey($actor->getKey())->exists()) {
            throw new AuthorizationException('You are not assigned to this branch.');
        }

        return DB::transaction(function () use ($branch, $folio, $roomNight, $sourceModule, $actor): FolioItem {
            Branch::query()->lockForUpdate()->findOrFail($branch->getKey());
            $lockedFolio = $branch->folios()
                ->lockForUpdate()
                ->findOrFail($folio->getKey());
            $lockedRoomNight = $branch->roomNights()
                ->with(['reservationRoom.reservation', 'reservationRoom.room'])
                ->lockForUpdate()
                ->findOrFail($roomNight->getKey());

            if (
                (int) $lockedFolio->branch_id !== (int) $branch->getKey()
                || (int) $lockedFolio->reservation_id !== (int) $lockedRoomNight->reservationRoom->reservation_id
            ) {
                throw ValidationException::withMessages([
                    'folio' => 'The room night does not belong to this folio.',
                ]);
            }

            if ($lockedFolio->status !== FolioStatus::Open) {
                throw ValidationException::withMessages([
                    'folio' => 'Charges can only be posted to an open folio.',
                ]);
            }

            if ($lockedRoomNight->status !== RoomNightStatus::Occupied) {
                throw ValidationException::withMessages([
                    'room_night' => 'Only occupied room nights can be charged.',
                ]);
            }

            $existingItem = $lockedFolio->items()
                ->where('source_module', $sourceModule)
                ->where('source_type', 'room_night')
                ->where('source_id', $lockedRoomNight->getKey())
                ->first();

            if ($existingItem !== null) {
                return $existingItem;
            }

            $amounts = $this->calculateChargeAmounts($branch, $lockedRoomNight->rate_amount);
            $roomName = $lockedRoomNight->reservationRoom->room?->number
                ?? $lockedRoomNight->reservationRoom->room?->name
                ?? 'Room';

            $item = $branch->folioItems()->create([
                'folio_id' => $lockedFolio->getKey(),
                'type' => FolioItemType::Charge,
                'description' => "Room {$roomName} - stay date {$lockedRoomNight->stay_date->toDateString()}",
                'quantity' => 1,
                'unit_amount' => $amounts['amount'],
                'amount' => $amounts['amount'],
                'tax_amount' => $amounts['tax_amount'],
                'service_amount' => $amounts['service_amount'],
                'source_module' => $sourceModule,
                'source_type' => 'room_night',
                'source_id' => $lockedRoomNight->getKey(),
                'posted_on' => $lockedRoomNight->stay_date,
            ]);
            $this->accounting->itemChanged($branch, $lockedFolio, $item, false, $actor);

            return $item;
        }, attempts: 3);
    }

    public function close(Branch $branch, Folio $folio): Folio
    {
        return DB::transaction(function () use ($branch, $folio): Folio {
            $lockedFolio = $branch->folios()->lockForUpdate()->findOrFail($folio->getKey());

            if ($lockedFolio->status === FolioStatus::Closed) {
                return $lockedFolio;
            }

            if ($lockedFolio->status === FolioStatus::Void) {
                throw ValidationException::withMessages([
                    'folio' => 'A void folio cannot be closed.',
                ]);
            }

            $lockedFolio->forceFill([
                'status' => FolioStatus::Closed,
                'closed_at' => now($branch->timezone),
            ])->save();

            return $lockedFolio;
        }, attempts: 3);
    }

    public function voidItem(Branch $branch, FolioItem $folioItem, string $reason, ?User $actor): FolioItem
    {
        if (trim($reason) === '' || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages([
                'reason' => 'Provide a reason of 255 characters or fewer.',
            ]);
        }

        if ($actor !== null && ! $branch->users()->whereKey($actor->getKey())->exists()) {
            throw new AuthorizationException('You are not assigned to this branch.');
        }

        return DB::transaction(function () use ($branch, $folioItem, $reason, $actor): FolioItem {
            Branch::query()->lockForUpdate()->findOrFail($branch->getKey());
            $folio = $branch->folios()->lockForUpdate()->findOrFail($folioItem->folio_id);
            $lockedItem = $branch->folioItems()
                ->where('folio_id', $folio->getKey())
                ->lockForUpdate()
                ->findOrFail($folioItem->getKey());

            if ($folio->status !== FolioStatus::Open) {
                throw ValidationException::withMessages([
                    'folio_item' => 'Items can only be voided while the folio is open.',
                ]);
            }

            if ($lockedItem->voided_at !== null) {
                return $lockedItem;
            }

            $lockedItem->forceFill([
                'voided_at' => now($branch->timezone),
                'voided_by' => $actor?->getKey(),
                'void_reason' => $reason,
            ])->save();
            $this->accounting->itemChanged($branch, $folio, $lockedItem, true, $actor);

            return $lockedItem;
        }, attempts: 3);
    }

    public function reverseItem(Branch $branch, FolioItem $folioItem, ?User $actor = null): FolioItem
    {
        if ($actor !== null && ! $branch->users()->whereKey($actor->getKey())->exists()) {
            throw new AuthorizationException('You are not assigned to this branch.');
        }

        return DB::transaction(function () use ($branch, $folioItem, $actor): FolioItem {
            Branch::query()->lockForUpdate()->findOrFail($branch->getKey());
            $folio = $branch->folios()->lockForUpdate()->findOrFail($folioItem->folio_id);
            $lockedItem = $branch->folioItems()
                ->where('folio_id', $folio->getKey())
                ->lockForUpdate()
                ->findOrFail($folioItem->getKey());

            if ($folio->status !== FolioStatus::Open) {
                throw ValidationException::withMessages([
                    'folio_item' => 'Items can only be reversed while the folio is open.',
                ]);
            }

            if ($lockedItem->voided_at !== null || $lockedItem->type === FolioItemType::Reversal) {
                throw ValidationException::withMessages([
                    'folio_item' => 'This item cannot be reversed.',
                ]);
            }

            $existingReversal = $branch->folioItems()
                ->where('reverses_item_id', $lockedItem->getKey())
                ->first();

            if ($existingReversal !== null) {
                return $existingReversal;
            }

            $reversal = $branch->folioItems()->create([
                'folio_id' => $folio->getKey(),
                'type' => FolioItemType::Reversal,
                'description' => Str::limit('Reversal - '.$lockedItem->description, 255, ''),
                'quantity' => $lockedItem->quantity,
                'unit_amount' => -$lockedItem->unit_amount,
                'amount' => -$lockedItem->amount,
                'tax_amount' => -$lockedItem->tax_amount,
                'service_amount' => -$lockedItem->service_amount,
                'source_module' => 'billing',
                'source_type' => 'folio_item_reversal',
                'source_id' => $lockedItem->getKey(),
                'posted_on' => now($branch->timezone)->toDateString(),
                'reverses_item_id' => $lockedItem->getKey(),
            ]);
            $this->accounting->itemChanged($branch, $folio, $reversal, false, $actor);

            return $reversal;
        }, attempts: 3);
    }

    public function balance(Folio $folio): int
    {
        $charges = (int) $folio->items()
            ->whereNull('voided_at')
            ->sum(DB::raw('amount + tax_amount + service_amount'));

        $payments = (int) $folio->payments()
            ->where('status', 'completed')
            ->whereIn('type', ['payment', 'deposit'])
            ->sum('amount');

        $refunds = (int) $folio->payments()
            ->where('status', 'completed')
            ->where('type', 'refund')
            ->sum('amount');

        return $charges - $payments + $refunds;
    }

    /**
     * @return array{amount: int, tax_amount: int, service_amount: int}
     */
    private function calculateChargeAmounts(Branch $branch, int $grossAmount): array
    {
        $rules = $branch->taxRules()
            ->where('is_active', true)
            ->whereIn('applies_to', ['room', 'all'])
            ->orderBy('id')
            ->get(['id', 'kind', 'rate_bps', 'is_inclusive']);
        $inclusiveRules = $rules->where('is_inclusive', true)->values();
        $inclusiveRate = (int) $inclusiveRules->sum('rate_bps');
        $inclusiveAmount = $inclusiveRate === 0
            ? 0
            : intdiv($grossAmount * $inclusiveRate, 10_000 + $inclusiveRate);
        $taxAmount = 0;
        $serviceAmount = 0;
        $allocatedInclusiveAmount = 0;
        $baseAmount = $grossAmount - $inclusiveAmount;

        foreach ($rules as $rule) {
            $ruleAmount = 0;

            if ($rule->is_inclusive && $inclusiveRate > 0) {
                $isLastInclusiveRule = $inclusiveRules->last()->is($rule);
                $ruleAmount = $isLastInclusiveRule
                    ? $inclusiveAmount - $allocatedInclusiveAmount
                    : intdiv($inclusiveAmount * $rule->rate_bps, $inclusiveRate);
                $allocatedInclusiveAmount += $ruleAmount;
            } elseif (! $rule->is_inclusive) {
                $ruleAmount = intdiv($baseAmount * $rule->rate_bps, 10_000);
            }

            if ($rule->kind === 'service') {
                $serviceAmount += $ruleAmount;
            } else {
                $taxAmount += $ruleAmount;
            }
        }

        return [
            'amount' => $baseAmount,
            'tax_amount' => $taxAmount,
            'service_amount' => $serviceAmount,
        ];
    }
}
