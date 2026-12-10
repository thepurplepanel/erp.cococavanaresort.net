<?php

use App\Models\Branch;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Spatie\Permission\Models\Role;

new #[Layout('layouts.app')] class extends Component
{
    public string $branchName = '';

    /**
     * @var array<int, array{id: int, name: string, permission_names: array<int, string>, member_count: int}>
     */
    public array $roles = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('roles.view'), 403);

        $branch = $this->currentBranch($user);
        $this->branchName = $branch->name;
        $this->roles = Role::query()
            ->where('branch_id', $branch->id)
            ->where('guard_name', 'web')
            ->with(['permissions:id,name'])
            ->withCount('users')
            ->orderBy('name')
            ->get()
            ->map(fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->name,
                'permission_names' => $role->permissions->pluck('name')->all(),
                'member_count' => $role->users_count,
            ])
            ->all();
    }

    private function currentBranch(User $user): Branch
    {
        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · ACCESS</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Roles &amp; permissions</h2>
            <p class="text-sm leading-6 text-muted">Branch-specific roles define access at {{ $branchName }}.</p>
        </div>
        @can('roles.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('roles.create') }}">Create role</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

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
                        <p class="text-sm text-muted">{{ $role['member_count'] }} assigned {{ \Illuminate\Support\Str::plural('member', $role['member_count']) }} · {{ count($role['permission_names']) }} permissions</p>
                    </div>
                    @can('roles.manage')
                        @unless ($role['name'] === 'Administrator')
                            <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('roles.edit', $role['id']) }}">Edit permissions</a>
                        @endunless
                    @endcan
                </div>

                <div class="flex flex-wrap gap-2">
                    @foreach ($role['permission_names'] as $permissionName)
                        <span wire:key="role-{{ $role['id'] }}-permission-{{ $permissionName }}" class="rounded-full border border-border px-2.5 py-1 text-xs font-mono text-muted">{{ $permissionName }}</span>
                    @endforeach
                </div>
            </article>
        @empty
            <div class="phase1-card py-10 text-center">
                <p class="font-semibold text-ink">No roles configured</p>
                <p class="mt-1 text-sm text-muted">Create a role to define branch-specific access.</p>
            </div>
        @endforelse
    </section>
</div>
