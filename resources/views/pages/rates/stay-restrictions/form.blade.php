<?php

use App\Models\Branch;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public ?int $restrictionId = null;

    public string $restrictionRoomId = '';

    public string $restrictionRoomTypeId = '';

    public string $restrictionRatePlanId = '';

    public string $restrictionStayType = 'night';

    public string $restrictionStartDate = '';

    public string $restrictionEndDate = '';

    public string $minStay = '';

    public string $maxStay = '';

    public bool $closed = false;

    public bool $closedToArrival = false;

    public bool $closedToDeparture = false;

    /**
     * @var array<int, array{id: int, name: string}>
     */
    public array $roomTypes = [];

    /**
     * @var array<int, array{id: int, name: string, number: string, stay_types: string}>
     */
    public array $rooms = [];

    /**
     * @var array<int, array{id: int, name: string}>
     */
    public array $ratePlans = [];

    public function mount(?RateRestriction $rateRestriction = null): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $this->restrictionStartDate = now()->toDateString();
        $this->restrictionEndDate = now()->addMonth()->toDateString();
        $this->roomTypes = $branch->roomTypes()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (RoomType $roomType): array => ['id' => $roomType->id, 'name' => $roomType->name])
            ->all();
        $this->rooms = $branch->rooms()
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
            ->get(['id', 'name'])
            ->map(fn (RatePlan $ratePlan): array => ['id' => $ratePlan->id, 'name' => $ratePlan->name])
            ->all();

        if ($rateRestriction === null) {
            return;
        }

        $restriction = $branch->rateRestrictions()->whereKey($rateRestriction->getKey())->firstOrFail();
        $this->restrictionId = $restriction->id;
        $this->restrictionRoomId = (string) ($restriction->room_id ?? '');
        $this->restrictionRoomTypeId = (string) ($restriction->room_type_id ?? '');
        $this->restrictionRatePlanId = (string) ($restriction->rate_plan_id ?? '');
        $this->restrictionStayType = $restriction->stay_type;
        $this->restrictionStartDate = $restriction->start_date->toDateString();
        $this->restrictionEndDate = $restriction->end_date->toDateString();
        $this->minStay = (string) ($restriction->min_stay ?? '');
        $this->maxStay = (string) ($restriction->max_stay ?? '');
        $this->closed = $restriction->closed;
        $this->closedToArrival = $restriction->closed_to_arrival;
        $this->closedToDeparture = $restriction->closed_to_departure;
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $restriction = $this->restrictionId === null
            ? null
            : $branch->rateRestrictions()->whereKey($this->restrictionId)->firstOrFail();
        $validated = $this->validate([
            'restrictionRoomId' => [
                'nullable',
                'integer',
                Rule::exists('rooms', 'id')->where('branch_id', $branch->id)->whereNull('deleted_at'),
            ],
            'restrictionRoomTypeId' => [
                'nullable',
                'integer',
                Rule::exists('room_types', 'id')->where('branch_id', $branch->id)->whereNull('deleted_at'),
            ],
            'restrictionRatePlanId' => [
                'nullable',
                'integer',
                Rule::exists('rate_plans', 'id')->where('branch_id', $branch->id)->whereNull('deleted_at'),
            ],
            'restrictionStayType' => ['required', Rule::in(['night', 'day'])],
            'restrictionStartDate' => ['required', 'date'],
            'restrictionEndDate' => ['required', 'date', 'after_or_equal:restrictionStartDate'],
            'minStay' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'maxStay' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'closed' => ['required', 'boolean'],
            'closedToArrival' => ['required', 'boolean'],
            'closedToDeparture' => ['required', 'boolean'],
        ]);

        if ((bool) $validated['restrictionRoomId'] === (bool) $validated['restrictionRoomTypeId']) {
            $this->addError('restrictionRoomTypeId', 'Choose either one room or one room category.');

            return;
        }

        if ($validated['minStay'] && $validated['maxStay'] && $validated['maxStay'] < $validated['minStay']) {
            $this->addError('maxStay', 'Maximum stay must be greater than or equal to minimum stay.');

            return;
        }

        if ($validated['restrictionRoomId']) {
            $room = $branch->rooms()->whereKey($validated['restrictionRoomId'])->firstOrFail();

            if ($room->stay_types !== 'both' && $room->stay_types !== $validated['restrictionStayType']) {
                $this->addError('restrictionStayType', 'This room does not support the selected stay type.');

                return;
            }
        }

        $attributes = [
            'room_id' => $validated['restrictionRoomId'] ?: null,
            'room_type_id' => $validated['restrictionRoomTypeId'] ?: null,
            'rate_plan_id' => $validated['restrictionRatePlanId'] ?: null,
            'stay_type' => $validated['restrictionStayType'],
            'start_date' => $validated['restrictionStartDate'],
            'end_date' => $validated['restrictionEndDate'],
            'min_stay' => $validated['minStay'] ?: null,
            'max_stay' => $validated['maxStay'] ?: null,
            'closed' => $validated['closed'],
            'closed_to_arrival' => $validated['closedToArrival'],
            'closed_to_departure' => $validated['closedToDeparture'],
        ];

        if ($restriction === null) {
            $branch->rateRestrictions()->create($attributes);
        } else {
            $restriction->update($attributes);
        }

        session()->flash('status', $restriction === null ? 'Rate restriction created.' : 'Rate restriction updated.');
        $this->redirect(route('rates.stay-restrictions'));
    }

    private function authorizedUser(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rates.manage'), 403);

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

<div class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $restrictionId ? 'Edit stay restriction' : 'Add stay restriction' }}</h2>
        <p class="text-sm leading-6 text-muted">Apply a restriction to exactly one room or room category, with an optional rate plan.</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="flex flex-col gap-5">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="restriction-room">Room (optional)</label>
                    <select id="restriction-room" class="phase1-input" wire:model="restrictionRoomId">
                        <option value="">Select a room category below</option>
                        @foreach ($rooms as $room)
                            <option value="{{ $room['id'] }}">{{ $room['number'] }} · {{ $room['name'] }}</option>
                        @endforeach
                    </select>
                    @error('restrictionRoomId') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="restriction-room-type">Room category (optional)</label>
                    <select id="restriction-room-type" class="phase1-input" wire:model="restrictionRoomTypeId">
                        <option value="">Select a room above</option>
                        @foreach ($roomTypes as $roomType)
                            <option value="{{ $roomType['id'] }}">{{ $roomType['name'] }}</option>
                        @endforeach
                    </select>
                    @error('restrictionRoomTypeId') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="restriction-plan">Rate plan (optional)</label>
                    <select id="restriction-plan" class="phase1-input" wire:model="restrictionRatePlanId">
                        <option value="">All rate plans</option>
                        @foreach ($ratePlans as $ratePlan)
                            <option value="{{ $ratePlan['id'] }}">{{ $ratePlan['name'] }}</option>
                        @endforeach
                    </select>
                    @error('restrictionRatePlanId') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="restriction-stay-type">Stay type</label>
                    <select id="restriction-stay-type" class="phase1-input" wire:model="restrictionStayType">
                        <option value="night">Night</option>
                        <option value="day">Day</option>
                    </select>
                    @error('restrictionStayType') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="restriction-start-date">Start date</label>
                    <input id="restriction-start-date" class="phase1-input" type="date" wire:model="restrictionStartDate" required>
                    @error('restrictionStartDate') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="restriction-end-date">End date</label>
                    <input id="restriction-end-date" class="phase1-input" type="date" wire:model="restrictionEndDate" required>
                    @error('restrictionEndDate') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="min-stay">Minimum stay</label>
                    <input id="min-stay" class="phase1-input" type="number" min="1" wire:model="minStay">
                    @error('minStay') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="max-stay">Maximum stay</label>
                    <input id="max-stay" class="phase1-input" type="number" min="1" wire:model="maxStay">
                    @error('maxStay') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
            </div>
            <div class="flex flex-wrap gap-4">
                <label class="flex items-center gap-2 text-sm text-ink"><input type="checkbox" wire:model="closed"> Closed</label>
                <label class="flex items-center gap-2 text-sm text-ink"><input type="checkbox" wire:model="closedToArrival"> Closed to arrival</label>
                <label class="flex items-center gap-2 text-sm text-ink"><input type="checkbox" wire:model="closedToDeparture"> Closed to departure</label>
            </div>
            <div class="flex flex-wrap gap-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $restrictionId ? 'Save restriction' : 'Add restriction' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('rates.stay-restrictions') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>
