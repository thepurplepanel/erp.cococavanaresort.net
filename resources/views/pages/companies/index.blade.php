<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Companies')] class extends Component
{
    /**
     * @var array<int, array{id: int, name: string, type: string, contact_name: ?string, email: ?string, phone: ?string}>
     */
    public array $companies = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('companies.view'), 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        $this->companies = $branch->organization->companies()
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'type', 'contact_name', 'email', 'phone'])
            ->map(fn (Company $company): array => [
                'id' => $company->id,
                'name' => $company->name,
                'type' => $company->type->value,
                'contact_name' => $company->contact_name,
                'email' => $company->email,
                'phone' => $company->phone,
            ])
            ->all();
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 3 · RESERVATIONS</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Companies</h2>
            <p class="text-sm leading-6 text-muted">Manage organization-wide corporate and travel-agent accounts.</p>
        </div>
        @can('companies.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('companies.create') }}">Add company</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="company-list-title">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h3 id="company-list-title" class="text-lg font-semibold text-ink">Company directory</h3>
                <p class="text-sm text-muted">The first 100 organization accounts are shown.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($companies) }} companies</span>
        </div>

        <div class="flex flex-col gap-3">
            @forelse ($companies as $company)
                <article wire:key="company-{{ $company['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex min-w-0 flex-col gap-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h4 class="font-semibold text-ink">{{ $company['name'] }}</h4>
                            <span class="rounded-full bg-surface px-2.5 py-1 text-xs font-medium capitalize text-muted">{{ $company['type'] }}</span>
                        </div>
                        <p class="text-sm text-muted">
                            {{ $company['contact_name'] ?? 'No contact' }}
                            · {{ $company['email'] ?? 'No email' }}
                            · {{ $company['phone'] ?? 'No phone' }}
                        </p>
                    </div>
                    @can('companies.manage')
                        <a class="phase1-button phase1-button-secondary w-fit shrink-0" href="{{ route('companies.edit', $company['id']) }}">Edit company</a>
                    @endcan
                </article>
            @empty
                <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                    <p class="font-medium text-ink">No companies configured</p>
                    <p class="mt-1 text-sm text-muted">Add a corporate or agent account for reservations.</p>
                </div>
            @endforelse
        </div>
    </section>
</div>
