<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public int $currentBranchId = 0;

    public string $organizationName = '';

    /**
     * @var array<int, array{id: int, name: string, code: string, timezone: string, currency: string, address: string, phone: string, email: string, is_active: bool, organization: string}>
     */
    public array $branches = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('branches.view'), 403);

        $currentBranch = $user->currentBranch()->with('organization')->first();

        abort_unless($currentBranch instanceof Branch && $currentBranch->organization !== null, 403);

        $this->currentBranchId = $currentBranch->id;
        $this->organizationName = $currentBranch->organization->name;
        $this->branches = $user->branches()
            ->with('organization:id,name')
            ->orderBy('branches.name')
            ->get([
                'branches.id',
                'branches.name',
                'branches.code',
                'branches.timezone',
                'branches.currency',
                'branches.address',
                'branches.phone',
                'branches.email',
                'branches.is_active',
                'branches.organization_id',
            ])
            ->map(fn (Branch $branch): array => [
                'id' => $branch->id,
                'name' => $branch->name,
                'code' => $branch->code,
                'timezone' => $branch->timezone,
                'currency' => $branch->currency,
                'address' => $branch->address ?? '',
                'phone' => $branch->phone ?? '',
                'email' => $branch->email ?? '',
                'is_active' => $branch->is_active,
                'organization' => $branch->organization?->name ?? '',
            ])
            ->all();
    }

    public function switchBranch(int $branchId): RedirectResponse
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('branches.view'), 403);

        $branch = $user->branches()
            ->whereKey($branchId)
            ->where('branches.is_active', true)
            ->firstOrFail();

        $user->switchToBranch($branch);

        return redirect()->route('dashboard');
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · ORGANIZATION</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Organization &amp; branches</h2>
            <p class="max-w-3xl text-sm leading-6 text-muted">Manage the resort profile, branch locations, and the active workspace used for branch-scoped access.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @can('organizations.manage')
                <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('branches.organization.edit') }}">Edit organization</a>
            @endcan
            @can('branches.manage')
                <a class="phase1-button phase1-button-primary w-fit" href="{{ route('branches.create') }}">Add branch</a>
            @endcan
        </div>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="branch-list-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="branch-list-title" class="text-lg font-semibold text-ink">Your branches</h3>
                <p class="text-sm text-muted">Only assigned locations are shown to your account · {{ $organizationName }}</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($branches) }} assigned</span>
        </div>

        <div class="flex flex-col gap-3">
            @foreach ($branches as $branch)
                <article wire:key="branch-{{ $branch['id'] }}" class="flex flex-col gap-4 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex min-w-0 flex-col gap-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <h4 class="font-semibold text-ink">{{ $branch['name'] }}</h4>
                            <span class="rounded-md border border-border px-2 py-0.5 font-mono text-xs text-muted">{{ $branch['code'] }}</span>
                            @if ($branch['id'] === $currentBranchId)
                                <span class="rounded-full bg-brand-soft px-2.5 py-1 text-xs font-medium text-brand">Current branch</span>
                            @endif
                            @if (! $branch['is_active'])
                                <span class="rounded-full bg-day-soft px-2.5 py-1 text-xs font-medium text-day">Inactive</span>
                            @endif
                        </div>
                        <p class="text-sm text-muted">{{ $branch['organization'] }} · {{ $branch['timezone'] }} · {{ $branch['currency'] }}</p>
                        @if ($branch['address'] || $branch['phone'] || $branch['email'])
                            <p class="text-xs text-muted">{{ collect([$branch['address'], $branch['phone'], $branch['email']])->filter()->implode(' · ') }}</p>
                        @endif
                    </div>
                    <div class="flex shrink-0 flex-wrap gap-2">
                        @if ($branch['id'] === $currentBranchId)
                            @can('branches.manage')
                                <a class="phase1-button phase1-button-secondary" href="{{ route('branches.edit', $branch['id']) }}">Edit branch</a>
                            @endcan
                        @elseif ($branch['is_active'])
                            <button class="phase1-button phase1-button-secondary" type="button" wire:click="switchBranch({{ $branch['id'] }})" wire:loading.attr="disabled" wire:target="switchBranch">
                                Switch to branch
                            </button>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    </section>
</div>
