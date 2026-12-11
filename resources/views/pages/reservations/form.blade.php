<?php

use App\Enums\ReservationSource;
use App\Enums\ReservationStayType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Guest;
use App\Models\PromoCode;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Services\FolioService;
use App\Services\MoneyAmount;
use App\Services\ReservationAvailability;
use App\Services\ReservationBookingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('New reservation')] class extends Component
{
    #[Locked]
    public ?int $reservationId = null;

    public ?int $folioId = null;

    public string $guestId = '';

    public string $newGuestFirstName = '';

    public string $newGuestLastName = '';

    public string $newGuestPhone = '';

    public string $companyId = '';

    public string $promoCodeId = '';

    public string $source = 'walk_in';

    public string $stayType = 'night';

    public string $checkIn = '';

    public string $checkOut = '';

    public string $depositRequired = '0.00';

    #[Locked]
    public bool $depositManuallyEdited = false;

    public string $specialRequests = '';

    public string $currency = 'PHP';

    #[Locked]
    public ?int $estimatedTotal = null;

    /**
     * @var array<int, array{key: string, room_id: string, rate_plan_id: string, adults: int, children: int, infants: int}>
     */
    public array $roomSelections = [
        ['key' => 'new-0', 'room_id' => '', 'rate_plan_id' => '', 'adults' => 1, 'children' => 0, 'infants' => 0],
    ];

    /**
     * @var array<int, array{id: int, name: string}>
     */
    public array $guests = [];

    /**
     * @var array<int, array{id: int, name: string, type: string}>
     */
    public array $companies = [];

    /**
     * @var array<int, array{id: int, name: string, number: string, stay_types: string, status: string, max_occupancy: int, base_rate: int}>
     */
    public array $rooms = [];

    /** @var array<int, array<int, string>> */
    #[Locked]
    public array $blockedPeriods = [];

    /** @var array<int, array<int, string>> */
    #[Locked]
    public array $availableStayDates = [];

    #[Locked]
    public bool $availabilityKnown = false;

    #[Locked]
    public string $calendarMonth = '';

    #[Locked]
    public bool $calendarAwaitingCheckout = false;

    /** @var array<int, array{date: string, day: int, current_month: bool, disabled: bool}> */
    #[Locked]
    public array $calendarDays = [];

    /**
     * @var array<int, array{id: int, name: string, code: string, is_active: bool}>
     */
    public array $ratePlans = [];

    /**
     * @var array<int, array{id: int, code: string, rate_plan_id: int}>
     */
    public array $promoCodes = [];

    /** @var array<int, array{value: string, label: string}> */
    public array $sourceOptions = [];

    public function mount(?Reservation $reservation = null): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $this->currency = $branch->currency;
        $this->checkIn = now()->toDateString();
        $this->checkOut = now()->addDay()->toDateString();

        if ($reservation !== null) {
            $reservation = $branch->reservations()
                ->with(['rooms.room', 'rooms.ratePlan', 'rooms.guests:id'])
                ->whereKey($reservation->getKey())
                ->firstOrFail();

            abort_unless(in_array($reservation->status->value, ['pending', 'confirmed'], true), 404);

            $this->reservationId = $reservation->id;
            $this->guestId = (string) $reservation->guest_id;
            $this->companyId = $reservation->company_id === null ? '' : (string) $reservation->company_id;
            $this->promoCodeId = $reservation->promo_code_id === null ? '' : (string) $reservation->promo_code_id;
            $this->source = $reservation->source->value;
            $this->checkIn = $reservation->check_in->toDateString();
            $this->checkOut = $reservation->check_out->toDateString();
            $this->depositRequired = MoneyAmount::fromMinorUnits($reservation->deposit_required);
            $this->depositManuallyEdited = true;
            $this->specialRequests = $reservation->special_requests ?? '';
            $this->folioId = $branch->folios()->where('reservation_id', $reservation->getKey())->value('id');
            $this->roomSelections = $reservation->rooms
                ->map(fn ($reservationRoom): array => [
                    'key' => 'existing-'.$reservationRoom->getKey(),
                    'room_id' => (string) $reservationRoom->room_id,
                    'rate_plan_id' => (string) $reservationRoom->rate_plan_id,
                    'adults' => $reservationRoom->adults,
                    'children' => $reservationRoom->children,
                    'infants' => $reservationRoom->infants,
                ])
                ->values()
                ->all();

            $this->stayType = $reservation->rooms->first()?->stay_type->value ?? 'night';
        }

        $existingRoomIds = $reservation?->rooms->pluck('room_id')->all() ?? [];
        $existingRatePlanIds = $reservation?->rooms->pluck('rate_plan_id')->all() ?? [];

        $this->sourceOptions = collect(ReservationSource::cases())
            ->filter(fn (ReservationSource $source): bool => $source->availableFor($branch) || $source === $reservation?->source)
            ->map(fn (ReservationSource $source): array => ['value' => $source->value, 'label' => $source->label()])
            ->values()
            ->all();

        $this->guests = Guest::query()
            ->where('organization_id', $branch->organization_id)
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(300)
            ->get(['id', 'first_name', 'last_name'])
            ->map(fn (Guest $guest): array => [
                'id' => $guest->id,
                'name' => trim($guest->first_name.' '.$guest->last_name),
            ])
            ->all();
        $this->companies = $branch->organization->companies()
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name', 'type'])
            ->map(fn (Company $company): array => [
                'id' => $company->id,
                'name' => $company->name,
                'type' => $company->type->value,
            ])
            ->all();
        $this->rooms = $branch->rooms()
            ->where('is_active', true)
            ->where(function ($query) use ($existingRoomIds): void {
                $query->where('status', 'available');

                if ($existingRoomIds !== []) {
                    $query->orWhereIn('id', $existingRoomIds);
                }
            })
            ->orderBy('number')
            ->get(['id', 'name', 'number', 'stay_types', 'status', 'max_occupancy', 'base_rate'])
            ->map(fn (Room $room): array => [
                'id' => $room->id,
                'name' => $room->name,
                'number' => $room->number,
                'stay_types' => $room->stay_types,
                'status' => $room->status,
                'max_occupancy' => $room->max_occupancy,
                'base_rate' => $room->base_rate,
            ])
            ->all();
        $this->ratePlans = $branch->ratePlans()
            ->where(function ($query) use ($existingRatePlanIds): void {
                $query->where('is_active', true);

                if ($existingRatePlanIds !== []) {
                    $query->orWhereIn('id', $existingRatePlanIds);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'is_active'])
            ->map(fn (RatePlan $ratePlan): array => [
                'id' => $ratePlan->id,
                'name' => $ratePlan->name,
                'code' => $ratePlan->code,
                'is_active' => (bool) $ratePlan->is_active,
            ])
            ->all();
        if ($reservation === null) {
            $this->roomSelections[0]['rate_plan_id'] = $this->onlyActiveRatePlanId();
        }
        $existingPromoCodeId = $reservation?->promo_code_id;
        $this->promoCodes = $branch->promoCodes()
            ->where(function ($query) use ($existingPromoCodeId): void {
                $query->where(function ($query): void {
                    $query->where('is_active', true)
                        ->where(function ($query): void {
                            $query->whereNull('valid_to')->orWhereDate('valid_to', '>=', now()->toDateString());
                        });
                });

                if ($existingPromoCodeId !== null) {
                    $query->orWhereKey($existingPromoCodeId);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'rate_plan_id'])
            ->map(fn (PromoCode $promoCode): array => [
                'id' => $promoCode->id,
                'code' => $promoCode->code,
                'rate_plan_id' => $promoCode->rate_plan_id,
            ])
            ->all();
        $this->calendarMonth = CarbonImmutable::parse($this->checkIn)->startOfMonth()->toDateString();
        $this->loadCalendar();
        $this->loadRoomAvailability();
    }

    public function addGuest(): void
    {
        $user = $this->authorizedUser();
        abort_unless($user->can('guests.manage'), 403);
        $branch = $this->currentBranch($user);
        $this->newGuestFirstName = trim($this->newGuestFirstName);
        $this->newGuestLastName = trim($this->newGuestLastName);
        $this->newGuestPhone = trim($this->newGuestPhone);
        $validated = $this->validate([
            'newGuestFirstName' => ['required', 'string', 'max:100'],
            'newGuestLastName' => ['required', 'string', 'max:100'],
            'newGuestPhone' => ['nullable', 'string', 'max:50'],
        ]);
        $guest = $branch->organization->guests()->create([
            'first_name' => $validated['newGuestFirstName'],
            'last_name' => $validated['newGuestLastName'],
            'phone' => $validated['newGuestPhone'] ?: null,
        ]);

        $this->guests[] = ['id' => $guest->id, 'name' => trim($guest->first_name.' '.$guest->last_name)];
        $this->guestId = (string) $guest->id;
        $this->reset('newGuestFirstName', 'newGuestLastName', 'newGuestPhone');
        $this->resetErrorBag('guestId');
    }

    private function onlyActiveRatePlanId(): string
    {
        $activePlans = array_values(array_filter($this->ratePlans, fn (array $plan): bool => $plan['is_active']));

        return count($activePlans) === 1 ? (string) $activePlans[0]['id'] : '';
    }

    public function updatedStayType(): void
    {
        if ($this->stayType === ReservationStayType::Day->value) {
            $this->checkOut = $this->checkIn;
        } elseif ($this->checkIn !== '' && $this->checkOut <= $this->checkIn
            && Validator::make(['date' => $this->checkIn], ['date' => ['date_format:Y-m-d']])->passes()) {
            $this->checkOut = CarbonImmutable::parse($this->checkIn)->addDay()->toDateString();
        }

        $this->calendarAwaitingCheckout = false;
        $this->updateSuggestedDeposit();
        $this->loadRoomAvailability();
    }

    public function updatedCheckIn(): void
    {
        if ($this->stayType === ReservationStayType::Day->value) {
            $this->checkOut = $this->checkIn;
        } elseif ($this->checkIn !== '' && $this->checkOut <= $this->checkIn
            && Validator::make(['date' => $this->checkIn], ['date' => ['date_format:Y-m-d']])->passes()) {
            $this->checkOut = CarbonImmutable::parse($this->checkIn)->addDay()->toDateString();
        }

        if (Validator::make(['date' => $this->checkIn], ['date' => ['required', 'date_format:Y-m-d']])->passes()) {
            $this->calendarMonth = CarbonImmutable::parse($this->checkIn)->startOfMonth()->toDateString();
            $this->loadCalendar();
        }
        $this->calendarAwaitingCheckout = false;
        $this->updateSuggestedDeposit();
        $this->loadRoomAvailability();
    }

    public function changeCalendarMonth(int $direction): void
    {
        $this->currentBranch($this->authorizedUser());
        abort_unless(in_array($direction, [-1, 1], true), 422);
        $month = CarbonImmutable::parse($this->calendarMonth)->addMonthsNoOverflow($direction);
        abort_unless($month->year >= 1900 && $month->year <= 9998, 422);
        $this->calendarMonth = $month->toDateString();
        $this->loadCalendar();
    }

    public function selectCalendarDate(string $date): void
    {
        $this->currentBranch($this->authorizedUser());
        $rules = ['required', 'date_format:Y-m-d'];
        if ($this->reservationId === null) {
            $rules[] = 'after_or_equal:today';
        }
        validator(['date' => $date], ['date' => $rules])->validate();

        if ($this->stayType === ReservationStayType::Day->value) {
            $this->checkIn = $date;
            $this->checkOut = $date;
            $this->calendarAwaitingCheckout = false;
        } elseif ($this->calendarAwaitingCheckout && $date > $this->checkIn) {
            $this->checkOut = $date;
            $this->calendarAwaitingCheckout = false;
        } else {
            $this->checkIn = $date;
            $this->checkOut = CarbonImmutable::parse($date)->addDay()->toDateString();
            $this->calendarAwaitingCheckout = true;
        }
        $this->calendarMonth = CarbonImmutable::parse($date)->startOfMonth()->toDateString();
        $this->loadCalendar();
        $this->updateSuggestedDeposit();
        $this->loadRoomAvailability();
    }

    private function loadCalendar(): void
    {
        $month = CarbonImmutable::parse($this->calendarMonth)->startOfMonth();
        $first = $month->startOfWeek(\Carbon\CarbonInterface::MONDAY);
        $this->calendarDays = [];
        for ($offset = 0; $offset < 42; $offset++) {
            $date = $first->addDays($offset);
            $this->calendarDays[] = [
                'date' => $date->toDateString(),
                'day' => $date->day,
                'current_month' => $date->month === $month->month,
                'disabled' => $this->reservationId === null && $date->toDateString() < now()->toDateString(),
            ];
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['checkOut', 'promoCodeId'], true) || str_starts_with($property, 'roomSelections')) {
            $this->updateSuggestedDeposit();
        }

        if ($property === 'checkOut') {
            $this->loadRoomAvailability();
        }
    }

    private function loadRoomAvailability(): void
    {
        $this->availabilityKnown = false;
        $this->blockedPeriods = [];
        $this->availableStayDates = [];

        $validator = Validator::make([
            'stayType' => $this->stayType,
            'checkIn' => $this->checkIn,
            'checkOut' => $this->checkOut,
        ], [
            'stayType' => ['required', Rule::enum(ReservationStayType::class)],
            'checkIn' => ['required', 'date_format:Y-m-d'],
            'checkOut' => ['required', 'date_format:Y-m-d', $this->stayType === 'day' ? 'same:checkIn' : 'after:checkIn'],
        ]);

        if ($validator->fails()) {
            return;
        }

        $checkIn = CarbonImmutable::parse($this->checkIn)->startOfDay();
        $checkOut = CarbonImmutable::parse($this->checkOut)->startOfDay();

        if ($checkIn->diffInDays($checkOut) > 366) {
            return;
        }

        $branch = $this->currentBranch($this->authorizedUser());
        $availability = app(ReservationAvailability::class);
        $stayType = ReservationStayType::from($this->stayType);
        $this->blockedPeriods = $availability->blockedPeriodsByRoom(
            $branch,
            $stayType,
            $checkIn,
            $checkOut,
            $this->reservationId,
        );
        foreach ($this->blockedPeriods as $roomId => $periods) {
            $periodLookup = array_fill_keys($periods, true);
            $dates = [];

            for ($date = $checkIn; $date->lessThan($checkOut) || $this->stayType === 'day'; $date = $date->addDay()) {
                $available = true;
                foreach ($availability->blockSlots($stayType, $date, $date->addDay()) as $slot) {
                    if (isset($periodLookup[$slot['date']->toDateString().' '.strtoupper($slot['period']->value)])) {
                        $available = false;
                        break;
                    }
                }

                if ($available) {
                    $dates[] = $date->toDateString();
                }

                if ($this->stayType === 'day') {
                    break;
                }
            }

            $this->availableStayDates[$roomId] = $dates;
        }
        $this->availabilityKnown = true;
    }

    public function updatingDepositRequired(): void
    {
        $this->depositManuallyEdited = true;
    }

    public function addRoom(): void
    {
        if (count($this->roomSelections) >= 10) {
            return;
        }

        $this->roomSelections[] = [
            'key' => (string) Str::uuid(),
            'room_id' => '',
            'rate_plan_id' => $this->onlyActiveRatePlanId(),
            'adults' => 1,
            'children' => 0,
            'infants' => 0,
        ];
        $this->updateSuggestedDeposit();
    }

    public function removeRoom(int $index): void
    {
        if (count($this->roomSelections) <= 1 || ! array_key_exists($index, $this->roomSelections)) {
            return;
        }

        unset($this->roomSelections[$index]);
        $this->roomSelections = array_values($this->roomSelections);
        $this->updateSuggestedDeposit();
    }

    private function updateSuggestedDeposit(): void
    {
        $this->estimatedTotal = null;
        if (! $this->depositManuallyEdited) {
            $this->depositRequired = '';
        }

        $this->resetErrorBag('rooms');
        $rules = [
            'stayType' => ['required', Rule::enum(ReservationStayType::class)],
            'checkIn' => ['required', 'date_format:Y-m-d'],
            'checkOut' => ['required', 'date_format:Y-m-d', $this->stayType === 'day' ? 'same:checkIn' : 'after:checkIn'],
            'roomSelections.*.room_id' => ['required', 'integer'],
            'roomSelections.*.rate_plan_id' => ['required', 'integer'],
            'roomSelections.*.adults' => ['required', 'integer', 'min:1', 'max:255'],
            'roomSelections.*.children' => ['required', 'integer', 'min:0', 'max:255'],
        ];

        if (Validator::make([
            'stayType' => $this->stayType,
            'checkIn' => $this->checkIn,
            'checkOut' => $this->checkOut,
            'roomSelections' => $this->roomSelections,
        ], $rules)->fails()) {
            return;
        }

        $branch = $this->currentBranch($this->authorizedUser());
        $checkIn = CarbonImmutable::parse($this->checkIn)->startOfDay();
        $checkOut = CarbonImmutable::parse($this->checkOut)->startOfDay();
        $availability = app(ReservationAvailability::class);
        $bookingService = app(ReservationBookingService::class);
        $grossTotal = 0;
        $preparedRooms = [];

        try {
            foreach ($this->roomSelections as $selection) {
                $room = $branch->rooms()->findOrFail($selection['room_id']);
                $ratePlan = $branch->ratePlans()->findOrFail($selection['rate_plan_id']);
                $quote = $availability->quote(
                    $branch,
                    $room,
                    $ratePlan,
                    ReservationStayType::from($this->stayType),
                    $checkIn,
                    $checkOut,
                    (int) $selection['adults'],
                    (int) $selection['children'],
                );
                $preparedRooms[] = ['rate_plan' => $ratePlan, 'quote' => $quote];
                $grossTotal += $quote['amount'];
            }

            $promoCode = $bookingService->resolvePromoCode(
                $branch,
                $this->promoCodeId === '' ? null : (int) $this->promoCodeId,
                $preparedRooms,
                $checkIn,
                $checkOut,
                lock: false,
            );
            $total = $grossTotal - $bookingService->applyPromotion($preparedRooms, $promoCode, $grossTotal);
            $this->estimatedTotal = $total;
            if (! $this->depositManuallyEdited) {
                $this->depositRequired = MoneyAmount::fromMinorUnits(intdiv($total, 2) + $total % 2);
            }
        } catch (ValidationException $exception) {
            $this->addError('rooms', $exception->validator->errors()->first());
        }
    }

    public function save(bool $recordPayment = false): void
    {
        $user = $this->authorizedUser();
        if ($recordPayment) {
            abort_unless($user->can('billing.view') && $user->can('billing.manage'), 403);
        }
        $branch = $this->currentBranch($user);
        $checkOutRule = $this->stayType === ReservationStayType::Day->value
            ? 'same:checkIn'
            : 'after:checkIn';
        $checkInRules = ['required', 'date'];

        if ($this->reservationId === null) {
            $checkInRules[] = 'after_or_equal:today';
        }

        $validated = $this->validate([
            'guestId' => [
                'required',
                'integer',
                Rule::exists('guests', 'id')->where('organization_id', $branch->organization_id),
            ],
            'companyId' => [
                'nullable',
                'integer',
                Rule::exists('companies', 'id')->where('organization_id', $branch->organization_id),
            ],
            'promoCodeId' => [
                'nullable',
                'integer',
                Rule::exists('promo_codes', 'id')->where('branch_id', $branch->id),
            ],
            'source' => ['required', Rule::enum(ReservationSource::class)],
            'stayType' => ['required', Rule::enum(ReservationStayType::class)],
            'roomSelections' => ['required', 'array', 'min:1', 'max:10'],
            'roomSelections.*.room_id' => [
                'required',
                'integer',
                Rule::exists('rooms', 'id')
                    ->where('branch_id', $branch->id)
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
            'roomSelections.*.rate_plan_id' => [
                'required',
                'integer',
                Rule::exists('rate_plans', 'id')
                    ->where('branch_id', $branch->id)
                    ->whereNull('deleted_at'),
            ],
            'roomSelections.*.adults' => ['required', 'integer', 'min:1', 'max:255'],
            'roomSelections.*.children' => ['required', 'integer', 'min:0', 'max:255'],
            'roomSelections.*.infants' => ['required', 'integer', 'min:0', 'max:255'],
            'checkIn' => $checkInRules,
            'checkOut' => ['required', 'date', $checkOutRule],
            'depositRequired' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'specialRequests' => ['nullable', 'string', 'max:2000'],
        ]);

        $roomSelections = array_map(fn (array $selection): array => [
            'room_id' => (int) $selection['room_id'],
            'rate_plan_id' => (int) $selection['rate_plan_id'],
            'stay_type' => $validated['stayType'],
            'adults' => (int) $selection['adults'],
            'children' => (int) $selection['children'],
            'infants' => (int) $selection['infants'],
        ], $validated['roomSelections']);
        $reservationData = [
            'guest_id' => (int) $validated['guestId'],
            'company_id' => $validated['companyId'] ? (int) $validated['companyId'] : null,
            'promo_code_id' => $validated['promoCodeId'] ? (int) $validated['promoCodeId'] : null,
            'source' => $validated['source'],
            'check_in' => $validated['checkIn'],
            'check_out' => $validated['checkOut'],
            'deposit_required' => MoneyAmount::toMinorUnits($validated['depositRequired']),
            'special_requests' => $validated['specialRequests'] ?: null,
        ];
        $bookingService = app(ReservationBookingService::class);

        if ($this->reservationId === null) {
            $reservation = $bookingService->create(
                $branch,
                $reservationData + ['status' => 'pending', 'auto_calculate_deposit' => ! $this->depositManuallyEdited],
                $roomSelections,
                $user,
            );
            $message = "Reservation {$reservation->code} created.";
        } else {
            $reservation = $branch->reservations()->findOrFail($this->reservationId);
            $reservation = $bookingService->update($branch, $reservation, $reservationData, $roomSelections, $user);
            $message = "Reservation {$reservation->code} updated.";
        }

        session()->flash('status', $message);
        if ($recordPayment) {
            $folio = app(FolioService::class)->openForReservation($branch, $reservation);
            $this->redirect(route('billing.folios.show', $folio));
        } else {
            $this->redirect(route('reservations'));
        }
    }

    private function authorizedUser(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('reservations.manage'), 403);

        return $user;
    }

    private function currentBranch(User $user): Branch
    {
        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }
};
?>

