<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

new #[Layout('layouts.app')] class extends Component
{
    public string $branchName = '';

    public string $newRoleName = '';

    /**
     * @var array<int, array{id: int, name: string}>
     */
    public array $permissions = [];

    /**
     * @var array<int, array{id: int, name: string, permission_ids: array<int, int>, permission_names: array<int, string>, member_count: int}>
     */
    public array $roles = [];

    /**
     * @var array<int, int>
     */
    public array $newRolePermissions = [];

    /**
     * @var array<int, array<int, int>>
     */
    public array $rolePermissions = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('roles.view'), 403);

        $this->loadRoles($user);
    }

    public function createRole(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('roles.manage'), 403);

        $branch = $this->currentBranch($user);
        $assignablePermissionIds = $this->assignablePermissionIds($user);
        $validated = $this->validate([
            'newRoleName' => [
                'required',
                'string',
                'max:255',
                Rule::unique('roles', 'name')->where('branch_id', $branch->id)->where('guard_name', 'web'),
            ],
            'newRolePermissions' => ['array'],
            'newRolePermissions.*' => ['integer', Rule::in($assignablePermissionIds)],
        ]);

        $role = Role::create([
            'name' => $validated['newRoleName'],
            'guard_name' => 'web',
            'branch_id' => $branch->id,
        ]);
        $role->syncPermissions(
            Permission::query()
                ->where('guard_name', 'web')
                ->whereKey($validated['newRolePermissions'] ?? [])
                ->get(),
        );

        $this->recordActivity(
            $user,
            $branch,
            $role,
            'role_created',
            'Created branch role',
            ['permissions' => $role->permissions()->pluck('name')->all()],
        );
        $this->reset(['newRoleName', 'newRolePermissions']);
        $this->loadRoles($user);
        session()->flash('status', 'Role created for this branch.');
    }

    public function saveRolePermissions(int $roleId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('roles.manage'), 403);

        $branch = $this->currentBranch($user);
        $role = Role::query()
            ->where('branch_id', $branch->id)
            ->where('guard_name', 'web')
            ->whereKey($roleId)
            ->firstOrFail();

        abort_if($role->name === 'Administrator', 403);

        $validated = $this->validate([
            "rolePermissions.{$roleId}" => ['array'],
            "rolePermissions.{$roleId}.*" => [
                'integer',
                Rule::in($this->assignablePermissionIds($user)),
            ],
        ]);

        $permissionIds = $validated['rolePermissions'][$roleId] ?? [];
        $this->protectLastAdministrator($branch, $role, $user, $permissionIds);
        $role->syncPermissions(
            Permission::query()
                ->where('guard_name', 'web')
                ->whereKey($permissionIds)
                ->get(),
        );

        $this->recordActivity(
            $user,
            $branch,
            $role,
            'role_permissions_updated',
            'Updated role permissions',
            ['permissions' => $role->permissions()->pluck('name')->all()],
        );
        $this->loadRoles($user);
        session()->flash('status', 'Role permissions saved.');
    }

    private function loadRoles(User $user): void
    {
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

        $roles = Role::query()
            ->where('branch_id', $branch->id)
            ->where('guard_name', 'web')
            ->with(['permissions:id,name'])
            ->withCount('users')
            ->orderBy('name')
            ->get();

        $this->roles = $roles->map(fn (Role $role): array => [
            'id' => $role->id,
            'name' => $role->name,
            'permission_ids' => $role->permissions->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            'permission_names' => $role->permissions->pluck('name')->all(),
            'member_count' => $role->users_count,
        ])->all();

        $this->rolePermissions = $roles
            ->reject(fn (Role $role): bool => $role->name === 'Administrator')
            ->mapWithKeys(fn (Role $role): array => [
                $role->id => $role->permissions->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            ])
            ->all();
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
            throw \Illuminate\Validation\ValidationException::withMessages([
                'rolePermissions.'.$role->id => 'Keep at least one branch administrator assigned.',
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

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · ACCESS</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">Roles &amp; permissions</h2>
        <p class="text-sm leading-6 text-muted">Create roles and assign only the permissions available to your account in {{ $branchName }}.</p>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    @can('roles.manage')
        <section class="phase1-card flex flex-col gap-5" aria-labelledby="create-role-title">
            <div class="flex flex-col gap-1">
                <h3 id="create-role-title" class="text-lg font-semibold text-ink">Create a role</h3>
                <p class="text-sm text-muted">Permissions are scoped to this branch and do not carry over to another location.</p>
            </div>
            <form wire:submit="createRole" class="flex flex-col gap-5">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="role-name">Role name</label>
                    <input id="role-name" class="phase1-input max-w-xl" type="text" wire:model="newRoleName" placeholder="Front desk" required>
                    @error('newRoleName') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>

                <fieldset class="flex flex-col gap-4">
                    <legend class="phase1-label">Permissions</legend>
                    @if ($permissions !== [])
                        <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                            @foreach ($permissions as $permission)
                                <label wire:key="new-permission-{{ $permission['id'] }}" class="flex items-start gap-3 rounded-xl border border-border p-3 text-sm text-ink">
                                    <input class="mt-0.5 size-4 accent-brand" type="checkbox" value="{{ $permission['id'] }}" wire:model="newRolePermissions">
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
                    @error('newRolePermissions.*') <p class="phase1-error">{{ $message }}</p> @enderror
                </fieldset>

                <button class="phase1-button phase1-button-primary w-fit" type="submit" @disabled($permissions === [])>Create role</button>
            </form>
        </section>
    @endcan

    <section class="flex flex-col gap-4" aria-labelledby="role-list-title">
        <div class="flex items-end justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="role-list-title" class="text-lg font-semibold text-ink">Branch roles</h3>
                <p class="text-sm text-muted">Changes here affect access to this branch only.</p>
            </div>
            <span class="rounded-full border border-border bg-surface px-3 py-1 text-xs font-medium text-muted">{{ count($roles) }} roles</span>
        </div>

        @forelse ($roles as $role)
            <article wire:key="role-{{ $role['id'] }}" class="phase1-card flex flex-col gap-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div class="flex flex-col gap-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h4 class="text-base font-semibold text-ink">{{ $role['name'] }}</h4>
                            @if ($role['name'] === 'Administrator')
                                <span class="rounded-full bg-brand-soft px-2.5 py-1 text-xs font-medium text-brand">Protected</span>
                            @endif
                        </div>
                        <p class="text-sm text-muted">{{ $role['member_count'] }} assigned {{ \Illuminate\Support\Str::plural('member', $role['member_count']) }} · {{ count($role['permission_ids']) }} permissions</p>
                    </div>
                    @if ($role['name'] !== 'Administrator' && auth()->user()?->can('roles.manage'))
                        <button class="phase1-button phase1-button-secondary w-fit" type="submit" form="role-permissions-{{ $role['id'] }}">Save permissions</button>
                    @endif
                </div>

                @if ($role['name'] === 'Administrator')
                    <div class="flex flex-wrap gap-2">
                        @foreach ($role['permission_names'] as $permissionName)
                            <span class="rounded-full border border-border px-2.5 py-1 text-xs font-mono text-muted">{{ $permissionName }}</span>
                        @endforeach
                    </div>
                @elseif (auth()->user()?->can('roles.manage'))
                    <form id="role-permissions-{{ $role['id'] }}" wire:submit="saveRolePermissions({{ $role['id'] }})" class="flex flex-col gap-4">
                        <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                            @foreach ($permissions as $permission)
                                <label wire:key="role-{{ $role['id'] }}-permission-{{ $permission['id'] }}" class="flex items-start gap-3 rounded-xl border border-border p-3 text-sm text-ink">
                                    <input class="mt-0.5 size-4 accent-brand" type="checkbox" value="{{ $permission['id'] }}" wire:model="rolePermissions.{{ $role['id'] }}">
                                    <span class="flex flex-col gap-0.5">
                                        <span class="font-medium">{{ \Illuminate\Support\Str::headline($permission['name']) }}</span>
                                        <span class="font-mono text-xs text-muted">{{ $permission['name'] }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        @error('rolePermissions.'.$role['id']) <p class="phase1-error">{{ $message }}</p> @enderror
                    </form>
                @else
                    <div class="flex flex-wrap gap-2">
                        @foreach ($role['permission_names'] as $permissionName)
                            <span class="rounded-full border border-border px-2.5 py-1 text-xs font-mono text-muted">{{ $permissionName }}</span>
                        @endforeach
                    </div>
                @endif
            </article>
        @empty
            <div class="phase1-card py-10 text-center">
                <p class="font-semibold text-ink">No roles configured</p>
                <p class="mt-1 text-sm text-muted">Create a role to define branch-specific access.</p>
            </div>
        @endforelse
    </section>
</div>
