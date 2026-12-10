<?php

use App\Models\Branch;
use App\Models\Rate;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public string $currency = 'PHP';

    /**
     * @var array<int, array{id: int, scope: string, plan: string, stay_type: string, start_date: string, end_date: string, days_of_week: int, price: int}>
     */
    public array $rates = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rates.view'), 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        $this->currency = $branch->currency;
        $this->rates = $branch->rates()
            ->with(['room:id,name,number', 'roomType:id,name', 'ratePlan:id,name'])
            ->orderByDesc('start_date')
            ->limit(100)
            ->get(['id', 'room_id', 'room_type_id', 'rate_plan_id', 'stay_type', 'start_date', 'end_date', 'days_of_week', 'price'])
            ->map(fn (Rate $rate): array => [
                'id' => $rate->id,
                'scope' => $rate->room !== null
                    ? $rate->room->name.' '.$rate->room->number
                    : ($rate->roomType?->name ?? 'Unknown scope'),
                'plan' => $rate->ratePlan?->name ?? 'Unknown plan',
                'stay_type' => $rate->stay_type,
                'start_date' => $rate->start_date->toDateString(),
                'end_date' => $rate->end_date->toDateString(),
                'days_of_week' => $rate->days_of_week,
                'price' => $rate->price,
            ])
            ->all();
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Seasonal rates</h2>
            <p class="text-sm leading-6 text-muted">Branch-specific prices by room or category, rate plan, and date range.</p>
        </div>
        @can('rates.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('rates.seasonal-rates.create') }}">Add seasonal rate</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="seasonal-rates-list-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="seasonal-rates-list-title" class="text-lg font-semibold text-ink">Configured prices</h3>
                <p class="text-sm text-muted">Weekdays use ISO numbering (Monday 1 through Sunday 7); the database stores a bitmask.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($rates) }} rates</span>
        </div>

        @forelse ($rates as $rate)
            <article wire:key="rate-{{ $rate['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="font-medium text-ink">{{ $rate['scope'] }} · {{ $rate['plan'] }}</p>
                    <p class="text-sm text-muted">{{ ucfirst($rate['stay_type']) }} · {{ $rate['start_date'] }} to {{ $rate['end_date'] }} · day mask {{ $rate['days_of_week'] }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <p class="font-semibold text-ink">{{ $currency }} {{ number_format($rate['price']) }} minor units</p>
                    @can('rates.manage')
                        <a class="phase1-button phase1-button-secondary" href="{{ route('rates.seasonal-rates.edit', $rate['id']) }}">Edit rate</a>
                    @endcan
                </div>
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No seasonal rates configured</p>
                <p class="mt-1 text-sm text-muted">Add a price for a room or category to start building your rate calendar.</p>
            </div>
        @endforelse
    </section>
</div>
