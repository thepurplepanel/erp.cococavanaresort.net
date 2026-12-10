<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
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

    /**
     * @var array<int, array{id: int, name: string, email: string, roles: array<int, string>, is_current_user: bool, can_manage: bool}>
     */
    public array $members = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('users.view'), 403);

        $this->loadTeam($user);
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

            \Illuminate\Support\Facades\DB::transaction(function () use ($branch, $member): void {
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
        $this->members = $this->withBranchContext($branch, fn (): array => $branch->users()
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
            ->all());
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

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · ACCESS</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Team members</h2>
            <p class="text-sm leading-6 text-muted">Manage who can access {{ $branchName }} and which branch roles they hold.</p>
        </div>
        @can('users.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('team.create') }}">Add team member</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="team-list-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="team-list-title" class="text-lg font-semibold text-ink">Assigned team</h3>
                <p class="text-sm text-muted">Changes to roles affect access to this branch only.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-semibold text-brand">{{ count($members) }} members</span>
        </div>

        @forelse ($members as $member)
            <article wire:key="member-{{ $member['id'] }}" class="flex flex-col gap-4 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex min-w-0 flex-col gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <h4 class="font-semibold text-ink">{{ $member['name'] }}</h4>
                        @if ($member['is_current_user'])
                            <span class="rounded-full bg-brand-soft px-2.5 py-1 text-xs font-medium text-brand">You</span>
                        @endif
                        @if ($member['can_manage'])
                            <span class="rounded-full border border-border px-2.5 py-1 text-xs font-medium text-muted">Administrator</span>
                        @endif
                    </div>
                    <p class="text-sm text-muted">{{ $member['email'] }}</p>
                    <p class="text-xs text-muted">{{ $member['roles'] ? implode(' · ', $member['roles']) : 'No roles assigned' }}</p>
                </div>
                <div class="flex shrink-0 flex-wrap gap-2">
                    @can('users.manage')
                        <a class="phase1-button phase1-button-secondary" href="{{ route('team.edit', $member['id']) }}">Edit access</a>
                        @unless ($member['is_current_user'])
                            <button class="phase1-button phase1-button-secondary text-danger" type="button" wire:click="removeMember({{ $member['id'] }})" wire:confirm="Remove {{ $member['name'] }} from {{ $branchName }}?" wire:loading.attr="disabled" wire:target="removeMember">
                                Remove
                            </button>
                        @endunless
                    @endcan
                </div>
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No team members assigned</p>
                <p class="mt-1 text-sm text-muted">Add an account to give it access to this branch.</p>
            </div>
        @endforelse
    </section>
</div>
