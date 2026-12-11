<?php

use App\Models\Branch;
use App\Models\PromoCode;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public string $currency = 'PHP';

    /**
     * @var array<int, array{id: int, code: string, rate_plan: string, discount_display: string, valid_from: string, valid_to: string, usage_limit: ?int, used_count: int, is_active: bool}>
     */
    public array $promoCodes = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rates.view'), 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        $this->currency = $branch->currency;
        $this->promoCodes = $branch->promoCodes()
            ->with('ratePlan:id,name')
            ->orderByDesc('created_at')
            ->limit(100)
            ->get(['id', 'rate_plan_id', 'code', 'discount_type', 'discount_value', 'application_scope', 'book_by', 'valid_from', 'valid_to', 'usage_limit', 'used_count', 'is_active'])
            ->map(fn (PromoCode $promoCode): array => [
                'id' => $promoCode->id,
                'code' => $promoCode->code,
                'rate_plan' => $promoCode->ratePlan?->name ?? 'Unknown plan',
                'discount_display' => $promoCode->discount_type === 'fixed'
                    ? $branch->currency.' '.number_format($promoCode->discount_value / 100, 2)
                    : $promoCode->discount_value.'%',
                'application_scope' => $promoCode->application_scope,
                'book_by' => $promoCode->book_by?->toDateString(),
                'valid_from' => $promoCode->valid_from->toDateString(),
                'valid_to' => $promoCode->valid_to->toDateString(),
                'usage_limit' => $promoCode->usage_limit,
                'used_count' => $promoCode->used_count,
                'is_active' => $promoCode->is_active,
            ])
            ->all();
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Promotions</h2>
            <p class="text-sm leading-6 text-muted">Create and manage discount codes for this branch’s rate plans.</p>
        </div>
        @can('rates.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('rates.promotions.create') }}">Add promotion</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="promotions-list-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="promotions-list-title" class="text-lg font-semibold text-ink">Promotion codes</h3>
                <p class="text-sm text-muted">Up to 100 newest promotions are shown.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($promoCodes) }} promotions</span>
        </div>

        @forelse ($promoCodes as $promoCode)
            <article wire:key="promotion-{{ $promoCode['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex min-w-0 flex-col gap-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h4 class="font-mono font-semibold text-ink">{{ $promoCode['code'] }}</h4>
                        <span class="text-xs text-muted">{{ $promoCode['discount_display'] }} discount · {{ $promoCode['rate_plan'] }}</span>
                    </div>
                    <p class="text-sm text-muted">
                        {{ $promoCode['valid_from'] }} to {{ $promoCode['valid_to'] }}
                        · {{ $promoCode['application_scope'] === 'matching_nights' ? 'Matching stay dates' : 'Whole reservation' }}
                        @if ($promoCode['book_by']) · Book by {{ $promoCode['book_by'] }} @endif
                        · {{ $promoCode['used_count'] }} used{{ $promoCode['usage_limit'] ? ' / '.$promoCode['usage_limit'] : '' }}
                        · {{ $promoCode['is_active'] ? 'Active' : 'Inactive' }}
                    </p>
                </div>
                @can('rates.manage')
                    <a class="phase1-button phase1-button-secondary w-fit shrink-0" href="{{ route('rates.promotions.edit', $promoCode['id']) }}">Edit promotion</a>
                @endcan
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No promotions configured</p>
                <p class="mt-1 text-sm text-muted">Add a promotion code to make a discount available to guests.</p>
            </div>
        @endforelse
    </section>
</div>
