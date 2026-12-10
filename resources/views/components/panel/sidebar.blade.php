<aside id="sidebar" aria-label="Main sidebar">
    <div class="sidebar-header">
        <div class="flex min-w-0 flex-col items-center gap-2 text-center">
            <span class="grid size-12 shrink-0 place-items-center rounded-2xl border border-white/10 bg-white/5 text-white shadow-sm">
                <x-panel.icon name="resort" class="size-7" stroke-width="1.6" />
            </span>
            <span class="max-w-full truncate text-sm font-semibold tracking-wide" title="{{ config('app.name') }}">{{ \Illuminate\Support\Str::before(config('app.name'), ' - ') }}</span>
        </div>

        @if ($availableBranches->isNotEmpty())
            <div class="w-full min-w-0">
                <span class="mb-1.5 block px-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--side-muted)]">Active branch</span>
                @if ($availableBranches->count() > 1)
                    <details class="branch-switcher relative min-w-0">
                        <summary
                            class="flex w-full min-w-0 cursor-pointer items-center justify-between gap-2 rounded-xl border border-white/10 bg-white/5 px-3 py-2 text-sm font-medium text-white transition hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                            aria-label="Current branch: {{ $currentBranch?->name ?? 'none selected' }}. Switch branch"
                        >
                            <span class="flex min-w-0 items-center gap-2">
                                <x-panel.icon name="branch" class="size-4 shrink-0 text-[var(--side-muted)]" />
                                <span class="min-w-0 truncate" title="{{ $currentBranch?->name ?? 'Choose branch' }}">{{ $currentBranch?->name ?? 'Choose branch' }}</span>
                            </span>
                            <x-panel.icon name="chevron-down" class="branch-switcher-caret size-4 shrink-0 transition-transform" stroke-width="1.8" />
                        </summary>
                        <div class="branch-switcher-menu absolute -left-2 top-[calc(100%+0.5rem)] z-50 w-[calc(100%+1rem)] max-w-[calc(100vw-2rem)] rounded-xl border border-border bg-surface p-2 text-ink shadow-lg">
                            <p class="px-3 py-2 text-xs font-semibold uppercase tracking-wide text-muted">Switch branch</p>
                            @foreach ($availableBranches as $branch)
                                <form class="min-w-0" action="{{ route('branches.switch') }}" method="POST">
                                    @csrf
                                    <input type="hidden" name="branch_id" value="{{ $branch->id }}">
                                    <button
                                        class="flex w-full min-w-0 items-center justify-between gap-3 rounded-lg px-3 py-2.5 text-left text-sm transition hover:bg-app focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand disabled:cursor-default disabled:opacity-70"
                                        type="submit"
                                        @disabled($branch->id === $currentBranch?->id)
                                    >
                                        <span class="flex min-w-0 flex-1 flex-col">
                                            <span class="truncate font-medium">{{ $branch->name }}</span>
                                            <span class="text-xs text-muted">{{ $branch->code }}</span>
                                        </span>
                                        @if ($branch->id === $currentBranch?->id)
                                            <span class="shrink-0 whitespace-nowrap rounded-full bg-brand-soft px-2 py-1 text-xs font-medium text-brand">Current</span>
                                        @endif
                                    </button>
                                </form>
                            @endforeach
                        </div>
                    </details>
                @elseif ($currentBranch)
                    <div class="flex min-w-0 items-center gap-2 rounded-xl border border-white/10 bg-white/5 px-3 py-2 text-sm text-white">
                        <x-panel.icon name="branch" class="size-4 shrink-0 text-[var(--side-muted)]" />
                        <span class="min-w-0 truncate" title="{{ $currentBranch->name }}">{{ $currentBranch->name }}</span>
                    </div>
                @endif
            </div>
        @endif
    </div>

    <nav class="sidebar-content flex flex-col gap-3" aria-label="Primary navigation">
        <div role="group" aria-labelledby="sidebar-workspace-heading">
            <h2 id="sidebar-workspace-heading" class="m-0 px-3 pb-1 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--side-muted)]">Workspace</h2>
            <div class="space-y-1">
                <a href="{{ route('dashboard') }}" @class(['active' => request()->routeIs('dashboard')]) @if (request()->routeIs('dashboard')) aria-current="page" @endif>
                    <x-panel.icon name="dashboard" class="size-5" />
                    <span>Dashboard</span>
                </a>

                @if (! auth()->user()?->current_branch_id)
                    <a href="{{ route('setup') }}" @class(['active' => request()->routeIs('setup')]) @if (request()->routeIs('setup')) aria-current="page" @endif>
                        <x-panel.icon name="setup" class="size-5" />
                        <span>Workspace setup</span>
                    </a>
                @endif

                @can('branches.view')
                    <a href="{{ route('branches') }}" @class(['active' => request()->routeIs('branches')]) @if (request()->routeIs('branches')) aria-current="page" @endif>
                        <x-panel.icon name="branch" class="size-5" />
                        <span>Branches</span>
                    </a>
                @endcan
            </div>
        </div>

        @canany(['users.view', 'roles.view', 'settings.view'])
            <div role="group" aria-labelledby="sidebar-administration-heading">
                <h2 id="sidebar-administration-heading" class="m-0 px-3 pb-1 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--side-muted)]">Administration</h2>
                <div class="space-y-1">
                    @can('users.view')
                        <a href="{{ route('team') }}" @class(['active' => request()->routeIs('team')]) @if (request()->routeIs('team')) aria-current="page" @endif>
                            <x-panel.icon name="team" class="size-5" />
                            <span>Team</span>
                        </a>
                    @endcan

                    @can('roles.view')
                        <a href="{{ route('roles') }}" @class(['active' => request()->routeIs('roles')]) @if (request()->routeIs('roles')) aria-current="page" @endif>
                            <x-panel.icon name="roles" class="size-5" />
                            <span>Roles &amp; permissions</span>
                        </a>
                    @endcan

                    @can('settings.view')
                        <a href="{{ route('settings') }}" @class(['active' => request()->routeIs('settings')]) @if (request()->routeIs('settings')) aria-current="page" @endif>
                            <x-panel.icon name="settings" class="size-5" />
                            <span>Settings</span>
                        </a>
                    @endcan
                </div>
            </div>
        @endcanany

        @can('activity-log.view')
            <div role="group" aria-labelledby="sidebar-audit-heading">
                <h2 id="sidebar-audit-heading" class="m-0 px-3 pb-1 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--side-muted)]">Audit</h2>
                <div class="space-y-1">
                    <a href="{{ route('activity') }}" @class(['active' => request()->routeIs('activity')]) @if (request()->routeIs('activity')) aria-current="page" @endif>
                        <x-panel.icon name="activity" class="size-5" />
                        <span>Activity log</span>
                    </a>
                </div>
            </div>
        @endcan
    </nav>

    <div class="sidebar-footer">
        @php($user = auth()->user())
        <details class="sidebar-account-menu relative">
            <summary class="flex w-full cursor-pointer items-center gap-3 rounded-xl p-2 text-left transition hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">
                <span class="grid size-10 shrink-0 place-items-center rounded-full bg-white/10 text-sm font-semibold text-white">
                    {{ \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($user?->name ?? 'Account', 0, 1)) }}
                </span>
                <span class="min-w-0 flex-1">
                    <strong class="block truncate text-sm font-semibold text-white">{{ $user?->name ?? 'Account' }}</strong>
                    <span class="block truncate text-xs text-[var(--side-muted)]">{{ $user?->email }}</span>
                </span>
                <x-panel.icon name="chevron-up" class="sidebar-account-caret size-4 shrink-0 transition-transform" stroke-width="1.8" />
            </summary>
            <div class="sidebar-account-panel absolute bottom-[calc(100%+0.5rem)] left-0 z-50 w-full rounded-xl border border-border bg-surface p-2 text-ink shadow-lg">
                <a
                    href="{{ route('account') }}"
                    @class([
                        'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition hover:bg-app focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
                        'bg-brand-soft text-brand' => request()->routeIs('account'),
                    ])
                    @if (request()->routeIs('account')) aria-current="page" @endif
                >
                    <x-panel.icon name="account" class="size-4 shrink-0" stroke-width="1.8" />
                    Account settings
                </a>
                <form action="{{ route('logout') }}" method="POST">
                    @csrf
                    <button class="flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-left text-sm font-medium text-danger transition hover:bg-danger/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-danger" type="submit">
                        <x-panel.icon name="logout" class="size-4 shrink-0" stroke-width="1.8" />
                        Sign out
                    </button>
                </form>
            </div>
        </details>
    </div>
</aside>
