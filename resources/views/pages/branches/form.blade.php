<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

new #[Layout('layouts.app')] class extends Component
{
    public ?int $branchId = null;

    public string $branchName = '';

    public string $branchCode = '';

    public string $timezone = 'Asia/Manila';

    public string $currency = 'PHP';

    public string $branchAddress = '';

    public string $branchPhone = '';

    public string $branchEmail = '';

    public function mount(?Branch $branch = null): void
    {
        $user = $this->authorizedUser();

        if ($branch === null) {
            return;
        }

        $currentBranch = $this->currentBranch($user);

        abort_unless($branch->is($currentBranch), 404);

        $this->branchId = $currentBranch->id;
        $this->branchName = $currentBranch->name;
        $this->branchCode = $currentBranch->code;
        $this->timezone = $currentBranch->timezone;
        $this->currency = $currentBranch->currency;
        $this->branchAddress = $currentBranch->address ?? '';
        $this->branchPhone = $currentBranch->phone ?? '';
        $this->branchEmail = $currentBranch->email ?? '';
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $this->currency = strtoupper($this->currency);

        if ($this->branchId !== null) {
            $validated = $this->validate([
                'branchName' => ['required', 'string', 'max:255'],
                'timezone' => ['required', 'timezone'],
                'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
                'branchAddress' => ['nullable', 'string', 'max:2000'],
                'branchPhone' => ['nullable', 'string', 'max:50'],
                'branchEmail' => ['nullable', 'email', 'max:255'],
            ]);
            $branch = $this->currentBranch($user);
            $branch->update([
                'name' => $validated['branchName'],
                'timezone' => $validated['timezone'],
                'currency' => $validated['currency'],
                'address' => $validated['branchAddress'] ?: null,
                'phone' => $validated['branchPhone'] ?: null,
                'email' => $validated['branchEmail'] ?: null,
            ]);

            session()->flash('status', 'Current branch details saved.');
            $this->redirect(route('branches'));

            return;
        }

        $this->branchCode = strtoupper(trim($this->branchCode));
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

        session()->flash('status', 'Branch created and administrator access assigned.');
        $this->redirect(route('branches'));
    }

    private function authorizedUser(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('branches.manage'), 403);

        return $user;
    }

    private function currentBranch(User $user): Branch
    {
        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }
};
?>

<div class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · ORGANIZATION</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $branchId ? 'Edit current branch' : 'Add a branch' }}</h2>
        <p class="text-sm leading-6 text-muted">
            {{ $branchId ? 'Update the contact and locale details for this branch.' : 'The current administrator will be assigned to the new location with the same branch permissions.' }}
        </p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="flex flex-col gap-5">
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="branch-name">Branch name</label>
                    <input id="branch-name" class="phase1-input" type="text" wire:model="branchName" required>
                    @error('branchName') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                @unless ($branchId)
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="branch-code">Branch code</label>
                        <input id="branch-code" class="phase1-input uppercase" type="text" wire:model="branchCode" required>
                        @error('branchCode') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                @endunless
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="branch-timezone">Time zone</label>
                    <input id="branch-timezone" class="phase1-input" type="text" wire:model="timezone" required>
                    @error('timezone') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="branch-currency">Currency</label>
                    <input id="branch-currency" class="phase1-input uppercase" type="text" maxlength="3" wire:model="currency" required>
                    @error('currency') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2 md:col-span-2">
                    <label class="phase1-label" for="branch-address">Address</label>
                    <textarea id="branch-address" class="phase1-input min-h-20" wire:model="branchAddress" autocomplete="street-address"></textarea>
                    @error('branchAddress') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="branch-phone">Phone</label>
                    <input id="branch-phone" class="phase1-input" type="tel" wire:model="branchPhone" autocomplete="tel">
                    @error('branchPhone') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="branch-email">Branch email</label>
                    <input id="branch-email" class="phase1-input" type="email" wire:model="branchEmail" autocomplete="email">
                    @error('branchEmail') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $branchId ? 'Save branch' : 'Add branch' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('branches') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>
