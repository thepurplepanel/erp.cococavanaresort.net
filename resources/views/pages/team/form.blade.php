<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

new #[Layout('layouts.app')] class extends Component
{
    public ?int $memberId = null;

    public string $branchName = '';

    public string $name = '';

    public string $email = '';

    public string $existingEmail = '';

    public string $roleId = '';

    public string $newName = '';

    public string $newEmail = '';

    public string $password = '';

    public string $password_confirmation = '';

    public ?int $newRoleId = null;

    /**
     * @var array<int, int>
     */
    public array $selectedRoleIds = [];

    /**
     * @var array<int, array{id: int, name: string}>
     */
    public array $roles = [];

    public function mount(?User $member = null): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $this->currentBranch($user);
        $this->branchName = $branch->name;
        $this->loadRoles($branch);

        $this->withBranchContext($branch, function () use ($user): void {
            abort_unless($user->can('users.view') && $user->can('users.manage'), 403);
        });

        if ($member instanceof User) {
            $member = $branch->users()->whereKey($member->id)->firstOrFail();
            $this->memberId = $member->id;
            $this->name = $member->name;
            $this->email = $member->email;
            $this->selectedRoleIds = $this->withBranchContext(
                $branch,
                fn (): array => $member->roles()->pluck('roles.id')->map(fn ($id): int => (int) $id)->all(),
            );
        }
    }

    public function createMember(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $this->currentBranch($user);

        $this->withBranchContext($branch, function () use ($user, $branch): void {
            abort_unless($user->can('users.manage'), 403);

            $validated = $this->validate([
                'newName' => ['required', 'string', 'max:255'],
                'newEmail' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
                'password' => ['required', 'string', 'min:12', 'confirmed'],
                'newRoleId' => ['required', 'integer'],
            ]);
            $role = Role::query()
                ->where('branch_id', $branch->id)
                ->where('guard_name', 'web')
                ->whereKey($validated['newRoleId'])
                ->first();

            if (! $role instanceof Role) {
                throw ValidationException::withMessages([
                    'newRoleId' => 'Choose a role available to this branch.',
                ]);
            }

            $member = DB::transaction(function () use ($branch, $validated, $role): User {
                $member = User::create([
                    'name' => $validated['newName'],
                    'email' => $validated['newEmail'],
                    'password' => $validated['password'],
                ]);
                $branch->users()->attach($member);
                $member->switchToBranch($branch);
                $member->assignRole($role);

                return $member;
            });

            $this->recordActivity($user, $branch, $member, 'member_created', 'Created branch account', [
                'role' => $role->name,
            ]);
        });

        $this->reset(['newName', 'newEmail', 'newRoleId', 'password', 'password_confirmation']);
        session()->flash('status', 'Account created and added to this branch. Share the initial password privately.');
        $this->redirect(route('team'));
    }

    public function addMember(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $this->currentBranch($user);

        $this->withBranchContext($branch, function () use ($user, $branch): void {
            abort_unless($user->can('users.manage'), 403);

            $validated = $this->validate([
                'existingEmail' => ['required', 'email', 'exists:users,email'],
                'roleId' => [
                    'required',
                    'integer',
                    Rule::exists('roles', 'id')
                        ->where('branch_id', $branch->id)
                        ->where('guard_name', 'web'),
                ],
            ]);
            $member = User::query()->where('email', $validated['existingEmail'])->firstOrFail();

            if ($branch->users()->whereKey($member->id)->exists()) {
                throw ValidationException::withMessages([
                    'existingEmail' => 'This account already has access to the current branch.',
                ]);
            }

            $role = Role::query()
                ->where('branch_id', $branch->id)
                ->where('guard_name', 'web')
                ->whereKey($validated['roleId'])
                ->firstOrFail();

            DB::transaction(function () use ($branch, $member, $role): void {
                $branch->users()->attach($member);
                $member->assignRole($role);
            });

            $this->recordActivity($user, $branch, $member, 'member_added', 'Added member to branch', [
                'roles' => [$role->name],
            ]);
        });

        session()->flash('status', 'Team member added to this branch.');
        $this->redirect(route('team'));
    }

    public function saveMemberRoles(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);
        abort_unless($this->memberId !== null, 404);

        $branch = $this->currentBranch($user);

        $this->withBranchContext($branch, function () use ($user, $branch): void {
            abort_unless($user->can('users.manage'), 403);

            $validated = $this->validate([
                'selectedRoleIds' => ['array'],
                'selectedRoleIds.*' => [
                    'integer',
                    'distinct',
                    Rule::exists('roles', 'id')
                        ->where('branch_id', $branch->id)
                        ->where('guard_name', 'web'),
                ],
            ]);
            $member = $branch->users()->whereKey($this->memberId)->firstOrFail();
            $roles = Role::query()
                ->where('branch_id', $branch->id)
                ->where('guard_name', 'web')
                ->whereIn('id', $validated['selectedRoleIds'] ?? [])
                ->get();

            if ($roles->count() !== count($validated['selectedRoleIds'])) {
                throw ValidationException::withMessages([
                    'selectedRoleIds' => 'One or more selected roles are not available to this branch.',
                ]);
            }

            $this->protectLastAdministrator($branch, $member, $roles);

            DB::transaction(function () use ($member, $roles): void {
                $member->syncRoles($roles);
                $member->syncPermissions([]);
            });

            $this->recordActivity($user, $branch, $member, 'member_roles_updated', 'Updated member branch roles', [
                'roles' => $roles->pluck('name')->all(),
            ]);
        });

        session()->flash('status', 'Team member access updated.');
        $this->redirect(route('team'));
    }

    private function loadRoles(Branch $branch): void
    {
        $this->roles = $this->withBranchContext(
            $branch,
            fn (): array => Role::query()
                ->where('branch_id', $branch->id)
                ->where('guard_name', 'web')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Role $role): array => ['id' => $role->id, 'name' => $role->name])
                ->all(),
        );
    }

    private function currentBranch(User $user): Branch
    {
        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }

    private function withBranchContext(Branch $branch, \Closure $callback): mixed
    {
        $permissionRegistrar = app(PermissionRegistrar::class);
        $previousBranchId = $permissionRegistrar->getPermissionsTeamId();
        $permissionRegistrar->setPermissionsTeamId($branch->id);

        try {
            return $callback();
        } finally {
            $permissionRegistrar->setPermissionsTeamId($previousBranchId);
        }
    }

    private function recordActivity(
        User $actor,
        Branch $branch,
        User $member,
        string $event,
        string $description,
        array $properties = [],
    ): void {
        activity('branch-access')
            ->causedBy($actor)
            ->performedOn($member)
            ->event($event)
            ->withProperties($properties)
            ->tap(function (ActivityContract $activity) use ($branch): void {
                $activity->branch_id = $branch->id;
            })
            ->log($description);
    }

    /**
     * @param  Collection<int, Role>  $selectedRoles
     */
    private function protectLastAdministrator(Branch $branch, User $member, Collection $selectedRoles): void
    {
        if (! $member->can('branches.manage')) {
            return;
        }

        if ($selectedRoles->contains(fn (Role $role): bool => $role->hasPermissionTo('branches.manage'))) {
            return;
        }

        $anotherAdministratorExists = $branch->users()
            ->where('users.id', '!=', $member->id)
            ->get()
            ->contains(fn (User $otherMember): bool => $otherMember->can('branches.manage'));

        if (! $anotherAdministratorExists) {
            throw ValidationException::withMessages([
                'memberId' => 'Keep at least one branch administrator assigned.',
            ]);
        }
    }
};
?>

