<?php

use App\Models\Branch;
use App\Models\Guest;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Guests')] class extends Component
{
    public string $search = '';

    /**
     * @var array<int, array{id: int, name: string, email: ?string, phone: ?string, nationality: ?string}>
     */
    public array $guests = [];

    public function mount(): void
    {
        $this->loadGuests();
    }

    public function updatedSearch(): void
    {
        $this->loadGuests();
    }

    private function loadGuests(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('guests.view'), 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        $search = trim($this->search);

        $this->guests = Guest::query()
            ->where('organization_id', $branch->organization_id)
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(100)
            ->get(['id', 'first_name', 'last_name', 'email', 'phone', 'nationality'])
            ->map(fn (Guest $guest): array => [
                'id' => $guest->id,
                'name' => trim($guest->first_name.' '.$guest->last_name),
                'email' => $guest->email,
                'phone' => $guest->phone,
                'nationality' => $guest->nationality,
            ])
            ->all();
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 3 · RESERVATIONS</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Guests</h2>
            <p class="text-sm leading-6 text-muted">Guest profiles are shared across branches in this organization.</p>
        </div>
        @can('guests.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('guests.create') }}">Add guest</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="guest-list-title">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h3 id="guest-list-title" class="text-lg font-semibold text-ink">Guest directory</h3>
                <p class="text-sm text-muted">The first 100 matching guests are shown.</p>
            </div>
            <label class="sr-only" for="guest-search">Search guests</label>
            <input id="guest-search" class="phase1-input w-full sm:max-w-sm" type="search" wire:model.live.debounce.250ms="search" placeholder="Search name, email, or phone">
        </div>

        <div class="flex flex-col gap-3">
            @forelse ($guests as $guest)
                <article wire:key="guest-{{ $guest['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex min-w-0 flex-col gap-1">
                        <h4 class="font-semibold text-ink">{{ $guest['name'] }}</h4>
                        <p class="text-sm text-muted">
                            {{ $guest['email'] ?? 'No email' }}
                            · {{ $guest['phone'] ?? 'No phone' }}
                            @if ($guest['nationality'])
                                · {{ $guest['nationality'] }}
                            @endif
                        </p>
                    </div>
                    @can('guests.manage')
                        <a class="phase1-button phase1-button-secondary w-fit shrink-0" href="{{ route('guests.edit', $guest['id']) }}">Edit guest</a>
                    @endcan
                </article>
            @empty
                <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                    <p class="font-medium text-ink">No guests found</p>
                    <p class="mt-1 text-sm text-muted">Create a guest profile to use it in a reservation.</p>
                </div>
            @endforelse
        </div>
    </section>
</div>
