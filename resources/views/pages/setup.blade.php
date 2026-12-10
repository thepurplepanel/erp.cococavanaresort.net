<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

new #[Layout('layouts.app')] class extends Component
{
    public string $organizationName = '';

    public string $legalName = '';

    public string $taxId = '';

    public string $branchName = '';

    public string $branchCode = '';

    public string $timezone = 'Asia/Manila';

    public string $currency = 'PHP';

    public string $branchAddress = '';

    public string $branchPhone = '';

    public string $branchEmail = '';

    public string $administratorName = '';

    public bool $workspaceExists = false;

    /**
     * @var array<int, array{id: int, name: string, organization: string}>
     */
    public array $assignedBranches = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $this->administratorName = $user->name;
        $this->workspaceExists = Organization::withTrashed()->exists();
        $this->assignedBranches = $user->branches()
            ->where('branches.is_active', true)
            ->with('organization:id,name')
            ->orderBy('branches.name')
            ->get(['branches.id', 'branches.name', 'branches.organization_id'])
            ->map(fn (Branch $branch): array => [
                'id' => $branch->id,
                'name' => $branch->name,
                'organization' => $branch->organization?->name ?? '',
            ])
            ->all();
    }

    public function createWorkspace(): RedirectResponse
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);
        abort_if(Organization::withTrashed()->exists(), 404);

        $this->branchCode = strtoupper($this->branchCode);
        $this->currency = strtoupper($this->currency);

        $validated = $this->validate([
            'organizationName' => ['required', 'string', 'max:255'],
            'legalName' => ['nullable', 'string', 'max:255'],
            'taxId' => ['nullable', 'string', 'max:100'],
            'branchName' => ['required', 'string', 'max:255'],
            'branchCode' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9-]+$/', 'unique:branches,code'],
            'timezone' => ['required', 'timezone'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'branchAddress' => ['nullable', 'string', 'max:2000'],
            'branchPhone' => ['nullable', 'string', 'max:50'],
            'branchEmail' => ['nullable', 'email', 'max:255'],
        ]);

        Cache::lock('phase-one-workspace-bootstrap', 30)->block(5, function () use ($validated, $user): void {
            abort_if(Organization::withTrashed()->exists(), 409, 'The resort workspace has already been created.');

            DB::transaction(function () use ($validated, $user): void {
                app(PermissionSeeder::class)->run();

                $organization = Organization::create([
                    'name' => $validated['organizationName'],
                    'legal_name' => $validated['legalName'] ?: null,
                    'tax_id' => $validated['taxId'] ?: null,
                ]);
                $branch = $organization->branches()->create([
                    'name' => $validated['branchName'],
                    'code' => strtoupper($validated['branchCode']),
                    'timezone' => $validated['timezone'],
                    'currency' => $validated['currency'],
                    'address' => $validated['branchAddress'] ?: null,
                    'phone' => $validated['branchPhone'] ?: null,
                    'email' => $validated['branchEmail'] ?: null,
                    'is_active' => true,
                ]);
                $branch->users()->attach($user);
                $user->switchToBranch($branch);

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
                        Permission::query()->where('guard_name', 'web')->get(),
                    );
                    $user->assignRole($administratorRole);
                } finally {
                    $permissionRegistrar->setPermissionsTeamId($previousBranchId);
                }
            });
        });

        session()->flash('status', 'Your resort workspace is ready.');

        return redirect()->route('dashboard');
    }

    public function selectBranch(int $branchId): RedirectResponse
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $user->branches()
            ->whereKey($branchId)
            ->where('branches.is_active', true)
            ->firstOrFail();

        $user->switchToBranch($branch);

        return redirect()->route('dashboard');
    }
};
?>

