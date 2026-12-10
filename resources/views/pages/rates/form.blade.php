<?php

use App\Models\Branch;
use App\Models\Rate;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Services\MoneyAmount;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public ?int $rateId = null;

    public string $currency = 'PHP';

    public string $rateRoomId = '';

    public string $rateRoomTypeId = '';

    public string $ratePlanId = '';

    public string $rateStayType = 'night';

    public string $rateStartDate = '';

    public string $rateEndDate = '';

    /**
     * @var array<int, int>
     */
    public array $rateDays = [1, 2, 3, 4, 5, 6, 7];

    public string $ratePrice = '0.00';

    /**
     * @var array<int, array{id: int, name: string}>
     */
    public array $roomTypes = [];

    /**
     * @var array<int, array{id: int, name: string, number: string, stay_types: string}>
     */
    public array $rooms = [];

    /**
     * @var array<int, array{id: int, name: string, code: string}>
     */
    public array $ratePlans = [];

    public function mount(?Rate $rate = null): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $today = now()->toDateString();
        $nextMonth = now()->addMonth()->toDateString();
        $this->currency = $branch->currency;
        $this->rateStartDate = $today;
        $this->rateEndDate = $nextMonth;
        $this->roomTypes = $branch->roomTypes()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (RoomType $roomType): array => ['id' => $roomType->id, 'name' => $roomType->name])
            ->all();
        $this->rooms = $branch->rooms()
            ->where('is_active', true)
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

        if ($rate === null) {
            return;
        }

        $rate = $branch->rates()->whereKey($rate->getKey())->firstOrFail();
        $this->rateId = $rate->id;
        $this->rateRoomId = (string) ($rate->room_id ?? '');
        $this->rateRoomTypeId = (string) ($rate->room_type_id ?? '');
        $this->ratePlanId = (string) $rate->rate_plan_id;
        $this->rateStayType = $rate->stay_type;
        $this->rateStartDate = $rate->start_date->toDateString();
        $this->rateEndDate = $rate->end_date->toDateString();
        $this->rateDays = collect(range(1, 7))
            ->filter(fn (int $day): bool => ($rate->days_of_week & (1 << ($day - 1))) !== 0)
            ->values()
            ->all();
        $this->ratePrice = MoneyAmount::fromMinorUnits($rate->price);
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $rate = $this->rateId === null
            ? null
            : $branch->rates()->whereKey($this->rateId)->firstOrFail();
        $validated = $this->validate([
            'rateRoomId' => [
                'nullable',
                'integer',
                Rule::exists('rooms', 'id')->where('branch_id', $branch->id)->where('is_active', true)->whereNull('deleted_at'),
            ],
            'rateRoomTypeId' => [
                'nullable',
                'integer',
                Rule::exists('room_types', 'id')->where('branch_id', $branch->id)->where('is_active', true)->whereNull('deleted_at'),
            ],
            'ratePlanId' => [
                'required',
                'integer',
                Rule::exists('rate_plans', 'id')->where('branch_id', $branch->id)->where('is_active', true)->whereNull('deleted_at'),
            ],
            'rateStayType' => ['required', Rule::in(['night', 'day'])],
            'rateStartDate' => ['required', 'date'],
            'rateEndDate' => ['required', 'date', 'after_or_equal:rateStartDate'],
            'rateDays' => ['required', 'array', 'min:1'],
            'rateDays.*' => ['required', 'integer', 'distinct', Rule::in([1, 2, 3, 4, 5, 6, 7])],
            'ratePrice' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
        ]);

        if ((bool) $validated['rateRoomId'] === (bool) $validated['rateRoomTypeId']) {
            $this->addError('rateRoomTypeId', 'Choose either one room or one room category.');

            return;
        }

        if ($validated['rateRoomId']) {
            $room = $branch->rooms()->whereKey($validated['rateRoomId'])->firstOrFail();

            if ($room->stay_types !== 'both' && $room->stay_types !== $validated['rateStayType']) {
                $this->addError('rateStayType', 'This room does not support the selected stay type.');

                return;
            }
        }

        $attributes = [
            'room_id' => $validated['rateRoomId'] ?: null,
            'room_type_id' => $validated['rateRoomTypeId'] ?: null,
            'rate_plan_id' => $validated['ratePlanId'],
            'stay_type' => $validated['rateStayType'],
            'start_date' => $validated['rateStartDate'],
            'end_date' => $validated['rateEndDate'],
            'days_of_week' => collect($validated['rateDays'])->sum(fn (int $day): int => 1 << ($day - 1)),
            'price' => MoneyAmount::toMinorUnits($validated['ratePrice']),
        ];

        if ($rate === null) {
            $branch->rates()->create($attributes);
        } else {
            $rate->update($attributes);
        }

        session()->flash('status', $rate === null ? 'Seasonal rate created.' : 'Seasonal rate updated.');
        $this->redirect(route('rates.seasonal-rates'));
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
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $rateId ? 'Edit seasonal rate' : 'Add seasonal rate' }}</h2>
        <p class="text-sm leading-6 text-muted">Set pricing for one room or one room category. Weekdays use ISO numbering (Monday 1 through Sunday 7).</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="flex flex-col gap-5">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="rate-room">Room (optional)</label>
                    <select id="rate-room" class="phase1-input" wire:model="rateRoomId">
                        <option value="">Select a room category below</option>
                        @foreach ($rooms as $room)
                            <option value="{{ $room['id'] }}">{{ $room['number'] }} · {{ $room['name'] }}</option>
                        @endforeach
                    </select>
                    @error('rateRoomId') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="rate-room-type">Room category (optional)</label>
                    <select id="rate-room-type" class="phase1-input" wire:model="rateRoomTypeId">
                        <option value="">Select a room above</option>
                        @foreach ($roomTypes as $roomType)
                            <option value="{{ $roomType['id'] }}">{{ $roomType['name'] }}</option>
                        @endforeach
                    </select>
                    @error('rateRoomTypeId') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="rate-plan">Rate plan</label>
                    <select id="rate-plan" class="phase1-input" wire:model="ratePlanId" required>
                        <option value="">Choose a plan</option>
                        @foreach ($ratePlans as $ratePlan)
                            <option value="{{ $ratePlan['id'] }}">{{ $ratePlan['name'] }} · {{ $ratePlan['code'] }}</option>
                        @endforeach
                    </select>
                    @error('ratePlanId') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="rate-stay-type">Stay type</label>
                    <select id="rate-stay-type" class="phase1-input" wire:model="rateStayType">
                        <option value="night">Night</option>
                        <option value="day">Day</option>
                    </select>
                    @error('rateStayType') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="rate-start-date">Start date</label>
                    <input id="rate-start-date" class="phase1-input" type="date" wire:model="rateStartDate" required>
                    @error('rateStartDate') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="rate-end-date">End date</label>
                    <input id="rate-end-date" class="phase1-input" type="date" wire:model="rateEndDate" required>
                    @error('rateEndDate') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="rate-price">Price ({{ $currency }})</label>
                    <input id="rate-price" class="phase1-input" type="number" min="0" step="0.01" wire:model="ratePrice" required>
                    @error('ratePrice') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
            </div>
            <fieldset class="flex flex-col gap-3">
                <legend class="phase1-label">Days of week</legend>
                <div class="flex flex-wrap gap-3">
                    @foreach ([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'] as $day => $label)
                        <label wire:key="rate-day-{{ $day }}" class="flex items-center gap-2 rounded-lg border border-border px-3 py-2 text-sm text-ink">
                            <input type="checkbox" value="{{ $day }}" wire:model="rateDays">
                            {{ $label }}
                        </label>
                    @endforeach
                </div>
                @error('rateDays') <p class="phase1-error">{{ $message }}</p> @enderror
                @error('rateDays.*') <p class="phase1-error">{{ $message }}</p> @enderror
            </fieldset>
            <div class="flex flex-wrap gap-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $rateId ? 'Save seasonal rate' : 'Add seasonal rate' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('rates.seasonal-rates') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>