<div class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $reservationId === null ? 'New reservation' : 'Edit reservation' }}</h2>
        <p class="text-sm leading-6 text-muted">Select a guest and one or more rooms. Availability is checked again when the reservation is saved.</p>
        <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('reservations.quotations') }}">Create or view quotations</a>
        @if ($folioId !== null)
            @can('billing.view')
                <a class="phase1-button phase1-button-secondary mt-2 w-fit" href="{{ route('billing.folios.show', $folioId) }}">Open folio / record payment</a>
            @endcan
        @endif
    </section>

    @if ($rooms === [] || $ratePlans === [])
        <div role="status" class="rounded-xl border border-amber-500/20 bg-amber-500/10 px-4 py-3 text-sm text-ink">
            @if ($rooms === [])
                Add an active, available room before creating a reservation.
            @else
                Create an active rate plan before creating a reservation.
            @endif
        </div>
    @else
        <form class="phase1-card flex flex-col gap-6" wire:submit="save">
            @error('reservation')
                <div role="alert" class="rounded-xl border border-danger/20 bg-danger/10 px-4 py-3 text-sm font-medium text-danger">{{ $message }}</div>
            @enderror
            <section class="flex flex-col gap-4" aria-labelledby="reservation-details-title">
                <div>
                    <h3 id="reservation-details-title" class="text-lg font-semibold text-ink">Booking details</h3>
                    <p class="text-sm text-muted">Choose an existing guest or add one, then select the stay and rooms.</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="flex flex-col gap-2">
                        <label for="reservation-guest" class="text-sm font-medium text-ink">Lead guest</label>
                        <select id="reservation-guest" class="phase1-input" wire:model="guestId" required>
                            <option value="">Choose a guest</option>
                            @foreach ($guests as $guest)
                                <option value="{{ $guest['id'] }}">{{ $guest['name'] }}</option>
                            @endforeach
                        </select>
                        @error('guestId') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label for="reservation-source" class="text-sm font-medium text-ink">Booking source</label>
                        <select id="reservation-source" class="phase1-input" wire:model="source" required>
                            @foreach ($sourceOptions as $sourceOption)
                                <option value="{{ $sourceOption['value'] }}">{{ $sourceOption['label'] }}</option>
                            @endforeach
                        </select>
                        @error('source') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                </div>
                @can('guests.manage')
                    <details class="rounded-xl border border-border bg-app p-4" @if ($errors->hasAny(['newGuestFirstName', 'newGuestLastName', 'newGuestPhone'])) open @endif>
                        <summary class="cursor-pointer font-semibold text-ink">Add a new guest</summary>
                        <p class="mt-2 text-sm text-muted">The guest profile is saved as soon as you select Add guest, even if you do not finish the booking.</p>
                        <div class="mt-3 grid gap-4 sm:grid-cols-3">
                            <label class="flex flex-col gap-2 text-sm font-medium text-ink">First name
                                <input class="phase1-input" type="text" wire:model="newGuestFirstName" autocomplete="given-name">
                                @error('newGuestFirstName') <span class="text-danger">{{ $message }}</span> @enderror
                            </label>
                            <label class="flex flex-col gap-2 text-sm font-medium text-ink">Last name
                                <input class="phase1-input" type="text" wire:model="newGuestLastName" autocomplete="family-name">
                                @error('newGuestLastName') <span class="text-danger">{{ $message }}</span> @enderror
                            </label>
                            <label class="flex flex-col gap-2 text-sm font-medium text-ink">Phone (optional)
                                <input class="phase1-input" type="tel" wire:model="newGuestPhone" autocomplete="tel">
                                @error('newGuestPhone') <span class="text-danger">{{ $message }}</span> @enderror
                            </label>
                        </div>
                        <button class="phase1-button phase1-button-secondary mt-3" type="button" wire:click="addGuest" wire:loading.attr="disabled" wire:target="addGuest">Add guest</button>
                    </details>
                @else
                    @if ($guests === [])
                        <p class="text-sm text-muted">Ask a user with guest management permission to add a guest first.</p>
                    @endif
                @endcan
                <details class="rounded-xl border border-border bg-app p-4" @if ($companyId !== '' || $promoCodeId !== '' || $errors->hasAny(['companyId', 'promoCodeId'])) open @endif>
                    <summary class="cursor-pointer font-semibold text-ink">Company or promotion (optional)</summary>
                    <div class="mt-3 grid gap-4 sm:grid-cols-2">
                        <label class="flex flex-col gap-2 text-sm font-medium text-ink" for="reservation-company">Company
                            <select id="reservation-company" class="phase1-input" wire:model="companyId">
                                <option value="">No company</option>
                                @foreach ($companies as $company)
                                    <option value="{{ $company['id'] }}">{{ $company['name'] }} · {{ ucfirst($company['type']) }}</option>
                                @endforeach
                            </select>
                            @error('companyId') <span class="text-danger">{{ $message }}</span> @enderror
                        </label>
                        <label class="flex flex-col gap-2 text-sm font-medium text-ink" for="reservation-promo">Promotion
                            <select id="reservation-promo" class="phase1-input" wire:model.live="promoCodeId">
                                <option value="">No promotion</option>
                                @foreach ($promoCodes as $promoCode)
                                    <option value="{{ $promoCode['id'] }}">{{ $promoCode['code'] }}</option>
                                @endforeach
                            </select>
                            @error('promoCodeId') <span class="text-danger">{{ $message }}</span> @enderror
                        </label>
                    </div>
                </details>
            </section>

            <section class="flex flex-col gap-4 border-t border-border pt-5" aria-labelledby="stay-details-title">
                <div>
                    <h3 id="stay-details-title" class="text-lg font-semibold text-ink">Stay and rooms</h3>
                    <p class="text-sm text-muted">Choose your dates and available rooms.</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="flex flex-col gap-2">
                        <label for="reservation-stay-type" class="text-sm font-medium text-ink">Stay type</label>
                        <select id="reservation-stay-type" class="phase1-input" wire:model.live="stayType">
                            @foreach (ReservationStayType::cases() as $stayOption)
                                <option value="{{ $stayOption->value }}">{{ ucfirst($stayOption->value) }}</option>
                            @endforeach
                        </select>
                        @error('stayType') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label for="reservation-check-in" class="text-sm font-medium text-ink">{{ $stayType === 'day' ? 'Stay date' : 'Check-in' }}</label>
                        <input id="reservation-check-in" class="phase1-input" type="date" @if ($reservationId === null) min="{{ now()->toDateString() }}" @endif wire:model.live="checkIn" required>
                        @error('checkIn') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    @if ($stayType === 'night')
                        <div class="flex flex-col gap-2">
                            <label for="reservation-check-out" class="text-sm font-medium text-ink">Check-out</label>
                            <input id="reservation-check-out" class="phase1-input" type="date" min="{{ $checkIn }}" wire:model.live="checkOut" required>
                            @error('checkOut') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                        </div>
                    @endif
                </div>

                <details wire:ignore.self class="max-w-md rounded-xl border border-border bg-app p-4">
                    <summary class="cursor-pointer font-semibold text-ink">Choose dates on calendar</summary>
                    <div class="mt-3">
                        <div class="flex items-center justify-between gap-2">
                            <button class="phase1-button phase1-button-secondary" type="button" wire:click="changeCalendarMonth(-1)" aria-label="Previous month">Previous</button>
                            <h4 class="font-semibold text-ink">{{ \Carbon\CarbonImmutable::parse($calendarMonth)->format('F Y') }}</h4>
                            <button class="phase1-button phase1-button-secondary" type="button" wire:click="changeCalendarMonth(1)" aria-label="Next month">Next</button>
                        </div>
                        <p class="mt-2 text-sm text-muted">{{ $stayType === 'day' ? 'Choose a stay date.' : ($calendarAwaitingCheckout ? 'Choose a later check-out date.' : 'Choose a check-in date, then a check-out date.') }}</p>
                        <div class="mt-3 grid gap-1 text-center text-xs text-muted" style="grid-template-columns: repeat(7, minmax(0, 1fr));" aria-hidden="true">
                            @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $weekday) <span>{{ $weekday }}</span> @endforeach
                        </div>
                        <div class="mt-1 grid gap-1" style="grid-template-columns: repeat(7, minmax(0, 1fr));" aria-label="Choose stay dates">
                            @foreach ($calendarDays as $calendarDay)
                                @php($inRange = $calendarDay['date'] >= $checkIn && $calendarDay['date'] <= $checkOut)
                                <button wire:key="calendar-{{ $calendarDay['date'] }}" type="button"
                                    @class(['rounded-lg border border-border px-1 py-2 text-sm', 'bg-brand-soft font-semibold text-ink' => $inRange, 'text-muted' => ! $calendarDay['current_month'] || $calendarDay['disabled']])
                                    wire:click="selectCalendarDate('{{ $calendarDay['date'] }}')"
                                    aria-label="{{ $calendarDay['date'] }}" aria-pressed="{{ $calendarDay['date'] === $checkIn || $calendarDay['date'] === $checkOut ? 'true' : 'false' }}"
                                    @disabled($calendarDay['disabled'])>{{ $calendarDay['day'] }}</button>
                            @endforeach
                        </div>
                    </div>
                </details>

                <details wire:ignore.self class="rounded-xl border border-border bg-app p-4">
                    <summary class="cursor-pointer font-semibold text-ink">View room availability details</summary>
                    <div aria-live="polite">
                        <p class="text-sm text-muted">Availability and guest capacity are checked again when saving.</p>
                        @if (! $availabilityKnown)
                            <p class="mt-2 text-sm text-muted">Choose valid dates within a 366-day range to preview availability.</p>
                        @else
                            <div class="mt-3 grid gap-2 sm:grid-cols-2">
                                @foreach ($rooms as $room)
                                    @if ($room['stay_types'] === 'both' || $room['stay_types'] === $stayType)
                                        @php($periods = $blockedPeriods[$room['id']] ?? [])
                                        <div wire:key="room-preview-{{ $room['id'] }}" class="rounded-lg border border-border p-3">
                                            <p class="text-sm font-semibold text-ink">{{ $room['number'] }} · {{ $room['name'] }}</p>
                                            <p class="text-xs text-muted">Maximum occupancy: {{ $room['max_occupancy'] }}</p>
                                            <p class="text-xs text-muted">Base rate: {{ $currency }} {{ MoneyAmount::fromMinorUnits($room['base_rate']) }} per stay date; actual rates may differ.</p>
                                            @if ($room['status'] !== 'available')
                                                <p class="text-sm text-danger">Room status: {{ str_replace('_', ' ', $room['status']) }}</p>
                                            @elseif ($periods === [])
                                                <p class="text-sm text-ink">Available for the selected stay</p>
                                            @else
                                                <p class="text-sm text-danger">Unavailable: {{ implode(', ', $periods) }}</p>
                                                @if (! empty($availableStayDates[$room['id']]))
                                                    <p class="text-sm text-muted">Available {{ $stayType === 'night' ? 'nights' : 'dates' }}: {{ implode(', ', array_slice($availableStayDates[$room['id']], 0, 10)) }}{{ count($availableStayDates[$room['id']]) > 10 ? '...' : '' }}</p>
                                                @endif
                                            @endif
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </div>
                </details>

                @error('rooms')
                    <p class="text-sm text-danger">{{ $message }}</p>
                @enderror

                @foreach ($roomSelections as $index => $roomSelection)
                    <article wire:key="reservation-room-selection-{{ $roomSelection['key'] }}" class="flex flex-col gap-4 rounded-xl border border-border bg-app p-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <h4 class="font-semibold text-ink">Room {{ $index + 1 }}</h4>
                            @if (count($roomSelections) > 1)
                                <button class="phase1-button phase1-button-secondary" type="button" wire:click="removeRoom({{ $index }})">Remove room</button>
                            @endif
                        </div>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="flex flex-col gap-2">
                                <label for="reservation-room-{{ $index }}" class="text-sm font-medium text-ink">Room</label>
                                <select id="reservation-room-{{ $index }}" class="phase1-input" wire:model.live="roomSelections.{{ $index }}.room_id" required>
                                    <option value="">Choose a room</option>
                                    @foreach ($rooms as $room)
                                        @if ($room['stay_types'] === 'both' || $room['stay_types'] === $stayType)
                                            <option value="{{ $room['id'] }}" @disabled($availabilityKnown && ! empty($blockedPeriods[$room['id']]) && $roomSelection['room_id'] !== (string) $room['id'])>{{ $room['number'] }} · {{ $room['name'] }}{{ $availabilityKnown && ! empty($blockedPeriods[$room['id']]) ? ' · Unavailable' : '' }}</option>
                                        @endif
                                    @endforeach
                                </select>
                                @error('roomSelections.'.$index.'.room_id') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                            </div>
                            <div class="flex flex-col gap-2">
                                @php($activeRatePlans = array_values(array_filter($ratePlans, fn (array $plan): bool => $plan['is_active'])))
                                @if (count($activeRatePlans) === 1 && $roomSelection['rate_plan_id'] === (string) $activeRatePlans[0]['id'])
                                    <span class="text-sm font-medium text-ink">Rate</span>
                                    <p class="phase1-input">{{ $activeRatePlans[0]['name'] }}</p>
                                    <p class="text-sm text-muted">The only active rate is selected automatically.</p>
                                @else
                                    <label for="reservation-rate-plan-{{ $index }}" class="text-sm font-medium text-ink">Rate</label>
                                    <select id="reservation-rate-plan-{{ $index }}" class="phase1-input" wire:model.live="roomSelections.{{ $index }}.rate_plan_id" required>
                                        <option value="">Choose a rate</option>
                                        @foreach ($ratePlans as $ratePlan)
                                            <option value="{{ $ratePlan['id'] }}">{{ $ratePlan['name'] }} · {{ $ratePlan['code'] }}</option>
                                        @endforeach
                                    </select>
                                @endif
                                @error('roomSelections.'.$index.'.rate_plan_id') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                            </div>
                            <div class="grid grid-cols-3 gap-3 sm:col-span-2">
                                <div class="flex flex-col gap-2">
                                    <label for="reservation-adults-{{ $index }}" class="text-sm font-medium text-ink">Adults</label>
                                    <input id="reservation-adults-{{ $index }}" class="phase1-input" type="number" min="1" wire:model.live.blur="roomSelections.{{ $index }}.adults" required>
                                    @error('roomSelections.'.$index.'.adults') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                                </div>
                                <div class="flex flex-col gap-2">
                                    <label for="reservation-children-{{ $index }}" class="text-sm font-medium text-ink">Children</label>
                                    <input id="reservation-children-{{ $index }}" class="phase1-input" type="number" min="0" wire:model.live.blur="roomSelections.{{ $index }}.children" required>
                                    @error('roomSelections.'.$index.'.children') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                                </div>
                                <div class="flex flex-col gap-2">
                                    <label for="reservation-infants-{{ $index }}" class="text-sm font-medium text-ink">Infants</label>
                                    <input id="reservation-infants-{{ $index }}" class="phase1-input" type="number" min="0" wire:model="roomSelections.{{ $index }}.infants" required>
                                    @error('roomSelections.'.$index.'.infants') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                                </div>
                            </div>
                        </div>
                    </article>
                @endforeach

                <button
                    class="phase1-button phase1-button-secondary w-fit"
                    type="button"
                    wire:click="addRoom"
                    @disabled(count($roomSelections) >= 10)
                >Add another room</button>
                @error('roomSelections') <p class="text-sm text-danger">{{ $message }}</p> @enderror
            </section>

            <section class="flex flex-col gap-4 border-t border-border pt-5" aria-labelledby="payment-notes-title">
                <div>
                    <h3 id="payment-notes-title" class="text-lg font-semibold text-ink">Deposit and requests</h3>
                    <p class="text-sm text-muted">Deposit required is the amount expected, not a received payment. Save the reservation to open its folio, record a down payment or full payment there, then confirm after the required amount is received.</p>
                </div>
                <div class="rounded-xl border border-border bg-app p-4" aria-live="polite">
                    @if ($estimatedTotal !== null)
                        <p class="font-semibold text-ink">Estimated room total: {{ $currency }} {{ MoneyAmount::fromMinorUnits($estimatedTotal) }}</p>
                        <p class="text-sm text-muted">The room total and availability are checked when saving. Taxes, service charges and add-ons may be added to the folio.</p>
                    @else
                        <p class="text-sm text-muted">Select dates, rooms and rates to see the estimated total.</p>
                    @endif
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="flex flex-col gap-2">
                        <label for="reservation-deposit" class="text-sm font-medium text-ink">Deposit required ({{ $currency }})</label>
                        <input id="reservation-deposit" class="phase1-input" type="number" min="0" step="0.01" wire:model="depositRequired">
                        <p class="text-sm text-muted">Defaults to 50% of the room total after discounts. You can enter a different amount.</p>
                        @error('depositRequired') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2 sm:col-span-2">
                        <label for="reservation-requests" class="text-sm font-medium text-ink">Special requests</label>
                        <textarea id="reservation-requests" class="phase1-input min-h-20" wire:model="specialRequests" maxlength="2000"></textarea>
                        @error('specialRequests') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                </div>
            </section>

            <div class="flex flex-wrap justify-end gap-3 border-t border-border pt-4">
                <a class="phase1-button phase1-button-secondary" href="{{ route('reservations') }}">Cancel</a>
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled">{{ $reservationId === null ? 'Create reservation' : 'Save changes' }}</button>
                @if ($reservationId === null)
                    @can('billing.view')
                        @can('billing.manage')
                            <button class="phase1-button phase1-button-secondary" type="button" wire:click="save(true)" wire:loading.attr="disabled">Create and record payment</button>
                        @endcan
                    @endcan
                @endif
            </div>
        </form>
    @endif
</div>
