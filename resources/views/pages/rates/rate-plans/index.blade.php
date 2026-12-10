<?php

use App\Models\Branch;
use App\Models\RatePlan;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    /**
     * @var array<int, array{id: int, name: string, code: string, type: string, meal_plan: string, cancellation_policy: ?string, is_public: bool, is_active: bool}>
     */
    public array $ratePlans = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rates.view'), 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        $this->ratePlans = $branch->ratePlans()
            ->with('cancellationPolicy:id,name')
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'cancellation_policy_id', 'name', 'code', 'type', 'meal_plan', 'is_public', 'is_active'])
            ->map(fn (RatePlan $ratePlan): array => [
                'id' => $ratePlan->id,
                'name' => $ratePlan->name,
                'code' => $ratePlan->code,
                'type' => $ratePlan->type,
                'meal_plan' => $ratePlan->meal_plan,
                'cancellation_policy' => $ratePlan->cancellationPolicy?->name,
                'is_public' => $ratePlan->is_public,
                'is_active' => $ratePlan->is_active,
            ])
            ->all();
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Rate plans</h2>
            <p class="text-sm leading-6 text-muted">Configure the booking and meal plan options for this branch.</p>
        </div>
        @can('rates.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('rates.rate-plans.create') }}">Add rate plan</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="rate-plans-list-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="rate-plans-list-title" class="text-lg font-semibold text-ink">Configured plans</h3>
                <p class="text-sm text-muted">Plans are scoped to the active branch and limited to 100 records.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($ratePlans) }} plans</span>
        </div>

        @forelse ($ratePlans as $ratePlan)
            <article wire:key="rate-plan-{{ $ratePlan['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex min-w-0 flex-col gap-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h4 class="font-semibold text-ink">{{ $ratePlan['name'] }}</h4>
                        <span class="rounded-md border border-border px-2 py-0.5 font-mono text-xs text-muted">{{ $ratePlan['code'] }}</span>
                        <span class="text-xs text-muted">{{ ucfirst($ratePlan['type']) }} · {{ str_replace('_', ' ', ucfirst($ratePlan['meal_plan'])) }}</span>
                    </div>
                    <p class="text-sm text-muted">
                        {{ $ratePlan['cancellation_policy'] ?? 'No cancellation policy' }}
                        · {{ $ratePlan['is_public'] ? 'Publicly bookable' : 'Internal only' }}
                        · {{ $ratePlan['is_active'] ? 'Active' : 'Inactive' }}
                    </p>
                </div>
                @can('rates.manage')
                    <a class="phase1-button phase1-button-secondary w-fit shrink-0" href="{{ route('rates.rate-plans.edit', $ratePlan['id']) }}">Edit plan</a>
                @endcan
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No rate plans yet</p>
                <p class="mt-1 text-sm text-muted">Add a plan before creating seasonal rates or promotion codes.</p>
            </div>
        @endforelse
    </section>
</div>
