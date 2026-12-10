<?php

use App\Models\Branch;
use App\Models\CancellationPolicy;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public string $currency = 'PHP';

    /**
     * @var array<int, array{id: int, name: string, free_cancel_days: int, penalty_display: string, no_show_penalty: int, rate_plan_count: int}>
     */
    public array $policies = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rates.view'), 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        $this->currency = $branch->currency;
        $this->policies = $branch->cancellationPolicies()
            ->withCount('ratePlans')
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'free_cancel_days', 'penalty_type', 'penalty_value', 'no_show_penalty'])
            ->map(fn (CancellationPolicy $policy): array => [
                'id' => $policy->id,
                'name' => $policy->name,
                'free_cancel_days' => $policy->free_cancel_days,
                'penalty_display' => match ($policy->penalty_type) {
                    'fixed' => $branch->currency.' '.number_format($policy->penalty_value / 100, 2).' fixed penalty',
                    'nights' => $policy->penalty_value.' '.($policy->penalty_value === 1 ? 'night' : 'nights').' penalty',
                    'percent' => $policy->penalty_value.'% penalty',
                    default => 'No cancellation penalty',
                },
                'no_show_penalty' => $policy->no_show_penalty,
                'rate_plan_count' => $policy->rate_plans_count,
            ])
            ->all();
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Cancellation policies</h2>
            <p class="text-sm leading-6 text-muted">Manage the cancellation terms available to this branch’s rate plans.</p>
        </div>
        @can('rates.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('rates.cancellation-policies.create') }}">Add policy</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="cancellation-policies-list-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="cancellation-policies-list-title" class="text-lg font-semibold text-ink">Configured policies</h3>
                <p class="text-sm text-muted">Policies are scoped to the active branch and limited to 100 records.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($policies) }} policies</span>
        </div>

        @forelse ($policies as $policy)
            <article wire:key="cancellation-policy-{{ $policy['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex min-w-0 flex-col gap-1">
                    <h4 class="font-semibold text-ink">{{ $policy['name'] }}</h4>
                    <p class="text-sm text-muted">
                        {{ $policy['free_cancel_days'] }} free cancellation days · {{ $policy['penalty_display'] }}
                        · no-show {{ $currency }} {{ number_format($policy['no_show_penalty'] / 100, 2) }} · used by {{ $policy['rate_plan_count'] }} plans
                    </p>
                </div>
                @can('rates.manage')
                    <a class="phase1-button phase1-button-secondary w-fit shrink-0" href="{{ route('rates.cancellation-policies.edit', $policy['id']) }}">Edit policy</a>
                @endcan
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No cancellation policies yet</p>
                <p class="mt-1 text-sm text-muted">Add a policy to make cancellation terms available to rate plans.</p>
            </div>
        @endforelse
    </section>
</div>
