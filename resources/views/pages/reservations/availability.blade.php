<?php

use App\Models\Branch;
use App\Models\RoomBlock;
use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Room availability')] class extends Component
{
    public string $date = '';

    /**
     * @var array<int, array{
     *     id: int,
     *     number: string,
     *     name: string,
     *     room_status: string,
     *     active: bool,
     *     am: array{status: string, label: ?string, manual: bool},
     *     pm: array{status: string, label: ?string, manual: bool}
     * }>
     */
    public array $availability = [];

    public function mount(): void
    {
        $this->date = now()->toDateString();
        $this->loadAvailability();
    }

    public function updatedDate(): void
    {
        $this->loadAvailability();
    }

    public function toggleManualBlock(int $roomId, string $period): void
    {
        $user = $this->authorizedUser('reservations.manage');
        $branch = $this->currentBranch($user);
        $validated = validator(
            ['date' => $this->date, 'period' => $period],
            [
                'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                'period' => ['required', Rule::in(['am', 'pm'])],
            ],
        )->validate();
        $room = $branch->rooms()->whereKey($roomId)->firstOrFail();
        $block = $branch->roomBlocks()
            ->where('room_id', $room->getKey())
            ->whereDate('block_date', $validated['date'])
            ->where('period', $validated['period'])
            ->first();

        if ($block?->reservation_room_id !== null) {
            $this->addError('availability', 'This period is reserved and cannot be manually changed.');

            return;
        }

        if ($block !== null) {
            $block->delete();
            session()->flash('status', 'Manual room block removed.');
        } else {
            $branch->roomBlocks()->create([
                'room_id' => $room->getKey(),
                'block_date' => $validated['date'],
                'period' => $validated['period'],
            ]);
            session()->flash('status', 'Room period blocked.');
        }

        $this->loadAvailability();
    }

    private function loadAvailability(): void
    {
        $user = $this->authorizedUser('reservations.view');
        $branch = $this->currentBranch($user);
        $validated = validator(
            ['date' => $this->date],
            ['date' => ['required', 'date_format:Y-m-d']],
        )->validate();

        $blocks = $branch->roomBlocks()
            ->with('reservationRoom.reservation:id,code')
            ->whereDate('block_date', $validated['date'])
            ->get(['id', 'room_id', 'period', 'reservation_room_id'])
            ->keyBy(fn (RoomBlock $block): string => $block->room_id.'-'.$block->period->value);

        $this->availability = $branch->rooms()
            ->orderBy('number')
            ->limit(200)
            ->get(['id', 'name', 'number', 'status', 'is_active'])
            ->map(function ($room) use ($blocks): array {
                $periods = [];

                foreach (['am', 'pm'] as $period) {
                    $block = $blocks->get($room->id.'-'.$period);
                    $periods[$period] = [
                        'status' => $block !== null
                            ? ($block->reservation_room_id === null ? 'blocked' : 'reserved')
                            : ($room->is_active ? $room->status : 'inactive'),
                        'label' => $block?->reservationRoom?->reservation?->code,
                        'manual' => $block !== null && $block->reservation_room_id === null,
                    ];
                }

                return [
                    'id' => $room->id,
                    'number' => $room->number,
                    'name' => $room->name,
                    'room_status' => $room->status,
                    'active' => $room->is_active,
                    'am' => $periods['am'],
                    'pm' => $periods['pm'],
                ];
            })
            ->all();
    }

    private function authorizedUser(string $permission): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can($permission), 403);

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

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Room availability</h2>
            <p class="text-sm leading-6 text-muted">Check AM and PM periods, and manage manual availability blocks for the active branch.</p>
        </div>
        <div class="flex flex-col gap-2">
            <label for="availability-date" class="text-sm font-medium text-ink">Date</label>
            <input id="availability-date" class="phase1-input" type="date" wire:model.live="date">
        </div>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif
    @error('availability')
        <div role="alert" class="rounded-xl border border-danger/20 bg-danger/10 px-4 py-3 text-sm font-medium text-danger">{{ $message }}</div>
    @enderror

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="availability-list-title">
        <div>
            <h3 id="availability-list-title" class="text-lg font-semibold text-ink">Periods for {{ $date }}</h3>
            <p class="text-sm text-muted">Reserved periods cannot be changed here. Manual blocks may be toggled by users with reservation management access.</p>
        </div>

        <div class="flex flex-wrap gap-3 text-xs font-semibold" aria-label="Availability color legend">
            <span class="text-brand">Available</span>
            <span class="text-blue-500" style="color: light-dark(#1d4ed8, #93c5fd)">Reserved</span>
            <span class="text-danger">Blocked</span>
            <span class="text-day">Out of order</span>
            <span class="text-muted">Inactive</span>
        </div>

        <div class="flex flex-col gap-3">
            @forelse ($availability as $room)
                <article wire:key="availability-room-{{ $room['id'] }}" class="rounded-xl border border-border bg-app p-4">
                    <div class="mb-4 flex flex-wrap items-baseline justify-between gap-2">
                        <h4 class="font-semibold text-ink">Room {{ $room['number'] }} <span class="font-normal text-muted">· {{ $room['name'] }}</span></h4>
                        <span class="text-xs capitalize text-muted">{{ $room['active'] ? str_replace('_', ' ', $room['room_status']) : 'Inactive' }}</span>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach (['am' => 'Morning', 'pm' => 'Afternoon'] as $period => $label)
                            @php($periodInfo = $room[$period])
                            @php($isAvailable = $room['active'] && $room['room_status'] === 'available' && $periodInfo['status'] === 'available')
                            <div class="flex flex-col gap-3 rounded-lg border border-border p-3 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <p class="text-sm font-semibold text-ink">{{ $label }} ({{ strtoupper($period) }})</p>
                                    <p class="text-xs text-muted">
                                        <span
                                            @class([
                                                'font-semibold capitalize',
                                                'text-brand' => $periodInfo['status'] === 'available',
                                                'text-blue-500' => $periodInfo['status'] === 'reserved',
                                                'text-danger' => $periodInfo['status'] === 'blocked',
                                                'text-day' => $periodInfo['status'] === 'out_of_order',
                                                'text-muted' => $periodInfo['status'] === 'inactive',
                                            ])
                                            @if ($periodInfo['status'] === 'reserved') style="color: light-dark(#1d4ed8, #93c5fd)" @endif
                                            data-status="{{ $periodInfo['status'] }}"
                                        >{{ str_replace('_', ' ', $periodInfo['status']) }}</span>
                                        @if ($periodInfo['label'])
                                            · {{ $periodInfo['label'] }}
                                        @endif
                                    </p>
                                </div>
                                @can('reservations.manage')
                                    @if ($isAvailable || $periodInfo['manual'])
                                        <button
                                            class="phase1-button {{ $isAvailable ? 'phase1-button-secondary' : 'phase1-button-primary' }} w-fit"
                                            type="button"
                                            wire:click="toggleManualBlock({{ $room['id'] }}, '{{ $period }}')"
                                        >
                                            {{ $isAvailable ? 'Block period' : 'Unblock period' }}
                                        </button>
                                    @endif
                                @endcan
                            </div>
                        @endforeach
                    </div>
                </article>
            @empty
                <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                    <p class="font-medium text-ink">No rooms found</p>
                    <p class="mt-1 text-sm text-muted">Add rooms to this branch to view availability.</p>
                </div>
            @endforelse
        </div>
    </section>
</div>
