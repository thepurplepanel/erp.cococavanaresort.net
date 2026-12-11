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

        @canany(['rooms.view', 'rates.view'])
            <div role="group" aria-labelledby="sidebar-operations-heading">
                <h2 id="sidebar-operations-heading" class="m-0 px-3 pb-1 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--side-muted)]">Operations</h2>
                <div class="space-y-1">
                    @can('rooms.view')
                        <details class="group" @if (request()->routeIs('rooms*')) open @endif>
                            <summary
                                @class([
                                    'flex w-full cursor-pointer list-none items-center justify-between gap-3 rounded-lg px-3 py-2.5 text-sm font-medium text-[var(--side-ink)] transition hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand [&::-webkit-details-marker]:hidden',
                                    'bg-white/10 text-white' => request()->routeIs('rooms*'),
                                ])
                            >
                                <span class="flex min-w-0 items-center gap-3">
                                    <x-panel.icon name="rooms" class="size-5 shrink-0" />
                                    <span>Rooms</span>
                                </span>
                                <x-panel.icon name="chevron-down" class="size-4 shrink-0 transition-transform group-open:rotate-180" stroke-width="1.8" />
                            </summary>
                            <div class="ml-4 mt-1 flex flex-col gap-1 border-l border-white/10 pl-2">
                                <a href="{{ route('rooms') }}" @class(['active' => request()->routeIs('rooms', 'rooms.create', 'rooms.edit')]) @if (request()->routeIs('rooms', 'rooms.create', 'rooms.edit')) aria-current="page" @endif>
                                    <span>Inventory</span>
                                </a>
                                <a href="{{ route('rooms.categories') }}" @class(['active' => request()->routeIs('rooms.categories*')]) @if (request()->routeIs('rooms.categories*')) aria-current="page" @endif>
                                    <span>Categories</span>
                                </a>
                                <a href="{{ route('rooms.amenities') }}" @class(['active' => request()->routeIs('rooms.amenities*')]) @if (request()->routeIs('rooms.amenities*')) aria-current="page" @endif>
                                    <span>Amenities</span>
                                </a>
                            </div>
                        </details>
                    @endcan

                    @can('rates.view')
                        <details class="group" @if (request()->routeIs('rates*')) open @endif>
                            <summary
                                @class([
                                    'flex w-full cursor-pointer list-none items-center justify-between gap-3 rounded-lg px-3 py-2.5 text-sm font-medium text-[var(--side-ink)] transition hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand [&::-webkit-details-marker]:hidden',
                                    'bg-white/10 text-white' => request()->routeIs('rates*'),
                                ])
                            >
                                <span class="flex min-w-0 items-center gap-3">
                                    <x-panel.icon name="rates" class="size-5 shrink-0" />
                                    <span>Rates</span>
                                </span>
                                <x-panel.icon name="chevron-down" class="size-4 shrink-0 transition-transform group-open:rotate-180" stroke-width="1.8" />
                            </summary>
                            <div class="ml-4 mt-1 flex flex-col gap-1 border-l border-white/10 pl-2">
                                <a href="{{ route('rates') }}" @class(['active' => request()->routeIs('rates')]) @if (request()->routeIs('rates')) aria-current="page" @endif>
                                    <span>Overview</span>
                                </a>
                                <a href="{{ route('rates.seasonal-rates') }}" @class(['active' => request()->routeIs('rates.seasonal-rates*')]) @if (request()->routeIs('rates.seasonal-rates*')) aria-current="page" @endif>
                                    <span>Seasonal rates</span>
                                </a>
                                <a href="{{ route('rates.rate-plans') }}" @class(['active' => request()->routeIs('rates.rate-plans*')]) @if (request()->routeIs('rates.rate-plans*')) aria-current="page" @endif>
                                    <span>Rate plans</span>
                                </a>
                                <a href="{{ route('rates.cancellation-policies') }}" @class(['active' => request()->routeIs('rates.cancellation-policies*')]) @if (request()->routeIs('rates.cancellation-policies*')) aria-current="page" @endif>
                                    <span>Cancellation policies</span>
                                </a>
                                <a href="{{ route('rates.stay-restrictions') }}" @class(['active' => request()->routeIs('rates.stay-restrictions*')]) @if (request()->routeIs('rates.stay-restrictions*')) aria-current="page" @endif>
                                    <span>Stay restrictions</span>
                                </a>
                                <a href="{{ route('rates.promotions') }}" @class(['active' => request()->routeIs('rates.promotions*')]) @if (request()->routeIs('rates.promotions*')) aria-current="page" @endif>
                                    <span>Promotions</span>
                                </a>
                                <a href="{{ route('rates.taxes-service-charges') }}" @class(['active' => request()->routeIs('rates.taxes-service-charges*')]) @if (request()->routeIs('rates.taxes-service-charges*')) aria-current="page" @endif>
                                    <span>Taxes and service charges</span>
                                </a>
                            </div>
                        </details>
                    @endcan
                </div>
            </div>
        @endcanany

        @canany(['reservations.view', 'guests.view', 'companies.view'])
            <div role="group" aria-labelledby="sidebar-front-desk-heading">
                <h2 id="sidebar-front-desk-heading" class="m-0 px-3 pb-1 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--side-muted)]">Front desk</h2>
                <div class="space-y-1">
                    @can('reservations.view')
                        <details class="group" @if (request()->routeIs('reservations*')) open @endif>
                            <summary
                                @class([
                                    'flex w-full cursor-pointer list-none items-center justify-between gap-3 rounded-lg px-3 py-2.5 text-sm font-medium text-[var(--side-ink)] transition hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand [&::-webkit-details-marker]:hidden',
                                    'bg-white/10 text-white' => request()->routeIs('reservations*'),
                                ])
                            >
                                <span class="flex min-w-0 items-center gap-3">
                                    <x-panel.icon name="reservations" class="size-5 shrink-0" />
                                    <span>Reservations</span>
                                </span>
                                <x-panel.icon name="chevron-down" class="size-4 shrink-0 transition-transform group-open:rotate-180" stroke-width="1.8" />
                            </summary>
                            <div class="ml-4 mt-1 flex flex-col gap-1 border-l border-white/10 pl-2">
                                <a href="{{ route('reservations') }}" @class(['active' => request()->routeIs('reservations', 'reservations.create')]) @if (request()->routeIs('reservations', 'reservations.create')) aria-current="page" @endif>
                                    <span>Bookings</span>
                                </a>
                                <a href="{{ route('reservations.availability') }}" @class(['active' => request()->routeIs('reservations.availability')]) @if (request()->routeIs('reservations.availability')) aria-current="page" @endif>
                                    <span>Availability</span>
                                </a>
                                @can('reservations.manage')
                                    <a href="{{ route('reservations.quotations') }}" @class(['active' => request()->routeIs('reservations.quotations*')]) @if (request()->routeIs('reservations.quotations*')) aria-current="page" @endif>
                                        <span>Quotations</span>
                                    </a>
                                @endcan
                            </div>
                        </details>
                    @endcan

                    @can('guests.view')
                        <a href="{{ route('guests') }}" @class(['active' => request()->routeIs('guests*')]) @if (request()->routeIs('guests*')) aria-current="page" @endif>
                            <x-panel.icon name="guests" class="size-5" />
                            <span>Guests</span>
                        </a>
                    @endcan

                    @can('companies.view')
                        <a href="{{ route('companies') }}" @class(['active' => request()->routeIs('companies*')]) @if (request()->routeIs('companies*')) aria-current="page" @endif>
                            <x-panel.icon name="companies" class="size-5" />
                            <span>Companies</span>
                        </a>
                    @endcan
                </div>
            </div>
        @endcanany

        @canany(['billing.view', 'billing.manage', 'night-audits.view', 'night-audits.manage'])
            <div role="group" aria-labelledby="sidebar-billing-heading">
                <h2 id="sidebar-billing-heading" class="m-0 px-3 pb-1 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--side-muted)]">Billing</h2>
                <div class="space-y-1">
                    @can('billing.view')
                        <a href="{{ route('billing') }}" @class(['active' => request()->routeIs('billing', 'billing.folios.*')]) @if (request()->routeIs('billing', 'billing.folios.*')) aria-current="page" @endif>
                            <x-panel.icon name="rates" class="size-5" />
                            <span>Folios and invoices</span>
                        </a>
                    @endcan

                    @can('billing.manage')
                        <a href="{{ route('billing.payment-methods') }}" @class(['active' => request()->routeIs('billing.payment-methods*')]) @if (request()->routeIs('billing.payment-methods*')) aria-current="page" @endif>
                            <x-panel.icon name="settings" class="size-5" />
                            <span>Payment methods</span>
                        </a>
                    @endcan

                    @can('night-audits.view')
                        <a href="{{ route('night-audits') }}" @class(['active' => request()->routeIs('night-audits*')]) @if (request()->routeIs('night-audits*')) aria-current="page" @endif>
                            <x-panel.icon name="activity" class="size-5" />
                            <span>Night audit</span>
                        </a>
                    @endcan
                </div>
            </div>
        @endcanany

        @canany(['hr.employees.view', 'hr.payroll.view', 'hr.reports.view'])
            <div role="group" aria-labelledby="sidebar-hr-heading">
                <h2 id="sidebar-hr-heading" class="m-0 px-3 pb-1 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--side-muted)]">Human resources</h2>
                <div class="space-y-1">
                    <details id="sidebar-hr-menu" class="group" @if (request()->routeIs('hr.*')) open @endif>
                        <summary
                            @class([
                                'flex w-full cursor-pointer list-none items-center justify-between gap-3 rounded-lg px-3 py-2.5 text-sm font-medium text-[var(--side-ink)] transition hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand [&::-webkit-details-marker]:hidden',
                                'bg-white/10 text-white' => request()->routeIs('hr.*'),
                            ])
                        >
                            <span class="flex min-w-0 items-center gap-3">
                                <x-panel.icon name="team" class="size-5 shrink-0" />
                                <span>HR</span>
                            </span>
                            <x-panel.icon name="chevron-down" class="size-4 shrink-0 transition-transform group-open:rotate-180" stroke-width="1.8" />
                        </summary>
                        <div class="ml-4 mt-1 flex flex-col gap-1 border-l border-white/10 pl-2">
                            @can('hr.employees.view')
                                <a href="{{ route('hr.employees') }}" @class(['active' => request()->routeIs('hr.employees*')]) @if (request()->routeIs('hr.employees*')) aria-current="page" @endif><span>Employees</span></a>
                                @can('hr.attendance.view')
                                    <a href="{{ route('hr.attendance') }}" @class(['active' => request()->routeIs('hr.attendance')]) @if (request()->routeIs('hr.attendance')) aria-current="page" @endif><span>Attendance</span></a>
                                    <a href="{{ route('hr.schedules') }}" @class(['active' => request()->routeIs('hr.schedules')]) @if (request()->routeIs('hr.schedules')) aria-current="page" @endif><span>Schedules</span></a>
                                    <a href="{{ route('hr.holidays') }}" @class(['active' => request()->routeIs('hr.holidays')]) @if (request()->routeIs('hr.holidays')) aria-current="page" @endif><span>Holidays</span></a>
                                @endcan
                                @can('hr.leave.view')
                                    <a href="{{ route('hr.leave') }}" @class(['active' => request()->routeIs('hr.leave')]) @if (request()->routeIs('hr.leave')) aria-current="page" @endif><span>Leave</span></a>
                                @endcan
                            @endcan
                            @can('hr.payroll.view')
                                <a href="{{ route('hr.payroll') }}" @class(['active' => request()->routeIs('hr.payroll*')]) @if (request()->routeIs('hr.payroll*')) aria-current="page" @endif><span>Payroll</span></a>
                                @can('hr.employees.view')
                                    @can('hr.bonuses.view')
                                        <a href="{{ route('hr.bonuses') }}" @class(['active' => request()->routeIs('hr.bonuses')]) @if (request()->routeIs('hr.bonuses')) aria-current="page" @endif><span>Bonuses</span></a>
                                    @endcan
                                @endcan
                            @endcan
                            @can('hr.employees.view')
                                @can('hr.advances.view')
                                    <a href="{{ route('hr.advances') }}" @class(['active' => request()->routeIs('hr.advances')]) @if (request()->routeIs('hr.advances')) aria-current="page" @endif><span>Employee advances</span></a>
                                @endcan
                            @endcan
                            @can('hr.reports.view')
                                <a href="{{ route('hr.reports') }}" @class(['active' => request()->routeIs('hr.reports*')]) @if (request()->routeIs('hr.reports*')) aria-current="page" @endif><span>HR reports</span></a>
                            @endcan
                        </div>
                    </details>
                </div>
            </div>
        @endcanany

        @can('accounting.view')
            <div role="group" aria-labelledby="sidebar-accounting-heading">
                <h2 id="sidebar-accounting-heading" class="m-0 px-3 pb-1 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--side-muted)]">Accounting</h2>
                <div class="space-y-1">
                    <details class="group" @if (request()->routeIs('accounting*')) open @endif>
                        <summary
                            @class([
                                'flex w-full cursor-pointer list-none items-center justify-between gap-3 rounded-lg px-3 py-2.5 text-sm font-medium text-[var(--side-ink)] transition hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand [&::-webkit-details-marker]:hidden',
                                'bg-white/10 text-white' => request()->routeIs('accounting*'),
                            ])
                        >
                            <span class="flex min-w-0 items-center gap-3">
                                <x-panel.icon name="accounting" class="size-5 shrink-0" />
                                <span>Accounting</span>
                            </span>
                            <x-panel.icon name="chevron-down" class="size-4 shrink-0 transition-transform group-open:rotate-180" stroke-width="1.8" />
                        </summary>
                        <div class="ml-4 mt-1 flex flex-col gap-1 border-l border-white/10 pl-2">
                            <a href="{{ route('accounting') }}" @class(['active' => request()->routeIs('accounting', 'accounting.accounts.*')]) @if (request()->routeIs('accounting', 'accounting.accounts.*')) aria-current="page" @endif><span>Accounts and setup</span></a>
                            <a href="{{ route('accounting.journal') }}" @class(['active' => request()->routeIs('accounting.journal')]) @if (request()->routeIs('accounting.journal')) aria-current="page" @endif><span>Journal entries</span></a>
                            <a href="{{ route('accounting.approvals') }}" @class(['active' => request()->routeIs('accounting.approvals')]) @if (request()->routeIs('accounting.approvals')) aria-current="page" @endif><span>Journal approvals</span></a>
                            <a href="{{ route('accounting.reconciliation') }}" @class(['active' => request()->routeIs('accounting.reconciliation')]) @if (request()->routeIs('accounting.reconciliation')) aria-current="page" @endif><span>Reconciliation</span></a>
                            <a href="{{ route('accounting.statements') }}" @class(['active' => request()->routeIs('accounting.statements', 'accounting.print', 'accounting.export')]) @if (request()->routeIs('accounting.statements', 'accounting.print', 'accounting.export')) aria-current="page" @endif><span>Financial statements</span></a>
                            <a href="{{ route('accounting.periods') }}" @class(['active' => request()->routeIs('accounting.periods')]) @if (request()->routeIs('accounting.periods')) aria-current="page" @endif><span>Periods and activity</span></a>
                        </div>
                    </details>
                </div>
            </div>
        @endcan

        @canany(['reports.operations', 'reports.finance'])
            <div role="group" aria-labelledby="sidebar-reports-heading">
                <h2 id="sidebar-reports-heading" class="m-0 px-3 pb-1 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--side-muted)]">Reporting</h2>
                <div class="space-y-1">
                    <a href="{{ route('reports') }}" @class(['active' => request()->routeIs('reports*')]) @if (request()->routeIs('reports*')) aria-current="page" @endif>
                        <x-panel.icon name="activity" class="size-5" />
                        <span>Reports</span>
                    </a>
                </div>
            </div>
        @endcanany

        @canany(['users.view', 'roles.view', 'settings.view'])
            <div role="group" aria-labelledby="sidebar-administration-heading">
                <h2 id="sidebar-administration-heading" class="m-0 px-3 pb-1 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--side-muted)]">Administration</h2>
                <div class="space-y-1">
                    @can('users.view')
                        <a href="{{ route('team') }}" @class(['active' => request()->routeIs('team*')]) @if (request()->routeIs('team*')) aria-current="page" @endif>
                            <x-panel.icon name="team" class="size-5" />
                            <span>Team</span>
                        </a>
                    @endcan

                    @can('roles.view')
                        <a href="{{ route('roles') }}" @class(['active' => request()->routeIs('roles*')]) @if (request()->routeIs('roles*')) aria-current="page" @endif>
                            <x-panel.icon name="roles" class="size-5" />
                            <span>Roles &amp; permissions</span>
                        </a>
                    @endcan

                    @can('settings.view')
                        <a href="{{ route('settings') }}" @class(['active' => request()->routeIs('settings*')]) @if (request()->routeIs('settings*')) aria-current="page" @endif>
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
                        'bg-brand-soft text-brand' => request()->routeIs('account', 'account.*'),
                    ])
                    @if (request()->routeIs('account', 'account.*')) aria-current="page" @endif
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
