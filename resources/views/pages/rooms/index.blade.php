<?php

use App\Models\Branch;
use App\Models\Room;
use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Component;

new class extends Component
{
    public string $currency = 'PHP';

    /**
     * @var array<int, array{
     *     id: int,
     *     name: string,
     *     number: string,
     *     room_type: ?string,
     *     max_adults: int,
     *     max_children: int,
     *     max_occupancy: int,
     *     base_rate: int,
     *     stay_types: string,
     *     status: string,
     *     is_active: bool,
     *     amenities: array<int, string>
     * }>
     */
    public array $rooms = [];

    public function mount(): void
    {
        $this->loadCatalog($this->authorizedUser('rooms.view'));
    }

    public function setRoomStatus(int $roomId, string $status): void
    {
        $user = $this->authorizedUser('rooms.manage');
        $branch = $this->currentBranch($user);
        $validated = validator(
            ['status' => $status],
            ['status' => ['required', Rule::in(['available', 'out_of_order', 'blocked'])]],
        )->validate();

        $room = $branch->rooms()->whereKey($roomId)->firstOrFail();
        $room->update(['status' => $validated['status']]);

        $this->loadCatalog($user);
        session()->flash('status', 'Room status updated.');
    }

    private function loadCatalog(User $user): void
    {
        $branch = $this->currentBranch($user);
        $this->currency = $branch->currency;
        $this->rooms = $branch->rooms()
            ->with(['roomType:id,name', 'amenities:id,name'])
            ->orderBy('number')
            ->limit(100)
            ->get([
                'id',
                'room_type_id',
                'name',
                'number',
                'max_adults',
                'max_children',
                'max_occupancy',
                'base_rate',
                'stay_types',
                'status',
                'is_active',
            ])
            ->map(fn (Room $room): array => [
                'id' => $room->id,
                'name' => $room->name,
                'number' => $room->number,
                'room_type' => $room->roomType?->name,
                'max_adults' => $room->max_adults,
                'max_children' => $room->max_children,
                'max_occupancy' => $room->max_occupancy,
                'base_rate' => $room->base_rate,
                'stay_types' => $room->stay_types,
                'status' => $room->status,
                'is_active' => $room->is_active,
                'amenities' => $room->amenities->pluck('name')->all(),
            ])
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
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Room inventory</h2>
            <p class="max-w-3xl text-sm leading-6 text-muted">Manage the room inventory, capacity, stay types, and amenities for this branch.</p>
        </div>
        @can('rooms.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('rooms.create') }}">Add room</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-5" aria-labelledby="room-list-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="room-list-title" class="text-lg font-semibold text-ink">Rooms</h3>
                <p class="text-sm text-muted">Up to 100 rooms are shown, scoped to the active branch.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($rooms) }} rooms</span>
        </div>

        @forelse ($rooms as $room)
            <article wire:key="room-{{ $room['id'] }}" class="flex flex-col gap-4 rounded-xl border border-border bg-app p-4">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div class="flex min-w-0 flex-col gap-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <h4 class="font-semibold text-ink">{{ $room['name'] }}</h4>
                            <span class="rounded-md border border-border px-2 py-0.5 font-mono text-xs text-muted">{{ $room['number'] }}</span>
                            <span @class([
                                'rounded-full px-2.5 py-1 text-xs font-medium',
                                'bg-brand-soft text-brand' => $room['status'] === 'available',
                                'bg-day-soft text-day' => $room['status'] === 'out_of_order',
                                'bg-danger/10 text-danger' => $room['status'] === 'blocked',
                            ])>{{ str_replace('_', ' ', ucfirst($room['status'])) }}</span>
                            @unless ($room['is_active'])
                                <span class="rounded-full bg-day-soft px-2.5 py-1 text-xs font-medium text-day">Inactive</span>
                            @endunless
                        </div>
                        <p class="text-sm text-muted">{{ $room['room_type'] ?? 'Uncategorized' }} · {{ ucfirst($room['stay_types']) }} stay</p>
                        <p class="text-sm text-ink">Capacity: {{ $room['max_adults'] }} adults, {{ $room['max_children'] }} children ({{ $room['max_occupancy'] }} total) · Base rate: {{ $currency }} {{ number_format($room['base_rate']) }} minor units</p>
                        @if ($room['amenities'])
                            <p class="text-xs text-muted">{{ implode(' · ', $room['amenities']) }}</p>
                        @endif
                    </div>
                    @can('rooms.manage')
                        <div class="flex shrink-0 flex-wrap gap-2">
                            <a class="phase1-button phase1-button-secondary" href="{{ route('rooms.edit', $room['id']) }}">Edit room</a>
                            @foreach (['available' => 'Available', 'out_of_order' => 'Out of order', 'blocked' => 'Blocked'] as $statusValue => $statusLabel)
                                <button
                                    wire:key="room-status-{{ $room['id'] }}-{{ $statusValue }}"
                                    class="phase1-button phase1-button-secondary"
                                    type="button"
                                    wire:click="setRoomStatus({{ $room['id'] }}, '{{ $statusValue }}')"
                                    wire:loading.attr="disabled"
                                    wire:target="setRoomStatus"
                                    @disabled($room['status'] === $statusValue)
                                >
                                    {{ $statusLabel }}
                                </button>
                            @endforeach
                        </div>
                    @endcan
                </div>
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No rooms yet</p>
                <p class="mt-1 text-sm text-muted">Add the first room to this branch’s inventory.</p>
            </div>
        @endforelse
    </section>
</div>
