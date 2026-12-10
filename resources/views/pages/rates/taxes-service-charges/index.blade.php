<?php

use App\Models\Branch;
use App\Models\TaxRule;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    /**
     * @var array<int, array{id: int, name: string, kind: string, rate_bps: int, applies_to: string, is_inclusive: bool, is_active: bool}>
     */
    public array $taxRules = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rates.view'), 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        $this->taxRules = $branch->taxRules()
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'kind', 'rate_bps', 'applies_to', 'is_inclusive', 'is_active'])
            ->map(fn (TaxRule $taxRule): array => [
                'id' => $taxRule->id,
                'name' => $taxRule->name,
                'kind' => $taxRule->kind,
                'rate_bps' => $taxRule->rate_bps,
                'applies_to' => $taxRule->applies_to,
                'is_inclusive' => $taxRule->is_inclusive,
                'is_active' => $taxRule->is_active,
            ])
            ->all();
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Taxes and service charges</h2>
            <p class="text-sm leading-6 text-muted">Configure branch rules for room and outlet charges.</p>
        </div>
        @can('rates.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('rates.taxes-service-charges.create') }}">Add rule</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="tax-rules-list-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="tax-rules-list-title" class="text-lg font-semibold text-ink">Configured rules</h3>
                <p class="text-sm text-muted">Rates are stored in basis points: 1200 = 12.00%. Up to 100 rules are shown.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($taxRules) }} rules</span>
        </div>

        @forelse ($taxRules as $taxRule)
            <article wire:key="tax-rule-{{ $taxRule['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="font-medium text-ink">{{ $taxRule['name'] }} · {{ $taxRule['kind'] === 'service' ? 'Service charge' : ucfirst($taxRule['kind']) }}</p>
                    <p class="text-sm text-muted">
                        {{ number_format($taxRule['rate_bps'] / 100, 2) }}% · {{ $taxRule['applies_to'] }}
                        · {{ $taxRule['is_inclusive'] ? 'Inclusive' : 'Exclusive' }}
                        · {{ $taxRule['is_active'] ? 'Active' : 'Inactive' }}
                    </p>
                </div>
                @can('rates.manage')
                    <a class="phase1-button phase1-button-secondary w-fit shrink-0" href="{{ route('rates.taxes-service-charges.edit', $taxRule['id']) }}">Edit rule</a>
                @endcan
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No tax or service charge rules configured</p>
                <p class="mt-1 text-sm text-muted">Add a rule to define how charges apply to this branch’s services.</p>
            </div>
        @endforelse
    </section>
</div>
