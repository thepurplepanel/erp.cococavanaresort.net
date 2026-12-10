<?php

use App\Models\Activity;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Spatie\Permission\Models\Permission;

new #[Layout('layouts.app')] class extends Component
{
    public string $greeting = '';

    public string $today = '';

    public string $userName = '';

    public int $branchCount = 0;

    public int $teamMemberCount = 0;

    public int $branchSettingCount = 0;

    public int $weeklyActivityCount = 0;

    public int $permissionCount = 0;

    public bool $hasActiveBranch = false;

    public ?string $currentBranchName = null;

    public ?string $currentOrganizationName = null;

    /**
     * @var array<int, array{
     *     id: int,
     *     actor: string,
     *     event: string,
     *     subject: string,
     *     branch: ?string,
     *     datetime: string,
     *     timestamp: string
     * }>
     */
    public array $recentActivities = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branches = $user->branches()
            ->where('branches.is_active', true)
            ->with('organization:id,name')
            ->get(['branches.id', 'branches.name', 'branches.organization_id']);
        $branchIds = $branches->modelKeys();
        $currentBranch = $branches->firstWhere('id', $user->current_branch_id);

        $this->greeting = match (true) {
            now()->hour < 12 => 'Good morning',
            now()->hour < 18 => 'Good afternoon',
            default => 'Good evening',
        };
        $this->today = now()->format('l, F j, Y');
        $this->userName = $user->name;
        $this->branchCount = $branches->count();
        $this->teamMemberCount = User::query()
            ->whereHas('branches', function (Builder $query) use ($branchIds): void {
                $query->whereIn('branches.id', $branchIds);
            })
            ->distinct()
            ->count('users.id');
        $this->branchSettingCount = Setting::query()
            ->whereIn('branch_id', $branchIds)
            ->count();
        $this->weeklyActivityCount = Activity::query()
            ->whereIn('branch_id', $branchIds)
            ->where('created_at', '>=', now()->startOfWeek())
            ->count();
        $this->permissionCount = Permission::query()
            ->where('guard_name', 'web')
            ->count();
        $this->hasActiveBranch = $currentBranch !== null;
        $this->currentBranchName = $currentBranch?->name;
        $this->currentOrganizationName = $currentBranch?->organization?->name;
        $this->recentActivities = Activity::query()
            ->whereIn('branch_id', $branchIds)
            ->with(['causer', 'branch:id,name'])
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (Activity $activity): array => [
                'id' => $activity->id,
                'actor' => $activity->causer?->name ?? 'System',
                'event' => ucfirst(str_replace('_', ' ', $activity->event ?? 'updated')),
                'subject' => class_basename($activity->subject_type ?? 'Workspace record'),
                'branch' => $activity->branch?->name,
                'datetime' => $activity->created_at?->toIso8601String() ?? '',
                'timestamp' => $activity->created_at?->diffForHumans() ?? '',
            ])
            ->all();
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="relative overflow-hidden rounded-3xl bg-[var(--side)] p-6 text-white shadow-sm sm:p-8" aria-labelledby="dashboard-title">
        <div class="pointer-events-none absolute -right-12 -top-20 size-64 rounded-full bg-white/5 blur-3xl" aria-hidden="true"></div>
        <div class="relative flex flex-col gap-6 lg:flex-row lg:items-end lg:justify-between">
            <div class="flex flex-col gap-3">
                <span class="flex w-fit items-center gap-2 rounded-full border border-white/15 bg-white/10 px-3 py-1 text-xs font-medium tracking-wide text-white/85">
                    <span class="size-1.5 rounded-full bg-emerald-300"></span>
                    RESORT WORKSPACE
                </span>
                <div class="flex flex-col gap-1">
                    <h2 id="dashboard-title" class="text-2xl font-semibold tracking-tight sm:text-3xl">{{ $greeting }}, {{ $userName }}</h2>
                    <p class="max-w-2xl text-sm leading-6 text-white/70 sm:text-base">
                        Your resort operations, team access, and workspace activity in one place.
                    </p>
                </div>
            </div>

            <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                <div class="flex items-center gap-2 text-sm text-white/75">
                    <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="3" y="5" width="18" height="16" rx="2"></rect>
                        <path d="M16 3v4M8 3v4M3 11h18"></path>
                    </svg>
                    <span>{{ $today }}</span>
                </div>
                <a href="#recent-activity" class="inline-flex items-center justify-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-[var(--side)] transition hover:bg-white/90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">
                    Recent activity
                    <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M5 12h14M13 6l6 6-6 6"></path>
                    </svg>
                </a>
            </div>
        </div>
    </section>

    <section class="flex flex-col gap-4" aria-labelledby="workspace-summary-title">
        <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
            <div class="flex flex-col gap-1">
                <h2 id="workspace-summary-title" class="text-lg font-semibold text-[var(--ink)]">Workspace summary</h2>
                <p class="text-sm text-[var(--muted)]">
                    @if ($hasActiveBranch)
                        {{ $currentOrganizationName ? $currentOrganizationName.' · ' : '' }}{{ $currentBranchName }}
                    @elseif ($branchCount > 0)
                        Across your {{ $branchCount }} assigned {{ \Illuminate\Support\Str::plural('branch', $branchCount) }}
                    @else
                        Your branch-scoped resort workspace
                    @endif
                </p>
            </div>
            <span class="inline-flex w-fit items-center gap-2 rounded-full border border-[var(--line)] bg-[var(--card)] px-3 py-1.5 text-xs font-medium text-[var(--muted)]">
                <span @class([
                    'size-2 rounded-full',
                    'bg-emerald-500' => $branchCount > 0,
                    'bg-amber-500' => $branchCount === 0,
                ])></span>
                {{ $branchCount > 0 ? 'Workspace active' : 'Setup in progress' }}
            </span>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <article class="flex flex-col gap-4 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-sm">
                <div class="flex items-center justify-between">
                    <span class="text-sm font-medium text-[var(--muted)]">Assigned branches</span>
                    <span class="grid size-10 place-items-center rounded-xl bg-[var(--soft)] text-[var(--pri-ink)]">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path>
                            <circle cx="12" cy="10" r="2.5"></circle>
                        </svg>
                    </span>
                </div>
                <div class="flex items-end justify-between gap-3">
                    <p class="text-3xl font-semibold tracking-tight text-[var(--ink)]" aria-label="Assigned branches: {{ $branchCount }}">{{ $branchCount }}</p>
                    <span class="pb-1 text-xs text-[var(--muted)]">Active locations</span>
                </div>
            </article>

            <article class="flex flex-col gap-4 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-sm">
                <div class="flex items-center justify-between">
                    <span class="text-sm font-medium text-[var(--muted)]">Team members</span>
                    <span class="grid size-10 place-items-center rounded-xl bg-[var(--soft)] text-[var(--pri-ink)]">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                            <circle cx="10" cy="7" r="4"></circle>
                            <path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"></path>
                        </svg>
                    </span>
                </div>
                <div class="flex items-end justify-between gap-3">
                    <p class="text-3xl font-semibold tracking-tight text-[var(--ink)]" aria-label="Team members: {{ $teamMemberCount }}">{{ $teamMemberCount }}</p>
                    <span class="pb-1 text-xs text-[var(--muted)]">With branch access</span>
                </div>
            </article>

            <article class="flex flex-col gap-4 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-sm">
                <div class="flex items-center justify-between">
                    <span class="text-sm font-medium text-[var(--muted)]">Branch settings</span>
                    <span class="grid size-10 place-items-center rounded-xl bg-[var(--soft)] text-[var(--pri-ink)]">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8Z"></path>
                            <path d="m19.4 15 .1.1a2 2 0 0 1-2.8 2.8l-.1-.1a2 2 0 0 0-3.4 1.4v.3a2 2 0 0 1-4 0v-.2a2 2 0 0 0-3.4-1.4l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a2 2 0 0 0-1.4-3.4h-.3a2 2 0 0 1 0-4h.2a2 2 0 0 0 1.4-3.4l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a2 2 0 0 0 3.4-1.4v-.3a2 2 0 0 1 4 0v.2a2 2 0 0 0 3.4 1.4l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a2 2 0 0 0 1.4 3.4h.3a2 2 0 0 1 0 4h-.2a2 2 0 0 0-1.4 3.4Z"></path>
                        </svg>
                    </span>
                </div>
                <div class="flex items-end justify-between gap-3">
                    <p class="text-3xl font-semibold tracking-tight text-[var(--ink)]" aria-label="Branch settings: {{ $branchSettingCount }}">{{ $branchSettingCount }}</p>
                    <span class="pb-1 text-xs text-[var(--muted)]">Saved preferences</span>
                </div>
            </article>

            <article class="flex flex-col gap-4 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-sm">
                <div class="flex items-center justify-between">
                    <span class="text-sm font-medium text-[var(--muted)]">Activity this week</span>
                    <span class="grid size-10 place-items-center rounded-xl bg-[var(--day-soft)] text-[var(--day)]">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M3 12h4l3-8 4 16 3-8h4"></path>
                        </svg>
                    </span>
                </div>
                <div class="flex items-end justify-between gap-3">
                    <p class="text-3xl font-semibold tracking-tight text-[var(--ink)]" aria-label="Activity this week: {{ $weeklyActivityCount }}">{{ $weeklyActivityCount }}</p>
                    <span class="pb-1 text-xs text-[var(--muted)]">Audited changes</span>
                </div>
            </article>
        </div>
    </section>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <section id="recent-activity" class="flex flex-col gap-5 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-sm sm:p-6 xl:col-span-2" aria-labelledby="recent-activity-title">
            <div class="flex items-start justify-between gap-4">
                <div class="flex flex-col gap-1">
                    <h2 id="recent-activity-title" class="text-lg font-semibold text-[var(--ink)]">Recent activity</h2>
                    <p class="text-sm text-[var(--muted)]">The latest audited changes in your assigned branches.</p>
                </div>
                <span class="hidden rounded-full bg-[var(--soft)] px-3 py-1 text-xs font-medium text-[var(--pri-ink)] sm:inline-flex">Audit trail</span>
            </div>

            @if ($recentActivities !== [])
                <ol class="flex flex-col divide-y divide-[var(--line)]">
                    @foreach ($recentActivities as $activity)
                        <li wire:key="activity-{{ $activity['id'] }}" class="flex items-start gap-3 py-4 first:pt-0 last:pb-0">
                            <span class="mt-0.5 grid size-9 shrink-0 place-items-center rounded-full bg-[var(--soft)] text-[var(--pri-ink)]">
                                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M12 8v4l2.5 2.5"></path>
                                    <circle cx="12" cy="12" r="9"></circle>
                                </svg>
                            </span>
                            <div class="flex min-w-0 flex-1 flex-col gap-1 sm:flex-row sm:items-start sm:justify-between sm:gap-4">
                                <div class="flex min-w-0 flex-col gap-1">
                                    <p class="text-sm font-medium text-[var(--ink)]">{{ $activity['actor'] }} <span class="font-normal text-[var(--muted)]">{{ strtolower($activity['event']) }}</span> {{ $activity['subject'] }}</p>
                                    @if ($activity['branch'])
                                        <span class="text-xs text-[var(--muted)]">{{ $activity['branch'] }}</span>
                                    @endif
                                </div>
                                <time datetime="{{ $activity['datetime'] }}" class="shrink-0 text-xs text-[var(--muted)]">{{ $activity['timestamp'] }}</time>
                            </div>
                        </li>
                    @endforeach
                </ol>
            @else
                <div class="flex flex-col items-center gap-2 rounded-xl border border-dashed border-[var(--line)] bg-[var(--page)] px-5 py-10 text-center">
                    <span class="grid size-11 place-items-center rounded-full bg-[var(--soft)] text-[var(--pri-ink)]">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 8v4l2.5 2.5"></path>
                            <circle cx="12" cy="12" r="9"></circle>
                        </svg>
                    </span>
                    <p class="text-sm font-semibold text-[var(--ink)]">{{ $branchCount > 0 ? 'No activity yet' : 'No branch access yet' }}</p>
                    <p class="max-w-md text-sm leading-6 text-[var(--muted)]">
                        {{ $branchCount > 0 ? 'Audited workspace changes will appear here as your team works.' : 'Ask an administrator to assign an active branch to your account to see its workspace activity.' }}
                    </p>
                </div>
            @endif
        </section>

        <aside class="flex flex-col gap-5 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-sm sm:p-6" aria-labelledby="workspace-status-title">
            <div class="flex flex-col gap-1">
                <h2 id="workspace-status-title" class="text-lg font-semibold text-[var(--ink)]">Workspace status</h2>
                <p class="text-sm text-[var(--muted)]">Your resort foundation at a glance.</p>
            </div>

            <div class="flex flex-col divide-y divide-[var(--line)]">
                <div class="flex items-center justify-between gap-3 py-3 first:pt-0">
                    <span class="text-sm text-[var(--muted)]">Branch access</span>
                    <span @class([
                        'rounded-full px-2.5 py-1 text-xs font-medium',
                        'bg-[var(--soft)] text-[var(--pri-ink)]' => $branchCount > 0,
                        'bg-[var(--day-soft)] text-[var(--day)]' => $branchCount === 0,
                    ])>
                        {{ $branchCount > 0 ? 'Ready' : 'Needs setup' }}
                    </span>
                </div>
                <div class="flex items-center justify-between gap-3 py-3">
                    <span class="text-sm text-[var(--muted)]">Permission rules</span>
                    <span class="text-sm font-semibold text-[var(--ink)]">{{ $permissionCount }}</span>
                </div>
                <div class="flex items-center justify-between gap-3 py-3 last:pb-0">
                    <span class="text-sm text-[var(--muted)]">Audit history</span>
                    <span class="inline-flex items-center gap-1.5 text-xs font-medium text-[var(--pri-ink)]">
                        <span class="size-1.5 rounded-full bg-emerald-500"></span>
                        Enabled
                    </span>
                </div>
            </div>

            <div class="flex flex-col gap-1 rounded-xl bg-[var(--page)] p-4">
                <p class="text-sm font-medium text-[var(--ink)]">
                    {{ $branchCount > 0 ? 'Your workspace is connected' : 'Start with branch access' }}
                </p>
                <p class="text-xs leading-5 text-[var(--muted)]">
                    {{ $branchCount > 0 ? 'Room, reservation, and revenue insights will appear as those operational modules are added.' : 'Branch assignment keeps resort data and team permissions scoped to the right location.' }}
                </p>
            </div>
            @if (! $hasActiveBranch)
                <a class="phase1-button phase1-button-primary w-fit" href="{{ route('setup') }}">
                    {{ $branchCount > 0 ? 'Choose a branch' : 'Set up workspace' }}
                </a>
            @elseif (auth()->user()?->can('branches.view'))
                <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('branches') }}">Manage branches</a>
            @endif
        </aside>
    </div>
</div>
