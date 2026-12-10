<?php

use App\Models\Amenity;
use App\Models\Branch;
use App\Models\User;
use Livewire\Component;

new class extends Component
{
    /**
     * @var array<int, array{id: int, name: string, icon: ?string}>
     */
    public array $amenities = [];

    public function mount(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);

        $this->amenities = $branch->amenities()
            ->orderBy('name')
            ->get(['id', 'name', 'icon'])
            ->map(fn (Amenity $amenity): array => [
                'id' => $amenity->id,
                'name' => $amenity->name,
                'icon' => $amenity->icon,
            ])
            ->all();
    }

    private function authorizedUser(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rooms.view'), 403);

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
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Amenities</h2>
            <p class="max-w-3xl text-sm leading-6 text-muted">Manage the amenities available to rooms in this branch.</p>
        </div>
        @can('rooms.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('rooms.amenities.create') }}">Add amenity</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="amenity-list-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="amenity-list-title" class="text-lg font-semibold text-ink">Available amenities</h3>
                <p class="text-sm text-muted">Assign amenities to rooms from the room editor.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($amenities) }} amenities</span>
        </div>

        @forelse ($amenities as $amenity)
            <article wire:key="amenity-{{ $amenity['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex min-w-0 flex-col gap-1">
                    <h4 class="font-semibold text-ink">{{ $amenity['name'] }}</h4>
                    <p class="text-sm text-muted">Icon key: {{ $amenity['icon'] ?: 'Not set' }}</p>
                </div>
                @can('rooms.manage')
                    <a class="phase1-button phase1-button-secondary w-fit shrink-0" href="{{ route('rooms.amenities.edit', $amenity['id']) }}">Edit amenity</a>
                @endcan
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No amenities yet</p>
                <p class="mt-1 text-sm text-muted">Add amenities to make them selectable from room forms.</p>
            </div>
        @endforelse
    </section>
</div>