<div class="mx-auto flex w-full max-w-3xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · ACCESS</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $memberId ? 'Edit team member access' : 'Add team member' }}</h2>
        <p class="text-sm leading-6 text-muted">Manage access to {{ $branchName }} only.</p>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    @if ($memberId)
        <section class="phase1-card">
            <div class="mb-5 flex flex-col gap-1">
                <h3 class="text-lg font-semibold text-ink">{{ $name }}</h3>
                <p class="text-sm text-muted">{{ $email }}</p>
            </div>
            <form wire:submit="saveMemberRoles" class="flex flex-col gap-4">
                <fieldset class="flex flex-col gap-3">
                    <legend class="phase1-label mb-1">Branch roles</legend>
                    @foreach ($roles as $role)
                        <label wire:key="member-role-{{ $role['id'] }}" class="flex items-start gap-3 rounded-xl border border-border p-3">
                            <input class="mt-1 accent-brand" type="checkbox" value="{{ $role['id'] }}" wire:model="selectedRoleIds">
                            <span class="flex flex-col gap-1">
                                <span class="text-sm font-semibold text-ink">{{ $role['name'] }}</span>
                                <span class="text-xs text-muted">Grants this role's permissions for {{ $branchName }}.</span>
                            </span>
                        </label>
                    @endforeach
                    @error('selectedRoleIds') <p class="phase1-error">{{ $message }}</p> @enderror
                    @error('memberId') <p class="phase1-error">{{ $message }}</p> @enderror
                </fieldset>
                <div class="flex flex-wrap gap-2">
                    <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="saveMemberRoles">Save access</button>
                    <a class="phase1-button phase1-button-secondary" href="{{ route('team') }}">Cancel</a>
                </div>
            </form>
        </section>
    @else
        <section class="phase1-card">
            <form wire:submit="createMember" class="flex flex-col gap-4">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="member-name">Name</label>
                    <input id="member-name" class="phase1-input" type="text" wire:model="newName" required>
                    @error('newName') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="member-email">Email</label>
                    <input id="member-email" class="phase1-input" type="email" wire:model="newEmail" required>
                    @error('newEmail') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="member-role">Branch role</label>
                    <select id="member-role" class="phase1-input" wire:model="newRoleId" required>
                        <option value="">Select a role</option>
                        @foreach ($roles as $role)
                            <option value="{{ $role['id'] }}">{{ $role['name'] }}</option>
                        @endforeach
                    </select>
                    @error('newRoleId') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="member-password">Password</label>
                        <input id="member-password" class="phase1-input" type="password" wire:model="password" required autocomplete="new-password">
                        @error('password') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="member-password-confirmation">Confirm password</label>
                        <input id="member-password-confirmation" class="phase1-input" type="password" wire:model="password_confirmation" required autocomplete="new-password">
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="createMember">Add member</button>
                    <a class="phase1-button phase1-button-secondary" href="{{ route('team') }}">Cancel</a>
                </div>
            </form>
        </section>

        <section class="phase1-card flex flex-col gap-4">
            <div class="flex flex-col gap-1">
                <h3 class="text-lg font-semibold text-ink">Add an existing account</h3>
                <p class="text-sm text-muted">Give an existing user access to this branch without creating another account.</p>
            </div>
            <form wire:submit="addMember" class="flex flex-col gap-4">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="existing-member-email">Email</label>
                    <input id="existing-member-email" class="phase1-input" type="email" wire:model="existingEmail" required>
                    @error('existingEmail') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="existing-member-role">Branch role</label>
                    <select id="existing-member-role" class="phase1-input" wire:model="roleId" required>
                        <option value="">Select a role</option>
                        @foreach ($roles as $role)
                            <option value="{{ $role['id'] }}">{{ $role['name'] }}</option>
                        @endforeach
                    </select>
                    @error('roleId') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <button class="phase1-button phase1-button-secondary w-fit" type="submit" @disabled($roles === []) wire:loading.attr="disabled" wire:target="addMember">Add to branch</button>
            </form>
        </section>
    @endif
</div>
