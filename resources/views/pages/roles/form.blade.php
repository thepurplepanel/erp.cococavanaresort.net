<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

new #[Layout('layouts.app')] class extends Component
{
    public ?int $roleId = null;

    public string $branchName = '';

    public string $roleName = '';

    /**
     * @var array<int, array{id: int, name: string}>
     */
    public array $permissions = [];

    /**
     * @var array<int, int>
     */
    public array $selectedPermissionIds = [];

    public function mount(?Role $role = null): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('roles.view') && $user->can('roles.manage'), 403);

        $branch = $this->currentBranch($user);
        $this->branchName = $branch->name;
        $this->permissions = Permission::query()
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Permission $permission): array => [
                'id' => $permission->id,
                'name' => $permission->name,
            ])
            ->all();

        if ($role instanceof Role) {
            $role = Role::query()
                ->where('branch_id', $branch->id)
                ->where('guard_name', 'web')
                ->whereKey($role->id)
                ->firstOrFail();

            abort_if($role->name === 'Administrator', 403);

            $this->roleId = $role->id;
            $this->roleName = $role->name;
            $this->selectedPermissionIds = $role->permissions()
                ->pluck('permissions.id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }
    }

    public function createRole(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('roles.manage'), 403);
        abort_unless($this->roleId === null, 404);

        $branch = $this->currentBranch($user);
        $assignablePermissionIds = $this->assignablePermissionIds($user);
        $validated = $this->validate([
            'roleName' => [
                'required',
                'string',
                'max:255',
                Rule::unique('roles', 'name')->where('branch_id', $branch->id)->where('guard_name', 'web'),
            ],
            'selectedPermissionIds' => ['array'],
            'selectedPermissionIds.*' => ['integer', 'distinct', Rule::in($assignablePermissionIds)],
        ]);
        $permissionIds = $validated['selectedPermissionIds'] ?? [];
        $role = Role::create([
            'name' => $validated['roleName'],
            'guard_name' => 'web',
            'branch_id' => $branch->id,
        ]);
        $role->syncPermissions(
            Permission::query()
                ->where('guard_name', 'web')
                ->whereKey($permissionIds)
                ->get(),
        );

        $this->recordActivity($user, $branch, $role, 'role_created', 'Created branch role', [
            'permissions' => $role->permissions()->pluck('name')->all(),
        ]);
        session()->flash('status', 'Role created for this branch.');
        $this->redirect(route('roles'));
    }

    public function saveRolePermissions(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('roles.manage'), 403);
        abort_unless($this->roleId !== null, 404);

        $branch = $this->currentBranch($user);
        $role = Role::query()
            ->where('branch_id', $branch->id)
            ->where('guard_name', 'web')
            ->whereKey($this->roleId)
            ->firstOrFail();

        abort_if($role->name === 'Administrator', 403);

        $validated = $this->validate([
            'selectedPermissionIds' => ['array'],
            'selectedPermissionIds.*' => [
                'integer',
                'distinct',
                Rule::in($this->assignablePermissionIds($user)),
            ],
        ]);

        $permissionIds = $validated['selectedPermissionIds'] ?? [];
        $this->protectLastAdministrator($branch, $role, $user, $permissionIds);
        $role->syncPermissions(
            Permission::query()
                ->where('guard_name', 'web')
                ->whereKey($permissionIds)
                ->get(),
        );

        $this->recordActivity($user, $branch, $role, 'role_permissions_updated', 'Updated role permissions', [
            'permissions' => $role->permissions()->pluck('name')->all(),
        ]);
        session()->flash('status', 'Role permissions saved.');
        $this->redirect(route('roles'));
    }

    /**
     * @return array<int, int>
     */
    private function assignablePermissionIds(User $user): array
    {
        return $user->getAllPermissions()
            ->where('guard_name', 'web')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @param  array<int, int>  $permissionIds
     */
    private function protectLastAdministrator(Branch $branch, Role $role, User $user, array $permissionIds): void
    {
        $branchManagePermissionId = Permission::query()
            ->where('guard_name', 'web')
            ->where('name', 'branches.manage')
            ->value('id');

        if (
            $branchManagePermissionId === null
            || in_array((int) $branchManagePermissionId, $permissionIds, true)
            || ! $role->users()->whereKey($user->id)->exists()
            || ! $user->can('branches.manage')
        ) {
            return;
        }

        $anotherAdministratorExists = $branch->users()
            ->where('users.id', '!=', $user->id)
            ->get()
            ->contains(fn (User $member): bool => $member->can('branches.manage'));

        if (! $anotherAdministratorExists) {
            throw ValidationException::withMessages([
                'selectedPermissionIds' => 'Keep at least one branch administrator assigned.',
            ]);
        }
    }

    private function currentBranch(User $user): Branch
    {
        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function recordActivity(
        User $actor,
        Branch $branch,
        Role $role,
        string $event,
        string $description,
        array $properties,
    ): void {
        activity('branch-access')
            ->causedBy($actor)
            ->performedOn($role)
            ->event($event)
            ->withProperties($properties)
            ->tap(function (ActivityContract $activity) use ($branch): void {
                $activity->branch_id = $branch->id;
            })
            ->log($description);
    }
};
?>

<div class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · ACCESS</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $roleId ? 'Edit role permissions' : 'Create a role' }}</h2>
        <p class="text-sm leading-6 text-muted">Role permissions apply to {{ $branchName }} only.</p>
    </section>

    <section class="phase1-card flex flex-col gap-5">
        @if ($roleId)
            <div class="flex flex-col gap-1">
                <h3 class="text-lg font-semibold text-ink">{{ $roleName }}</h3>
                <p class="text-sm text-muted">Select only the permissions you want this role to have.</p>
            </div>
            <form wire:submit="saveRolePermissions" class="flex flex-col gap-5">
                <fieldset class="flex flex-col gap-4">
                    <legend class="phase1-label">Permissions</legend>
                    <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                        @foreach ($permissions as $permission)
                            <label wire:key="role-permission-{{ $permission['id'] }}" class="flex items-start gap-3 rounded-xl border border-border p-3 text-sm text-ink">
                                <input class="mt-0.5 size-4 accent-brand" type="checkbox" value="{{ $permission['id'] }}" wire:model="selectedPermissionIds">
                                <span class="flex flex-col gap-0.5">
                                    <span class="font-medium">{{ \Illuminate\Support\Str::headline($permission['name']) }}</span>
                                    <span class="font-mono text-xs text-muted">{{ $permission['name'] }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                    @error('selectedPermissionIds.*') <p class="phase1-error">{{ $message }}</p> @enderror
                    @error('selectedPermissionIds') <p class="phase1-error">{{ $message }}</p> @enderror
                </fieldset>
                <div class="flex flex-wrap gap-2">
                    <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="saveRolePermissions">Save permissions</button>
                    <a class="phase1-button phase1-button-secondary" href="{{ route('roles') }}">Cancel</a>
                </div>
            </form>
        @else
            <form wire:submit="createRole" class="flex flex-col gap-5">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="role-name">Role name</label>
                    <input id="role-name" class="phase1-input max-w-xl" type="text" wire:model="roleName" placeholder="Front desk" required>
                    @error('roleName') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <fieldset class="flex flex-col gap-4">
                    <legend class="phase1-label">Permissions</legend>
                    @if ($permissions !== [])
                        <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                            @foreach ($permissions as $permission)
                                <label wire:key="new-role-permission-{{ $permission['id'] }}" class="flex items-start gap-3 rounded-xl border border-border p-3 text-sm text-ink">
                                    <input class="mt-0.5 size-4 accent-brand" type="checkbox" value="{{ $permission['id'] }}" wire:model="selectedPermissionIds">
                                    <span class="flex flex-col gap-0.5">
                                        <span class="font-medium">{{ \Illuminate\Support\Str::headline($permission['name']) }}</span>
                                        <span class="font-mono text-xs text-muted">{{ $permission['name'] }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    @else
                        <p class="text-sm text-muted">No permission definitions are available. Run the Phase 1 permission seeder first.</p>
                    @endif
                    @error('selectedPermissionIds.*') <p class="phase1-error">{{ $message }}</p> @enderror
                </fieldset>
                <div class="flex flex-wrap gap-2">
                    <button class="phase1-button phase1-button-primary" type="submit" @disabled($permissions === []) wire:loading.attr="disabled" wire:target="createRole">Create role</button>
                    <a class="phase1-button phase1-button-secondary" href="{{ route('roles') }}">Cancel</a>
                </div>
            </form>
        @endif
    </section>
</div>
