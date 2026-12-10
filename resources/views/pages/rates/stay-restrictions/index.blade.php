<?php

use App\Models\Branch;
use App\Models\RateRestriction;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    /**
     * @var array<int, array{id: int, scope: string, rate_plan: ?string, stay_type: string, start_date: string, end_date: string, min_stay: ?int, max_stay: ?int, closed: bool, closed_to_arrival: bool, closed_to_departure: bool}>
     */
    public array $restrictions = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rates.view'), 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        $this->restrictions = $branch->rateRestrictions()
            ->with(['room:id,name,number', 'roomType:id,name', 'ratePlan:id,name'])
            ->orderByDesc('start_date')
            ->limit(100)
            ->get([
                'id', 'room_id', 'room_type_id', 'rate_plan_id', 'stay_type', 'start_date', 'end_date',
                'min_stay', 'max_stay', 'closed', 'closed_to_arrival', 'closed_to_departure',
            ])
            ->map(fn (RateRestriction $restriction): array => [
                'id' => $restriction->id,
                'scope' => $restriction->room !== null
                    ? $restriction->room->name.' '.$restriction->room->number
                    : ($restriction->roomType?->name ?? 'Unknown scope'),
                'rate_plan' => $restriction->ratePlan?->name,
                'stay_type' => $restriction->stay_type,
                'start_date' => $restriction->start_date->toDateString(),
                'end_date' => $restriction->end_date->toDateString(),
                'min_stay' => $restriction->min_stay,
                'max_stay' => $restriction->max_stay,
                'closed' => $restriction->closed,
                'closed_to_arrival' => $restriction->closed_to_arrival,
                'closed_to_departure' => $restriction->closed_to_departure,
            ])
            ->all();
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Stay restrictions</h2>
            <p class="text-sm leading-6 text-muted">Manage stay lengths, closed dates, and arrival or departure restrictions.</p>
        </div>
        @can('rates.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('rates.stay-restrictions.create') }}">Add restriction</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="restrictions-list-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="restrictions-list-title" class="text-lg font-semibold text-ink">Configured restrictions</h3>
                <p class="text-sm text-muted">Up to 100 newest restrictions are shown.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($restrictions) }} restrictions</span>
        </div>

        @forelse ($restrictions as $restriction)
            <article wire:key="restriction-{{ $restriction['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="font-medium text-ink">{{ $restriction['scope'] }} · {{ ucfirst($restriction['stay_type']) }}{{ $restriction['rate_plan'] ? ' · '.$restriction['rate_plan'] : '' }}</p>
                    <p class="text-sm text-muted">
                        {{ $restriction['start_date'] }} to {{ $restriction['end_date'] }}
                        · min {{ $restriction['min_stay'] ?? '—' }} / max {{ $restriction['max_stay'] ?? '—' }}
                        · {{ $restriction['closed'] ? 'Closed' : 'Open' }}{{ $restriction['closed_to_arrival'] ? ' · Closed to arrival' : '' }}{{ $restriction['closed_to_departure'] ? ' · Closed to departure' : '' }}
                    </p>
                </div>
                @can('rates.manage')
                    <a class="phase1-button phase1-button-secondary w-fit shrink-0" href="{{ route('rates.stay-restrictions.edit', $restriction['id']) }}">Edit restriction</a>
                @endcan
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No restrictions configured</p>
                <p class="mt-1 text-sm text-muted">Add stay restrictions to control minimum stays, closed dates, and arrival rules.</p>
            </div>
        @endforelse
    </section>
</div>
