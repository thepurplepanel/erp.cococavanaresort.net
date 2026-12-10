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
use App\Services\MoneyAmount;
use App\Services\ReservationBookingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('New reservation')] class extends Component
{
    public ?int $reservationId = null;

    public ?int $folioId = null;

    public string $guestId = '';

    public string $companyId = '';

    public string $promoCodeId = '';

    public string $source = 'walk_in';

    public string $stayType = 'night';

    public string $checkIn = '';

    public string $checkOut = '';

    public string $depositRequired = '0.00';

    public string $specialRequests = '';

    public string $currency = 'PHP';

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
     * @var array<int, array{id: int, name: string, number: string, stay_types: string}>
     */
    public array $rooms = [];

    /**
     * @var array<int, array{id: int, name: string, code: string}>
     */
    public array $ratePlans = [];

    /**
     * @var array<int, array{id: int, code: string, rate_plan_id: int}>
     */
    public array $promoCodes = [];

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
            ->get(['id', 'name', 'number', 'stay_types'])
            ->map(fn (Room $room): array => [
                'id' => $room->id,
                'name' => $room->name,
                'number' => $room->number,
                'stay_types' => $room->stay_types,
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
            ->get(['id', 'name', 'code'])
            ->map(fn (RatePlan $ratePlan): array => [
                'id' => $ratePlan->id,
                'name' => $ratePlan->name,
                'code' => $ratePlan->code,
            ])
            ->all();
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
    }

    public function updatedStayType(): void
    {
        if ($this->stayType === ReservationStayType::Day->value) {
            $this->checkOut = $this->checkIn;

            return;
        }

        if ($this->checkOut <= $this->checkIn) {
            $this->checkOut = CarbonImmutable::parse($this->checkIn)->addDay()->toDateString();
        }
    }

    public function updatedCheckIn(): void
    {
        if ($this->stayType === ReservationStayType::Day->value) {
            $this->checkOut = $this->checkIn;
        } elseif ($this->checkOut <= $this->checkIn) {
            $this->checkOut = CarbonImmutable::parse($this->checkIn)->addDay()->toDateString();
        }
    }

    public function addRoom(): void
    {
        if (count($this->roomSelections) >= 10) {
            return;
        }

        $this->roomSelections[] = [
            'key' => (string) Str::uuid(),
            'room_id' => '',
            'rate_plan_id' => '',
            'adults' => 1,
            'children' => 0,
            'infants' => 0,
        ];
    }

    public function removeRoom(int $index): void
    {
        if (count($this->roomSelections) <= 1 || ! array_key_exists($index, $this->roomSelections)) {
            return;
        }

        unset($this->roomSelections[$index]);
        $this->roomSelections = array_values($this->roomSelections);
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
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
                $reservationData + ['status' => 'pending'],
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
        $this->redirect(route('reservations'));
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
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 3 · RESERVATIONS</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $reservationId === null ? 'New reservation' : 'Edit reservation' }}</h2>
        <p class="text-sm leading-6 text-muted">Select a guest and one or more rooms. Availability is checked again when the reservation is saved.</p>
        @if ($folioId !== null)
            @can('billing.view')
                <a class="phase1-button phase1-button-secondary mt-2 w-fit" href="{{ route('billing.folios.show', $folioId) }}">Open folio / record payment</a>
            @endcan
        @endif
    </section>

    @if ($guests === [] || $rooms === [] || $ratePlans === [])
        <div role="status" class="rounded-xl border border-amber-500/20 bg-amber-500/10 px-4 py-3 text-sm text-ink">
            @if ($guests === [])
                Add a guest profile before creating a reservation.
                @can('guests.manage')
                    <a class="font-semibold text-brand underline" href="{{ route('guests.create') }}">Add guest</a>
                @endif
            @elseif ($rooms === [])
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
                    <p class="text-sm text-muted">Enter monetary values in the branch currency ({{ $currency }}).</p>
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
                        <label for="reservation-company" class="text-sm font-medium text-ink">Company (optional)</label>
                        <select id="reservation-company" class="phase1-input" wire:model="companyId">
                            <option value="">No company</option>
                            @foreach ($companies as $company)
                                <option value="{{ $company['id'] }}">{{ $company['name'] }} · {{ ucfirst($company['type']) }}</option>
                            @endforeach
                        </select>
                        @error('companyId') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label for="reservation-source" class="text-sm font-medium text-ink">Booking source</label>
                        <select id="reservation-source" class="phase1-input" wire:model="source" required>
                            @foreach (ReservationSource::cases() as $sourceOption)
                                <option value="{{ $sourceOption->value }}">{{ str_replace('_', ' ', ucfirst($sourceOption->value)) }}</option>
                            @endforeach
                        </select>
                        @error('source') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label for="reservation-promo" class="text-sm font-medium text-ink">Promotion (optional)</label>
                        <select id="reservation-promo" class="phase1-input" wire:model="promoCodeId">
                            <option value="">No promotion</option>
                            @foreach ($promoCodes as $promoCode)
                                <option value="{{ $promoCode['id'] }}">{{ $promoCode['code'] }}</option>
                            @endforeach
                        </select>
                        @error('promoCodeId') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                </div>
            </section>

            <section class="flex flex-col gap-4 border-t border-border pt-5" aria-labelledby="stay-details-title">
                <div>
                    <h3 id="stay-details-title" class="text-lg font-semibold text-ink">Stay and rooms</h3>
                    <p class="text-sm text-muted">Night stays reserve PM on arrival and AM on departure; day stays reserve both periods on one date.</p>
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
                            <input id="reservation-check-out" class="phase1-input" type="date" min="{{ $checkIn }}" wire:model="checkOut" required>
                            @error('checkOut') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                        </div>
                    @endif
                </div>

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
                                <select id="reservation-room-{{ $index }}" class="phase1-input" wire:model="roomSelections.{{ $index }}.room_id" required>
                                    <option value="">Choose a room</option>
                                    @foreach ($rooms as $room)
                                        @if ($room['stay_types'] === 'both' || $room['stay_types'] === $stayType)
                                            <option value="{{ $room['id'] }}">{{ $room['number'] }} · {{ $room['name'] }}</option>
                                        @endif
                                    @endforeach
                                </select>
                                @error('roomSelections.'.$index.'.room_id') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                            </div>
                            <div class="flex flex-col gap-2">
                                <label for="reservation-rate-plan-{{ $index }}" class="text-sm font-medium text-ink">Rate plan</label>
                                <select id="reservation-rate-plan-{{ $index }}" class="phase1-input" wire:model="roomSelections.{{ $index }}.rate_plan_id" required>
                                    <option value="">Choose a rate plan</option>
                                    @foreach ($ratePlans as $ratePlan)
                                        <option value="{{ $ratePlan['id'] }}">{{ $ratePlan['name'] }} · {{ $ratePlan['code'] }}</option>
                                    @endforeach
                                </select>
                                @error('roomSelections.'.$index.'.rate_plan_id') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                            </div>
                            <div class="grid grid-cols-3 gap-3 sm:col-span-2">
                                <div class="flex flex-col gap-2">
                                    <label for="reservation-adults-{{ $index }}" class="text-sm font-medium text-ink">Adults</label>
                                    <input id="reservation-adults-{{ $index }}" class="phase1-input" type="number" min="1" wire:model="roomSelections.{{ $index }}.adults" required>
                                    @error('roomSelections.'.$index.'.adults') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                                </div>
                                <div class="flex flex-col gap-2">
                                    <label for="reservation-children-{{ $index }}" class="text-sm font-medium text-ink">Children</label>
                                    <input id="reservation-children-{{ $index }}" class="phase1-input" type="number" min="0" wire:model="roomSelections.{{ $index }}.children" required>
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
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="flex flex-col gap-2">
                        <label for="reservation-deposit" class="text-sm font-medium text-ink">Deposit required ({{ $currency }})</label>
                        <input id="reservation-deposit" class="phase1-input" type="number" min="0" step="0.01" wire:model="depositRequired">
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
            </div>
        </form>
    @endif
</div>
