<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

new #[Layout('layouts.app')] class extends Component
{
    public int $currentBranchId = 0;

    public string $organizationName = '';

    public string $legalName = '';

    public string $taxId = '';

    public string $currentBranchName = '';

    public string $currentTimezone = 'Asia/Manila';

    public string $currentCurrency = 'PHP';

    public string $currentAddress = '';

    public string $currentPhone = '';

    public string $currentEmail = '';

    public string $branchName = '';

    public string $branchCode = '';

    public string $timezone = 'Asia/Manila';

    public string $currency = 'PHP';

    public string $branchAddress = '';

    public string $branchPhone = '';

    public string $branchEmail = '';

    /**
     * @var array<int, array{
     *     id: int,
     *     name: string,
     *     code: string,
     *     timezone: string,
     *     currency: string,
     *     address: string,
     *     phone: string,
     *     email: string,
     *     is_active: bool,
     *     organization: string
     * }>
     */
    public array $branches = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('branches.view'), 403);

        $this->loadWorkspace($user);
    }

    public function saveOrganization(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('organizations.manage'), 403);

        $validated = $this->validate([
            'organizationName' => ['required', 'string', 'max:255'],
            'legalName' => ['nullable', 'string', 'max:255'],
            'taxId' => ['nullable', 'string', 'max:100'],
        ]);

        $this->currentBranch($user)->organization->update([
            'name' => $validated['organizationName'],
            'legal_name' => $validated['legalName'] ?: null,
            'tax_id' => $validated['taxId'] ?: null,
        ]);

        session()->flash('status', 'Organization details saved.');
    }

    public function createBranch(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('branches.manage'), 403);

        $this->branchCode = strtoupper($this->branchCode);
        $this->currency = strtoupper($this->currency);

        $validated = $this->validate([
            'branchName' => ['required', 'string', 'max:255'],
            'branchCode' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9-]+$/', 'unique:branches,code'],
            'timezone' => ['required', 'timezone'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'branchAddress' => ['nullable', 'string', 'max:2000'],
            'branchPhone' => ['nullable', 'string', 'max:50'],
            'branchEmail' => ['nullable', 'email', 'max:255'],
        ]);
        $currentBranch = $this->currentBranch($user);
        $permissionIds = $user->getAllPermissions()->pluck('id')->all();

        DB::transaction(function () use ($currentBranch, $permissionIds, $user, $validated): void {
            $branch = $currentBranch->organization()->firstOrFail()->branches()->create([
                'name' => $validated['branchName'],
                'code' => $validated['branchCode'],
                'timezone' => $validated['timezone'],
                'currency' => $validated['currency'],
                'address' => $validated['branchAddress'] ?: null,
                'phone' => $validated['branchPhone'] ?: null,
                'email' => $validated['branchEmail'] ?: null,
                'is_active' => true,
            ]);
            $branch->users()->attach($user);

            $permissionRegistrar = app(PermissionRegistrar::class);
            $previousBranchId = $permissionRegistrar->getPermissionsTeamId();
            $permissionRegistrar->setPermissionsTeamId($branch->id);

            try {
                $administratorRole = Role::create([
                    'name' => 'Administrator',
                    'guard_name' => 'web',
                    'branch_id' => $branch->id,
                ]);
                $administratorRole->syncPermissions(
                    Permission::query()->where('guard_name', 'web')->whereKey($permissionIds)->get(),
                );
                $user->assignRole($administratorRole);
            } finally {
                $permissionRegistrar->setPermissionsTeamId($previousBranchId);
            }
        });

        $this->reset(['branchName', 'branchCode', 'branchAddress', 'branchPhone', 'branchEmail']);
        $this->timezone = 'Asia/Manila';
        $this->currency = 'PHP';
        $this->loadWorkspace($user);
        session()->flash('status', 'Branch created and administrator access assigned.');
    }

    public function saveCurrentBranch(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('branches.manage'), 403);

        $this->currentCurrency = strtoupper($this->currentCurrency);

        $validated = $this->validate([
            'currentBranchName' => ['required', 'string', 'max:255'],
            'currentTimezone' => ['required', 'timezone'],
            'currentCurrency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'currentAddress' => ['nullable', 'string', 'max:2000'],
            'currentPhone' => ['nullable', 'string', 'max:50'],
            'currentEmail' => ['nullable', 'email', 'max:255'],
        ]);
        $branch = $this->currentBranch($user);
        $branch->update([
            'name' => $validated['currentBranchName'],
            'timezone' => $validated['currentTimezone'],
            'currency' => $validated['currentCurrency'],
            'address' => $validated['currentAddress'] ?: null,
            'phone' => $validated['currentPhone'] ?: null,
            'email' => $validated['currentEmail'] ?: null,
        ]);

        $this->loadWorkspace($user);
        session()->flash('status', 'Current branch details saved.');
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

    private function loadWorkspace(User $user): void
    {
        $currentBranch = $this->currentBranch($user);
        $organization = $currentBranch->organization;

        abort_unless($organization !== null, 404);

        $this->currentBranchId = $currentBranch->id;
        $this->currentBranchName = $currentBranch->name;
        $this->currentTimezone = $currentBranch->timezone;
        $this->currentCurrency = $currentBranch->currency;
        $this->currentAddress = $currentBranch->address ?? '';
        $this->currentPhone = $currentBranch->phone ?? '';
        $this->currentEmail = $currentBranch->email ?? '';
        $this->organizationName = $organization->name;
        $this->legalName = $organization->legal_name ?? '';
        $this->taxId = $organization->tax_id ?? '';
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

    private function currentBranch(User $user): Branch
    {
        $branch = $user->currentBranch()->with('organization')->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · ORGANIZATION</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">Organization &amp; branches</h2>
        <p class="max-w-3xl text-sm leading-6 text-muted">Manage the resort profile, branch locations, and the active workspace used for branch-scoped access.</p>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-5">
        <section class="phase1-card flex flex-col gap-5 xl:col-span-2" aria-labelledby="organization-profile-title">
            <div class="flex flex-col gap-1">
                <h3 id="organization-profile-title" class="text-lg font-semibold text-ink">Organization profile</h3>
                <p class="text-sm text-muted">Shared identity for the branches in this resort group.</p>
            </div>

            @can('organizations.manage')
                <form wire:submit="saveOrganization" class="flex flex-col gap-4">
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="organization-name">Organization name</label>
                        <input id="organization-name" class="phase1-input" type="text" wire:model="organizationName" required>
                        @error('organizationName') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="legal-name">Legal name</label>
                        <input id="legal-name" class="phase1-input" type="text" wire:model="legalName">
                        @error('legalName') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="tax-id">Tax ID</label>
                        <input id="tax-id" class="phase1-input" type="text" wire:model="taxId">
                        @error('taxId') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <button class="phase1-button phase1-button-primary w-fit" type="submit">Save organization</button>
                </form>
            @else
                <dl class="flex flex-col gap-4">
                    <div class="flex flex-col gap-1">
                        <dt class="text-xs font-medium uppercase tracking-wide text-muted">Organization</dt>
                        <dd class="font-semibold text-ink">{{ $organizationName }}</dd>
                    </div>
                    <div class="flex flex-col gap-1">
                        <dt class="text-xs font-medium uppercase tracking-wide text-muted">Legal name</dt>
                        <dd class="text-sm text-ink">{{ $legalName ?: 'Not set' }}</dd>
                    </div>
                    <div class="flex flex-col gap-1">
                        <dt class="text-xs font-medium uppercase tracking-wide text-muted">Tax ID</dt>
                        <dd class="text-sm text-ink">{{ $taxId ?: 'Not set' }}</dd>
                    </div>
                </dl>
            @endcan
        </section>

        <section class="phase1-card flex flex-col gap-5 xl:col-span-3" aria-labelledby="branch-list-title">
            <div class="flex items-start justify-between gap-4">
                <div class="flex flex-col gap-1">
                    <h3 id="branch-list-title" class="text-lg font-semibold text-ink">Your branches</h3>
                    <p class="text-sm text-muted">Only assigned locations are shown to your account.</p>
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
                        @if ($branch['id'] !== $currentBranchId && $branch['is_active'])
                            <button class="phase1-button phase1-button-secondary shrink-0" type="button" wire:click="switchBranch({{ $branch['id'] }})" wire:loading.attr="disabled" wire:target="switchBranch">
                                Switch to branch
                            </button>
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
    </div>

    @can('branches.manage')
        <section class="phase1-card flex flex-col gap-5" aria-labelledby="current-branch-title">
            <div class="flex flex-col gap-1">
                <h3 id="current-branch-title" class="text-lg font-semibold text-ink">Current branch details</h3>
                <p class="text-sm text-muted">Update contact information for {{ $currentBranchName }}.</p>
            </div>
            <form wire:submit="saveCurrentBranch" class="flex flex-col gap-5">
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="current-branch-name">Branch name</label>
                        <input id="current-branch-name" class="phase1-input" type="text" wire:model="currentBranchName" required>
                        @error('currentBranchName') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="current-branch-timezone">Time zone</label>
                        <input id="current-branch-timezone" class="phase1-input" type="text" wire:model="currentTimezone" required>
                        @error('currentTimezone') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="current-branch-currency">Currency</label>
                        <input id="current-branch-currency" class="phase1-input uppercase" type="text" maxlength="3" wire:model="currentCurrency" required>
                        @error('currentCurrency') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2 md:col-span-2 xl:col-span-3">
                        <label class="phase1-label" for="current-branch-address">Address</label>
                        <textarea id="current-branch-address" class="phase1-input min-h-20" wire:model="currentAddress" autocomplete="street-address"></textarea>
                        @error('currentAddress') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="current-branch-phone">Phone</label>
                        <input id="current-branch-phone" class="phase1-input" type="tel" wire:model="currentPhone" autocomplete="tel">
                        @error('currentPhone') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2 md:col-span-2">
                        <label class="phase1-label" for="current-branch-email">Branch email</label>
                        <input id="current-branch-email" class="phase1-input" type="email" wire:model="currentEmail" autocomplete="email">
                        @error('currentEmail') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                </div>
                <button class="phase1-button phase1-button-secondary w-fit" type="submit">Save branch details</button>
            </form>
        </section>

        <section class="phase1-card flex flex-col gap-5" aria-labelledby="add-branch-title">
            <div class="flex flex-col gap-1">
                <h3 id="add-branch-title" class="text-lg font-semibold text-ink">Add a branch</h3>
                <p class="text-sm text-muted">The current administrator will be assigned to the new location with the same branch permissions.</p>
            </div>
            <form wire:submit="createBranch" class="flex flex-col gap-5">
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="new-branch-name">Branch name</label>
                        <input id="new-branch-name" class="phase1-input" type="text" wire:model="branchName" required>
                        @error('branchName') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="new-branch-code">Branch code</label>
                        <input id="new-branch-code" class="phase1-input uppercase" type="text" wire:model="branchCode" placeholder="NORTH" required>
                        @error('branchCode') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="new-branch-timezone">Time zone</label>
                        <input id="new-branch-timezone" class="phase1-input" type="text" wire:model="timezone" required>
                        @error('timezone') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="new-branch-currency">Currency</label>
                        <input id="new-branch-currency" class="phase1-input uppercase" type="text" maxlength="3" wire:model="currency" required>
                        @error('currency') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2 md:col-span-2 xl:col-span-4">
                        <label class="phase1-label" for="new-branch-address">Address</label>
                        <textarea id="new-branch-address" class="phase1-input min-h-20" wire:model="branchAddress" autocomplete="street-address"></textarea>
                        @error('branchAddress') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="new-branch-phone">Phone</label>
                        <input id="new-branch-phone" class="phase1-input" type="tel" wire:model="branchPhone" autocomplete="tel">
                        @error('branchPhone') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2 md:col-span-2">
                        <label class="phase1-label" for="new-branch-email">Branch email</label>
                        <input id="new-branch-email" class="phase1-input" type="email" wire:model="branchEmail" autocomplete="email">
                        @error('branchEmail') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                </div>
                <button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled" wire:target="createBranch">
                    <span wire:loading.remove wire:target="createBranch">Create branch</span>
                    <span wire:loading wire:target="createBranch">Creating…</span>
                </button>
            </form>
        </section>
    @endcan
</div>
