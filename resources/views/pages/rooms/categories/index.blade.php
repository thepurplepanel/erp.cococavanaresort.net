<?php

use App\Models\Branch;
use App\Models\RoomType;
use App\Models\User;
use Livewire\Component;

new class extends Component
{
    /**
     * @var array<int, array{id: int, name: string, code: string, description: ?string, sort_order: int}>
     */
    public array $roomTypes = [];

    public function mount(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);

        $this->roomTypes = $branch->roomTypes()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'description', 'sort_order'])
            ->map(fn (RoomType $roomType): array => [
                'id' => $roomType->id,
                'name' => $roomType->name,
                'code' => $roomType->code,
                'description' => $roomType->description,
                'sort_order' => $roomType->sort_order,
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
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Room categories</h2>
            <p class="max-w-3xl text-sm leading-6 text-muted">Manage the room groups used by inventory and rates for this branch.</p>
        </div>
        @can('rooms.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('rooms.categories.create') }}">Add category</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="room-category-list-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="room-category-list-title" class="text-lg font-semibold text-ink">Categories</h3>
                <p class="text-sm text-muted">Categories are optional and can be assigned while creating or editing a room.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($roomTypes) }} categories</span>
        </div>

        @forelse ($roomTypes as $roomType)
            <article wire:key="room-type-{{ $roomType['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex min-w-0 flex-col gap-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h4 class="font-semibold text-ink">{{ $roomType['name'] }}</h4>
                        <span class="rounded-md border border-border px-2 py-0.5 font-mono text-xs text-muted">{{ $roomType['code'] }}</span>
                        <span class="text-xs text-muted">Sort order {{ $roomType['sort_order'] }}</span>
                    </div>
                    @if ($roomType['description'])
                        <p class="text-sm text-muted">{{ $roomType['description'] }}</p>
                    @endif
                </div>
                @can('rooms.manage')
                    <a class="phase1-button phase1-button-secondary w-fit shrink-0" href="{{ route('rooms.categories.edit', $roomType['id']) }}">Edit category</a>
                @endcan
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No room categories yet</p>
                <p class="mt-1 text-sm text-muted">Add a category to organize room inventory and rates.</p>
            </div>
        @endforelse
    </section>
</div>
