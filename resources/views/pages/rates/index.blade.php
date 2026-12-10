<?php

use App\Models\Branch;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    /**
     * @var array<int, array{label: string, description: string, count: int, route: string}>
     */
    public array $sections = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rates.view'), 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        $this->sections = [
            [
                'label' => 'Seasonal rates',
                'description' => 'Prices by room or category, rate plan, stay type, and date range.',
                'count' => $branch->rates()->count(),
                'route' => route('rates.seasonal-rates'),
            ],
            [
                'label' => 'Rate plans',
                'description' => 'Booking plans, meal options, and cancellation policies.',
                'count' => $branch->ratePlans()->count(),
                'route' => route('rates.rate-plans'),
            ],
            [
                'label' => 'Cancellation policies',
                'description' => 'Free cancellation windows and cancellation penalties.',
                'count' => $branch->cancellationPolicies()->count(),
                'route' => route('rates.cancellation-policies'),
            ],
            [
                'label' => 'Stay restrictions',
                'description' => 'Minimum or maximum stays, closed dates, and arrival rules.',
                'count' => $branch->rateRestrictions()->count(),
                'route' => route('rates.stay-restrictions'),
            ],
            [
                'label' => 'Promotions',
                'description' => 'Promotion codes, discounts, validity dates, and usage limits.',
                'count' => $branch->promoCodes()->count(),
                'route' => route('rates.promotions'),
            ],
            [
                'label' => 'Taxes and service charges',
                'description' => 'Branch-level taxes and service charge rules.',
                'count' => $branch->taxRules()->count(),
                'route' => route('rates.taxes-service-charges'),
            ],
        ];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">Rates and restrictions</h2>
        <p class="max-w-3xl text-sm leading-6 text-muted">Manage this branch’s rate configuration from dedicated lists and forms.</p>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3" aria-label="Rate configuration">
        @foreach ($sections as $section)
            <a wire:key="rate-section-{{ $loop->index }}" class="phase1-card flex flex-col gap-4 transition hover:border-brand/40 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand" href="{{ $section['route'] }}">
                <div class="flex items-start justify-between gap-3">
                    <h3 class="text-lg font-semibold text-ink">{{ $section['label'] }}</h3>
                    <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ $section['count'] }}</span>
                </div>
                <p class="text-sm leading-6 text-muted">{{ $section['description'] }}</p>
                <span class="mt-auto text-sm font-semibold text-brand">Manage {{ strtolower($section['label']) }} →</span>
            </a>
        @endforeach
    </section>
</div>