<div class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    <section class="relative overflow-hidden rounded-3xl bg-sidebar p-6 text-white shadow-sm sm:p-8" aria-labelledby="setup-title">
        <div class="pointer-events-none absolute -right-12 -top-20 size-64 rounded-full bg-white/5 blur-3xl" aria-hidden="true"></div>
        <div class="relative flex flex-col gap-3">
            <span class="w-fit rounded-full border border-white/15 bg-white/10 px-3 py-1 text-xs font-medium tracking-wide text-white/85">PHASE 1 · WORKSPACE FOUNDATION</span>
            <h2 id="setup-title" class="text-2xl font-semibold tracking-tight sm:text-3xl">Set up your resort workspace</h2>
            <p class="max-w-2xl text-sm leading-6 text-white/75 sm:text-base">
                {{ config('app.name') }} keeps resort data, team membership, and access rules organized by branch.
            </p>
        </div>
    </section>

    @if (! $workspaceExists)
        <section class="phase1-card flex flex-col gap-6 sm:p-7" aria-labelledby="workspace-form-title">
            <div class="flex flex-col gap-1">
                <h3 id="workspace-form-title" class="text-lg font-semibold text-ink">Create your organization and first branch</h3>
                <p class="text-sm text-muted">The signed-in account, {{ $administratorName }}, will become the first branch administrator.</p>
            </div>

            <form wire:submit="createWorkspace" class="flex flex-col gap-6">
                <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="organization-name">Organization name</label>
                        <input id="organization-name" class="phase1-input" type="text" wire:model="organizationName" autocomplete="organization" required>
                        @error('organizationName') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="legal-name">Legal name <span class="font-normal text-muted">Optional</span></label>
                        <input id="legal-name" class="phase1-input" type="text" wire:model="legalName" autocomplete="organization">
                        @error('legalName') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="tax-id">Tax ID <span class="font-normal text-muted">Optional</span></label>
                        <input id="tax-id" class="phase1-input" type="text" wire:model="taxId" autocomplete="off">
                        @error('taxId') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="h-px bg-border"></div>

                <div class="flex flex-col gap-1">
                    <h3 class="text-base font-semibold text-ink">Main branch</h3>
                    <p class="text-sm text-muted">Set the local time zone and currency used by this resort location.</p>
                </div>

                <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="branch-name">Branch name</label>
                        <input id="branch-name" class="phase1-input" type="text" wire:model="branchName" autocomplete="organization-title" required>
                        @error('branchName') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="branch-code">Branch code</label>
                        <input id="branch-code" class="phase1-input uppercase" type="text" wire:model="branchCode" autocomplete="off" placeholder="MAIN" required>
                        @error('branchCode') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="timezone">Time zone</label>
                        <input id="timezone" class="phase1-input" type="text" wire:model="timezone" placeholder="Asia/Manila" required>
                        @error('timezone') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="currency">Currency code</label>
                        <input id="currency" class="phase1-input uppercase" type="text" wire:model="currency" maxlength="3" required>
                        @error('currency') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2 md:col-span-2">
                        <label class="phase1-label" for="branch-address">Address <span class="font-normal text-muted">Optional</span></label>
                        <textarea id="branch-address" class="phase1-input min-h-20" wire:model="branchAddress" autocomplete="street-address"></textarea>
                        @error('branchAddress') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="branch-phone">Phone <span class="font-normal text-muted">Optional</span></label>
                        <input id="branch-phone" class="phase1-input" type="tel" wire:model="branchPhone" autocomplete="tel">
                        @error('branchPhone') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="branch-email">Branch email <span class="font-normal text-muted">Optional</span></label>
                        <input id="branch-email" class="phase1-input" type="email" wire:model="branchEmail" autocomplete="email">
                        @error('branchEmail') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="flex flex-col gap-4 rounded-xl bg-brand-soft p-4 sm:flex-row sm:items-center sm:justify-between">
                    <p class="max-w-2xl text-sm leading-6 text-ink">
                        This will create the organization, branch, branch membership, and an administrator role with the current Phase 1 permissions.
                    </p>
                    <button class="phase1-button phase1-button-primary shrink-0" type="submit" wire:loading.attr="disabled" wire:target="createWorkspace">
                        <span wire:loading.remove wire:target="createWorkspace">Create workspace</span>
                        <span wire:loading wire:target="createWorkspace">Setting up…</span>
                    </button>
                </div>
            </form>
        </section>
    @elseif ($assignedBranches !== [])
        <section class="phase1-card flex flex-col gap-5" aria-labelledby="branch-access-title">
            <div class="flex flex-col gap-1">
                <h3 id="branch-access-title" class="text-lg font-semibold text-ink">Choose a branch to continue</h3>
                <p class="text-sm text-muted">Your account is already assigned to these active locations.</p>
            </div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                @foreach ($assignedBranches as $branch)
                    <button wire:key="assigned-branch-{{ $branch['id'] }}" type="button" wire:click="selectBranch({{ $branch['id'] }})" class="flex items-center justify-between gap-4 rounded-xl border border-border bg-app p-4 text-left transition hover:border-brand hover:bg-brand-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">
                        <span class="flex flex-col gap-1">
                            <span class="font-semibold text-ink">{{ $branch['name'] }}</span>
                            <span class="text-sm text-muted">{{ $branch['organization'] }}</span>
                        </span>
                        <span class="text-sm font-semibold text-brand">Continue</span>
                    </button>
                @endforeach
            </div>
        </section>
    @else
        <section class="phase1-card flex flex-col gap-3" aria-labelledby="workspace-claimed-title">
            <h3 id="workspace-claimed-title" class="text-lg font-semibold text-ink">Workspace already configured</h3>
            <p class="text-sm leading-6 text-muted">An organization has already been created. Ask a workspace administrator to assign an active branch to your account.</p>
            <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('dashboard') }}">Return to dashboard</a>
        </section>
    @endif
</div>
