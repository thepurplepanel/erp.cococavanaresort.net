<?php

use App\Enums\ReservationSource;
use App\Enums\ReservationStayType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Guest;
use App\Models\PromoCode;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\User;
use App\Services\ReservationBookingService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('New reservation')] class extends Component
{
    public string $guestId = '';

    public string $companyId = '';

    public string $promoCodeId = '';

    public string $source = 'walk_in';

    public string $stayType = 'night';

    public string $roomId = '';

    public string $ratePlanId = '';

    public string $checkIn = '';

    public string $checkOut = '';

    public int $adults = 1;

    public int $children = 0;

    public int $infants = 0;

    public int $depositRequired = 0;

    public string $specialRequests = '';

    public string $currency = 'PHP';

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

    public function mount(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $this->currency = $branch->currency;
        $this->checkIn = now()->toDateString();
        $this->checkOut = now()->addDay()->toDateString();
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
            ->where('status', 'available')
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
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(fn (RatePlan $ratePlan): array => [
                'id' => $ratePlan->id,
                'name' => $ratePlan->name,
                'code' => $ratePlan->code,
            ])
            ->all();
        $this->promoCodes = $branch->promoCodes()
            ->where('is_active', true)
            ->where(function ($query): void {
                $query->whereNull('valid_to')->orWhereDate('valid_to', '>=', now()->toDateString());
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

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $checkOutRule = $this->stayType === ReservationStayType::Day->value
            ? 'same:checkIn'
            : 'after:checkIn';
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
            'roomId' => [
                'required',
                'integer',
                Rule::exists('rooms', 'id')
                    ->where('branch_id', $branch->id)
                    ->where('is_active', true)
                    ->where('status', 'available')
                    ->whereNull('deleted_at'),
            ],
            'ratePlanId' => [
                'required',
                'integer',
                Rule::exists('rate_plans', 'id')
                    ->where('branch_id', $branch->id)
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
            'checkIn' => ['required', 'date', 'after_or_equal:today'],
            'checkOut' => ['required', 'date', $checkOutRule],
            'adults' => ['required', 'integer', 'min:1', 'max:255'],
            'children' => ['required', 'integer', 'min:0', 'max:255'],
            'infants' => ['required', 'integer', 'min:0', 'max:255'],
            'depositRequired' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'specialRequests' => ['nullable', 'string', 'max:2000'],
        ]);

        $reservation = app(ReservationBookingService::class)->create(
            $branch,
            [
                'guest_id' => (int) $validated['guestId'],
                'company_id' => $validated['companyId'] ? (int) $validated['companyId'] : null,
                'promo_code_id' => $validated['promoCodeId'] ? (int) $validated['promoCodeId'] : null,
                'source' => $validated['source'],
                'status' => 'pending',
                'check_in' => $validated['checkIn'],
                'check_out' => $validated['checkOut'],
                'deposit_required' => (int) $validated['depositRequired'],
                'special_requests' => $validated['specialRequests'] ?: null,
            ],
            [[
                'room_id' => (int) $validated['roomId'],
                'rate_plan_id' => (int) $validated['ratePlanId'],
                'stay_type' => $validated['stayType'],
                'adults' => (int) $validated['adults'],
                'children' => (int) $validated['children'],
                'infants' => (int) $validated['infants'],
            ]],
            $user,
        );

        session()->flash('status', "Reservation {$reservation->code} created.");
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
        <h2 class="text-2xl font-semibold tracking-tight text-ink">New reservation</h2>
        <p class="text-sm leading-6 text-muted">Select a guest, room, and rate plan. Availability is checked again when the reservation is saved.</p>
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
            <section class="flex flex-col gap-4" aria-labelledby="reservation-details-title">
                <div>
                    <h3 id="reservation-details-title" class="text-lg font-semibold text-ink">Booking details</h3>
                    <p class="text-sm text-muted">All monetary values are stored in the branch currency’s minor units ({{ $currency }}).</p>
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
                    <h3 id="stay-details-title" class="text-lg font-semibold text-ink">Stay and room</h3>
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
                        <label for="reservation-room" class="text-sm font-medium text-ink">Room</label>
                        <select id="reservation-room" class="phase1-input" wire:model="roomId" required>
                            <option value="">Choose a room</option>
                            @foreach ($rooms as $room)
                                @if ($room['stay_types'] === 'both' || $room['stay_types'] === $stayType)
                                    <option value="{{ $room['id'] }}">{{ $room['number'] }} · {{ $room['name'] }}</option>
                                @endif
                            @endforeach
                        </select>
                        @error('roomId') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label for="reservation-rate-plan" class="text-sm font-medium text-ink">Rate plan</label>
                        <select id="reservation-rate-plan" class="phase1-input" wire:model="ratePlanId" required>
                            <option value="">Choose a rate plan</option>
                            @foreach ($ratePlans as $ratePlan)
                                <option value="{{ $ratePlan['id'] }}">{{ $ratePlan['name'] }} · {{ $ratePlan['code'] }}</option>
                            @endforeach
                        </select>
                        @error('ratePlanId') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label for="reservation-check-in" class="text-sm font-medium text-ink">{{ $stayType === 'day' ? 'Stay date' : 'Check-in' }}</label>
                        <input id="reservation-check-in" class="phase1-input" type="date" min="{{ now()->toDateString() }}" wire:model.live="checkIn" required>
                        @error('checkIn') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    @if ($stayType === 'night')
                        <div class="flex flex-col gap-2">
                            <label for="reservation-check-out" class="text-sm font-medium text-ink">Check-out</label>
                            <input id="reservation-check-out" class="phase1-input" type="date" min="{{ $checkIn }}" wire:model="checkOut" required>
                            @error('checkOut') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                        </div>
                    @endif
                    <div class="grid grid-cols-3 gap-3 sm:col-span-2">
                        <div class="flex flex-col gap-2">
                            <label for="reservation-adults" class="text-sm font-medium text-ink">Adults</label>
                            <input id="reservation-adults" class="phase1-input" type="number" min="1" wire:model="adults" required>
                        </div>
                        <div class="flex flex-col gap-2">
                            <label for="reservation-children" class="text-sm font-medium text-ink">Children</label>
                            <input id="reservation-children" class="phase1-input" type="number" min="0" wire:model="children" required>
                        </div>
                        <div class="flex flex-col gap-2">
                            <label for="reservation-infants" class="text-sm font-medium text-ink">Infants</label>
                            <input id="reservation-infants" class="phase1-input" type="number" min="0" wire:model="infants" required>
                        </div>
                    </div>
                    @error('rooms') <p class="text-sm text-danger sm:col-span-2">{{ $message }}</p> @enderror
                </div>
            </section>

            <section class="flex flex-col gap-4 border-t border-border pt-5" aria-labelledby="payment-notes-title">
                <div>
                    <h3 id="payment-notes-title" class="text-lg font-semibold text-ink">Deposit and requests</h3>
                    <p class="text-sm text-muted">Final pricing is calculated from the selected rate and any applicable extra-guest fees.</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="flex flex-col gap-2">
                        <label for="reservation-deposit" class="text-sm font-medium text-ink">Deposit required (minor units)</label>
                        <input id="reservation-deposit" class="phase1-input" type="number" min="0" wire:model="depositRequired">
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
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled">Create reservation</button>
            </div>
        </form>
    @endif
</div>
