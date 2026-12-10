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
    public int $currentBranchId = 0;

    public string $branchName = '';

    public string $email = '';

    public string $roleId = '';

    public string $newName = '';

    public string $newEmail = '';

    public string $newRoleId = '';

    public string $password = '';

    public string $password_confirmation = '';

    /**
     * @var array<int, array{id: int, name: string}>
     */
    public array $roles = [];

    /**
     * @var array<int, array{
     *     id: int,
     *     name: string,
     *     email: string,
     *     roles: array<int, string>,
     *     is_current_user: bool,
     *     can_manage: bool
     * }>
     */
    public array $members = [];

    /**
     * @var array<int, array<int, int>>
     */
    public array $roleSelections = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $this->currentBranch($user);

        $this->withBranchContext($branch, function () use ($user): void {
            abort_unless($user->can('users.view'), 403);

            $this->loadTeam($user);
        });
    }

    public function addMember(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $this->currentBranch($user);

        $this->withBranchContext($branch, function () use ($user, $branch): void {
            abort_unless($user->can('users.manage'), 403);

            $validated = $this->validate([
                'email' => ['required', 'email', 'exists:users,email'],
                'roleId' => [
                    'required',
                    'integer',
                    Rule::exists('roles', 'id')
                        ->where('branch_id', $branch->id)
                        ->where('guard_name', 'web'),
                ],
            ]);
            $member = User::query()->where('email', $validated['email'])->firstOrFail();

            if ($branch->users()->whereKey($member->id)->exists()) {
                throw ValidationException::withMessages([
                    'email' => 'This account already has access to the current branch.',
                ]);
            }

            $role = Role::query()
                ->where('branch_id', $branch->id)
                ->whereKey($validated['roleId'])
                ->firstOrFail();

            DB::transaction(function () use ($branch, $member, $role): void {
                $branch->users()->attach($member);
                $member->assignRole($role);
            });

            $this->recordActivity($user, $branch, $member, 'member_added', 'Added member to branch', [
                'roles' => [$role->name],
            ]);
            $this->reset(['email', 'roleId']);
            $this->loadTeam($user);
            session()->flash('status', 'Team member added to this branch.');
        });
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
                'newRoleId' => [
                    'required',
                    'integer',
                    Rule::exists('roles', 'id')
                        ->where('branch_id', $branch->id)
                        ->where('guard_name', 'web'),
                ],
                'password' => ['required', 'string', 'min:12', 'confirmed'],
            ]);
            $role = Role::query()
                ->where('branch_id', $branch->id)
                ->whereKey($validated['newRoleId'])
                ->firstOrFail();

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
                'roles' => [$role->name],
            ]);
            $this->reset(['newName', 'newEmail', 'newRoleId', 'password', 'password_confirmation']);
            $this->loadTeam($user);
            session()->flash('status', 'Account created and added to this branch. Share the initial password privately.');
        });
    }

    public function saveMemberRoles(int $memberId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $this->currentBranch($user);

        $this->withBranchContext($branch, function () use ($user, $branch, $memberId): void {
            abort_unless($user->can('users.manage'), 403);

            $validated = $this->validate([
                "roleSelections.{$memberId}" => ['array'],
                "roleSelections.{$memberId}.*" => [
                    'integer',
                    Rule::exists('roles', 'id')
                        ->where('branch_id', $branch->id)
                        ->where('guard_name', 'web'),
                ],
            ]);
            $member = $branch->users()->whereKey($memberId)->firstOrFail();
            $roleIds = $validated['roleSelections'][$memberId] ?? [];
            $selectedRoles = Role::query()
                ->where('branch_id', $branch->id)
                ->whereKey($roleIds)
                ->get();

            $this->protectLastAdministrator($branch, $member, $selectedRoles);
            $member->syncRoles($selectedRoles);

            $this->recordActivity($user, $branch, $member, 'member_roles_updated', 'Updated member roles', [
                'roles' => $selectedRoles->pluck('name')->all(),
            ]);
            $this->loadTeam($user);
            session()->flash('status', 'Team member access updated.');
        });
    }

    public function removeMember(int $memberId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        if ($memberId === $user->id) {
            throw ValidationException::withMessages([
                'email' => 'You cannot remove your own access from the active branch.',
            ]);
        }

        $branch = $this->currentBranch($user);

        $this->withBranchContext($branch, function () use ($user, $branch, $memberId): void {
            abort_unless($user->can('users.manage'), 403);

            $member = $branch->users()->whereKey($memberId)->firstOrFail();
            $this->protectLastAdministrator($branch, $member, collect());

            DB::transaction(function () use ($branch, $member): void {
                $member->syncRoles([]);
                $member->syncPermissions([]);

                if ($member->current_branch_id === $branch->id) {
                    $member->forceFill(['current_branch_id' => null])->save();
                }

                $branch->users()->detach($member);
            });

            $this->recordActivity($user, $branch, $member, 'member_removed', 'Removed member from branch');
            $this->loadTeam($user);
            session()->flash('status', 'Team member access removed.');
        });
    }

    private function loadTeam(User $user): void
    {
        $branch = $this->currentBranch($user);
        $this->branchName = $branch->name;
        $this->currentBranchId = $branch->id;
        $this->roles = Role::query()
            ->where('branch_id', $branch->id)
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Role $role): array => ['id' => $role->id, 'name' => $role->name])
            ->all();
        $this->members = $branch->users()
            ->with('roles')
            ->orderBy('users.name')
            ->get()
            ->map(fn (User $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'roles' => $member->roles->pluck('name')->all(),
                'is_current_user' => $member->is($user),
                'can_manage' => $member->can('branches.manage'),
            ])
            ->all();
        $this->roleSelections = $branch->users()
            ->with('roles:id,name')
            ->get()
            ->mapWithKeys(fn (User $member): array => [
                $member->id => $member->roles->pluck('id')->map(fn ($roleId): int => (int) $roleId)->all(),
            ])
            ->all();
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

    /**
     * @param  array<string, mixed>  $properties
     */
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

        $keepsAdministration = $selectedRoles->contains(
            fn (Role $role): bool => $role->hasPermissionTo('branches.manage'),
        );

        if ($keepsAdministration) {
            return;
        }

        $anotherAdministratorExists = $branch->users()
            ->where('users.id', '!=', $member->id)
            ->get()
            ->contains(fn (User $otherMember): bool => $otherMember->can('branches.manage'));

        if (! $anotherAdministratorExists) {
            throw ValidationException::withMessages([
                'roleSelections.'.$member->id => 'Keep at least one branch administrator assigned.',
            ]);
        }
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · ACCESS</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">Team members</h2>
        <p class="text-sm leading-6 text-muted">Manage who can access {{ $branchName }} and which branch roles they hold.</p>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    @can('users.manage')
        <section class="phase1-card flex flex-col gap-5" aria-labelledby="create-member-title">
            <div class="flex flex-col gap-1">
                <h3 id="create-member-title" class="text-lg font-semibold text-ink">Create a staff account</h3>
                <p class="text-sm text-muted">The new account will be assigned to {{ $branchName }} and start with the selected role.</p>
            </div>
            <form wire:submit="createMember" class="flex flex-col gap-4">
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="new-member-name">Full name</label>
                        <input id="new-member-name" class="phase1-input" type="text" wire:model="newName" autocomplete="name" required>
                        @error('newName') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="new-member-email">Email</label>
                        <input id="new-member-email" class="phase1-input" type="email" wire:model="newEmail" autocomplete="email" required>
                        @error('newEmail') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="new-member-role">Starting role</label>
                        <select id="new-member-role" class="phase1-input" wire:model="newRoleId" required>
                            <option value="">Select a role</option>
                            @foreach ($roles as $role)
                                <option value="{{ $role['id'] }}">{{ $role['name'] }}</option>
                            @endforeach
                        </select>
                        @error('newRoleId') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="hidden xl:block"></div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="new-member-password">Initial password</label>
                        <input id="new-member-password" class="phase1-input" type="password" wire:model="password" autocomplete="new-password" required>
                        @error('password') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="new-member-password-confirmation">Confirm password</label>
                        <input id="new-member-password-confirmation" class="phase1-input" type="password" wire:model="password_confirmation" autocomplete="new-password" required>
                    </div>
                </div>
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-xs leading-5 text-muted">Use at least 12 characters. Share the initial password through a private channel.</p>
                    <button class="phase1-button phase1-button-primary w-fit" type="submit" @disabled($roles === []) wire:loading.attr="disabled" wire:target="createMember">
                        <span wire:loading.remove wire:target="createMember">Create account</span>
                        <span wire:loading wire:target="createMember">Creating…</span>
                    </button>
                </div>
            </form>
        </section>

        <section class="phase1-card flex flex-col gap-5" aria-labelledby="add-member-title">
            <div class="flex flex-col gap-1">
                <h3 id="add-member-title" class="text-lg font-semibold text-ink">Add an existing account</h3>
                <p class="text-sm text-muted">Assign a user account to this branch and give them a starting role.</p>
            </div>
            <form wire:submit="addMember" class="grid grid-cols-1 items-end gap-4 md:grid-cols-[1fr_1fr_auto]">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="member-email">Account email</label>
                    <input id="member-email" class="phase1-input" type="email" wire:model="email" autocomplete="email" required>
                    @error('email') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="member-role">Starting role</label>
                    <select id="member-role" class="phase1-input" wire:model="roleId" required>
                        <option value="">Select a role</option>
                        @foreach ($roles as $role)
                            <option value="{{ $role['id'] }}">{{ $role['name'] }}</option>
                        @endforeach
                    </select>
                    @error('roleId') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <button class="phase1-button phase1-button-primary" type="submit" @disabled($roles === [])>Add to branch</button>
            </form>
            @if ($roles === [])
                <p class="text-sm text-muted">Create a branch role before adding team members.</p>
            @endif
        </section>
    @endcan

    <section class="phase1-card flex flex-col gap-5" aria-labelledby="members-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="members-title" class="text-lg font-semibold text-ink">Branch access</h3>
                <p class="text-sm text-muted">Membership and role assignments are isolated to the active branch.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($members) }} members</span>
        </div>

        @if ($members !== [])
            <div class="flex flex-col divide-y divide-border">
                @foreach ($members as $member)
                    <article wire:key="member-{{ $member['id'] }}" class="flex flex-col gap-4 py-4 first:pt-0 last:pb-0 lg:flex-row lg:items-center lg:justify-between">
                        <div class="flex min-w-0 items-center gap-3">
                            <span class="grid size-10 shrink-0 place-items-center rounded-full bg-brand-soft text-sm font-semibold text-brand">{{ \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($member['name'], 0, 1)) }}</span>
                            <div class="flex min-w-0 flex-col gap-1">
                                <span class="flex flex-wrap items-center gap-2 font-medium text-ink">
                                    <span class="truncate">{{ $member['name'] }} @if ($member['is_current_user']) <span class="text-xs font-normal text-muted">(you)</span> @endif</span>
                                    @if ($member['can_manage'])
                                        <span class="rounded-full bg-brand-soft px-2 py-0.5 text-xs font-medium text-brand">Branch admin</span>
                                    @endif
                                </span>
                                <span class="truncate text-sm text-muted">{{ $member['email'] }}</span>
                            </div>
                        </div>

                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                            <div class="flex flex-wrap gap-2">
                                @forelse ($member['roles'] as $roleName)
                                    <span class="rounded-full border border-border px-2.5 py-1 text-xs font-medium text-muted">{{ $roleName }}</span>
                                @empty
                                    <span class="rounded-full bg-day-soft px-2.5 py-1 text-xs font-medium text-day">No role assigned</span>
                                @endforelse
                            </div>
                            @can('users.manage')
                                <form wire:submit="saveMemberRoles({{ $member['id'] }})" class="flex items-center gap-2">
                                    <select aria-label="Roles for {{ $member['name'] }}" class="phase1-input min-w-40 py-2" wire:model="roleSelections.{{ $member['id'] }}" multiple size="2">
                                        @foreach ($roles as $role)
                                            <option value="{{ $role['id'] }}">{{ $role['name'] }}</option>
                                        @endforeach
                                    </select>
                                    <button class="phase1-button phase1-button-secondary px-3 py-2" type="submit">Save roles</button>
                                </form>
                                @if (! $member['is_current_user'])
                                    <button class="phase1-button rounded-xl px-3 py-2 text-sm font-semibold text-danger transition hover:bg-danger/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-danger" type="button" wire:click="removeMember({{ $member['id'] }})" wire:confirm="Remove this member from {{ $branchName }}?">
                                        Remove
                                    </button>
                                @endif
                            @endcan
                        </div>
                        @error('roleSelections.'.$member['id']) <p class="phase1-error">{{ $message }}</p> @enderror
                    </article>
                @endforeach
            </div>
        @else
            <div class="rounded-xl border border-dashed border-border bg-app px-5 py-10 text-center">
                <p class="font-semibold text-ink">No members found</p>
                <p class="mt-1 text-sm text-muted">Add an existing account to start building this branch team.</p>
            </div>
        @endif
    </section>
</div>
