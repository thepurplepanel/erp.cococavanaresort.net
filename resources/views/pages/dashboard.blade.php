<?php

use App\Enums\ReservationStatus;
use App\Models\Activity;
use App\Models\Branch;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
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

    public bool $canViewReservations = false;

    public int $arrivalsTodayCount = 0;

    public int $inHouseCount = 0;

    public int $departuresTodayCount = 0;

    public int $availableRoomsTodayCount = 0;

    public int $upcomingReservationCount = 0;

    /** @var array<int, array{date: string, label: string, count: int}> */
    public array $dailyArrivals = [];

    public int $activeRoomCount = 0;

    public int $blockedRoomsTodayCount = 0;

    public int $unavailableRoomsTodayCount = 0;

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

    /**
     * @var array<int, array{
     *     id: int,
     *     code: string,
     *     guest: string,
     *     rooms: string,
     *     check_in: string,
     *     check_out: string,
     *     status: string
     * }>
     */
    public array $upcomingReservations = [];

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
        if ($user->can('users.view')) {
            $this->teamMemberCount = User::query()
                ->whereHas('branches', function (Builder $query) use ($branchIds): void {
                    $query->whereIn('branches.id', $branchIds);
                })
                ->distinct()
                ->count('users.id');
        }

        if ($user->can('settings.view')) {
            $this->branchSettingCount = Setting::query()
                ->whereIn('branch_id', $branchIds)
                ->count();
        }

        if ($user->can('activity-log.view')) {
            $this->weeklyActivityCount = Activity::query()
                ->whereIn('branch_id', $branchIds)
                ->where('created_at', '>=', now()->startOfWeek())
                ->count();
        }

        if ($user->can('roles.view')) {
            $this->permissionCount = Permission::query()
                ->where('guard_name', 'web')
                ->count();
        }
        $this->hasActiveBranch = $currentBranch !== null;
        $this->currentBranchName = $currentBranch?->name;
        $this->currentOrganizationName = $currentBranch?->organization?->name;

        if ($currentBranch instanceof Branch && $user->can('reservations.view')) {
            $this->canViewReservations = true;
            $todayDate = now()->toDateString();
            $nextWeekDate = now()->addDays(7)->toDateString();
            $afterNextWeekDate = CarbonImmutable::parse($nextWeekDate)->addDay()->toDateString();
            $activeStatuses = [
                ReservationStatus::Pending->value,
                ReservationStatus::Confirmed->value,
            ];
            $branchReservations = $currentBranch->reservations();

            $this->arrivalsTodayCount = (clone $branchReservations)
                ->whereIn('status', $activeStatuses)
                ->whereDate('check_in', $todayDate)
                ->count();
            $this->inHouseCount = (clone $branchReservations)
                ->where('status', ReservationStatus::CheckedIn->value)
                ->count();
            $this->departuresTodayCount = (clone $branchReservations)
                ->where('status', ReservationStatus::CheckedIn->value)
                ->whereDate('check_out', $todayDate)
                ->count();
            $this->availableRoomsTodayCount = $currentBranch->rooms()
                ->where('is_active', true)
                ->where('status', 'available')
                ->whereDoesntHave('roomBlocks', function (Builder $query) use ($todayDate): void {
                    $query->whereDate('block_date', $todayDate);
                })
                ->count();
            $this->upcomingReservationCount = (clone $branchReservations)
                ->whereIn('status', $activeStatuses)
                ->where('check_in', '>=', $todayDate)
                ->where('check_in', '<', $afterNextWeekDate)
                ->count();
            $arrivalsByDate = (clone $branchReservations)
                ->whereIn('status', $activeStatuses)
                ->where('check_in', '>=', $todayDate)
                ->where('check_in', '<', $afterNextWeekDate)
                ->selectRaw('date(check_in) as arrival_date, count(*) as total')
                ->groupBy('arrival_date')
                ->toBase()
                ->pluck('total', 'arrival_date');
            $startDate = CarbonImmutable::parse($todayDate);
            for ($day = 0; $day <= 7; $day++) {
                $date = $startDate->addDays($day);
                $this->dailyArrivals[] = [
                    'date' => $date->toDateString(),
                    'label' => $date->format('D, M j'),
                    'count' => (int) ($arrivalsByDate[$date->toDateString()] ?? 0),
                ];
            }

            $roomsByStatus = $currentBranch->rooms()
                ->where('is_active', true)
                ->select('status')
                ->selectRaw('count(*) as total')
                ->groupBy('status')
                ->toBase()
                ->pluck('total', 'status');
            $this->activeRoomCount = (int) $roomsByStatus->sum();
            $this->unavailableRoomsTodayCount = $this->activeRoomCount - (int) ($roomsByStatus['available'] ?? 0);
            $this->blockedRoomsTodayCount = (int) ($roomsByStatus['available'] ?? 0) - $this->availableRoomsTodayCount;
            $this->upcomingReservations = (clone $branchReservations)
                ->with(['guest:id,first_name,last_name', 'rooms.room:id,name,number'])
                ->whereIn('status', $activeStatuses)
                ->where('check_in', '>=', $todayDate)
                ->where('check_in', '<', $afterNextWeekDate)
                ->orderBy('check_in')
                ->limit(5)
                ->get(['id', 'code', 'guest_id', 'check_in', 'check_out', 'status'])
                ->map(fn (Reservation $reservation): array => [
                    'id' => $reservation->id,
                    'code' => $reservation->code,
                    'guest' => trim(($reservation->guest?->first_name ?? '').' '.($reservation->guest?->last_name ?? ''))
                        ?: 'Guest profile unavailable',
                    'rooms' => $reservation->rooms
                        ->map(fn (ReservationRoom $roomBooking): ?string => $roomBooking->room?->number ?? $roomBooking->room?->name)
                        ->filter()
                        ->implode(', ') ?: 'Room assignment pending',
                    'check_in' => $reservation->check_in->format('M j'),
                    'check_out' => $reservation->check_out->format('M j'),
                    'status' => $reservation->status->value,
                ])
                ->all();
        }

        if ($user->can('activity-log.view')) {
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
                @can('activity-log.view')
                <a href="#recent-activity" class="inline-flex items-center justify-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-[var(--side)] transition hover:bg-white/90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">
                    Recent activity
                    <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M5 12h14M13 6l6 6-6 6"></path>
                    </svg>
                </a>
                @endcan
            </div>
        </div>
    </section>

    @if ($canViewReservations)
        <section class="flex flex-col gap-4" aria-labelledby="front-desk-title">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div class="flex flex-col gap-1">
                    <h2 id="front-desk-title" class="text-lg font-semibold text-[var(--ink)]">Front desk today</h2>
                    <p class="text-sm text-[var(--muted)]">{{ $currentBranchName }} · Live booking and room-period snapshot</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    @can('reservations.manage')
                        <a class="phase1-button phase1-button-primary w-fit" href="{{ route('reservations.create') }}">New reservation</a>
                    @endcan
                    <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('reservations.availability') }}">Availability</a>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
                <article class="flex min-h-32 flex-col justify-between gap-4 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-4 shadow-sm sm:p-5">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-sm font-medium text-[var(--muted)]">Arrivals today</span>
                        <span class="grid size-9 place-items-center rounded-xl bg-[var(--soft)] text-[var(--pri-ink)]" aria-hidden="true">
                            <x-panel.icon name="reservations" class="size-4" />
                        </span>
                    </div>
                    <p class="text-3xl font-semibold tracking-tight text-[var(--ink)]" aria-label="Arrivals today: {{ $arrivalsTodayCount }}">{{ $arrivalsTodayCount }}</p>
                </article>
                <article class="flex min-h-32 flex-col justify-between gap-4 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-4 shadow-sm sm:p-5">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-sm font-medium text-[var(--muted)]">In house</span>
                        <span class="grid size-9 place-items-center rounded-xl bg-[var(--soft)] text-[var(--pri-ink)]" aria-hidden="true">
                            <x-panel.icon name="guests" class="size-4" />
                        </span>
                    </div>
                    <p class="text-3xl font-semibold tracking-tight text-[var(--ink)]" aria-label="Guests in house: {{ $inHouseCount }}">{{ $inHouseCount }}</p>
                </article>
                <article class="flex min-h-32 flex-col justify-between gap-4 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-4 shadow-sm sm:p-5">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-sm font-medium text-[var(--muted)]">Departures today</span>
                        <span class="grid size-9 place-items-center rounded-xl bg-[var(--day-soft)] text-[var(--day)]" aria-hidden="true">
                            <x-panel.icon name="branch" class="size-4" />
                        </span>
                    </div>
                    <p class="text-3xl font-semibold tracking-tight text-[var(--ink)]" aria-label="Departures today: {{ $departuresTodayCount }}">{{ $departuresTodayCount }}</p>
                </article>
                <article class="flex min-h-32 flex-col justify-between gap-4 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-4 shadow-sm sm:p-5">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-sm font-medium text-[var(--muted)]">Rooms open all day</span>
                        <span class="grid size-9 place-items-center rounded-xl bg-[var(--soft)] text-[var(--pri-ink)]" aria-hidden="true">
                            <x-panel.icon name="rooms" class="size-4" />
                        </span>
                    </div>
                    <p class="text-3xl font-semibold tracking-tight text-[var(--ink)]" aria-label="Rooms open all day: {{ $availableRoomsTodayCount }}">{{ $availableRoomsTodayCount }}</p>
                </article>
            </div>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <section class="flex flex-col gap-4 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-sm sm:p-6" aria-labelledby="arrivals-chart-title">
                    <div>
                        <h3 id="arrivals-chart-title" class="text-base font-semibold text-[var(--ink)]">Arrivals by day</h3>
                        <p class="text-sm text-[var(--muted)]">Pending and confirmed bookings, today and the next 7 days</p>
                    </div>
                    @if ($upcomingReservationCount === 0)
                        <p class="text-sm text-[var(--muted)]">No pending or confirmed arrivals in this period.</p>
                    @endif
                    <ol class="flex flex-col gap-3">
                        @php($maxArrivals = max(1, max(array_column($dailyArrivals, 'count'))))
                        @foreach ($dailyArrivals as $day)
                            <li wire:key="arrival-chart-{{ $day['date'] }}" class="flex items-center gap-3" aria-label="{{ $day['label'] }}: {{ $day['count'] }} {{ \Illuminate\Support\Str::plural('arrival', $day['count']) }}">
                                <span class="w-24 shrink-0 text-xs text-[var(--muted)]">{{ $day['label'] }}</span>
                                <div class="w-full overflow-hidden rounded-full bg-[var(--soft)]" aria-hidden="true">
                                    <div class="rounded-full bg-[var(--pri)]" style="height: 8px; width: {{ round($day['count'] / $maxArrivals * 100, 2) }}%"></div>
                                </div>
                                <span class="w-8 shrink-0 text-right text-sm font-semibold text-[var(--ink)]">{{ $day['count'] }}</span>
                            </li>
                        @endforeach
                    </ol>
                </section>

                <section class="flex flex-col gap-4 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-sm sm:p-6" aria-labelledby="rooms-chart-title">
                    <div>
                        <h3 id="rooms-chart-title" class="text-base font-semibold text-[var(--ink)]">Room availability today</h3>
                        <p class="text-sm text-[var(--muted)]">Active rooms · a block in either period makes a room unavailable for the full day</p>
                    </div>
                    @if ($activeRoomCount === 0)
                        <p class="text-sm text-[var(--muted)]">No active rooms in this branch.</p>
                    @else
                        <p class="text-sm text-[var(--muted)]">{{ $activeRoomCount }} active {{ \Illuminate\Support\Str::plural('room', $activeRoomCount) }}</p>
                        <ul class="flex flex-col gap-4">
                            @foreach ([
                                ['label' => 'Open all day', 'count' => $availableRoomsTodayCount, 'color' => 'var(--pri)'],
                                ['label' => 'Reserved or blocked for a period', 'count' => $blockedRoomsTodayCount, 'color' => 'var(--day)'],
                                ['label' => 'Unavailable room status', 'count' => $unavailableRoomsTodayCount, 'color' => 'var(--danger)'],
                            ] as $roomGroup)
                                <li wire:key="room-chart-{{ $loop->index }}" class="flex flex-col gap-1" aria-label="{{ $roomGroup['label'] }}: {{ $roomGroup['count'] }} {{ \Illuminate\Support\Str::plural('room', $roomGroup['count']) }}">
                                    <div class="flex items-center justify-between gap-3 text-sm">
                                        <span class="text-[var(--muted)]">{{ $roomGroup['label'] }}</span>
                                        <span class="font-semibold text-[var(--ink)]">{{ $roomGroup['count'] }}</span>
                                    </div>
                                    <div class="w-full overflow-hidden rounded-full bg-[var(--soft)]" aria-hidden="true">
                                        <div class="rounded-full" style="height: 8px; width: {{ round($roomGroup['count'] / $activeRoomCount * 100, 2) }}%; background: {{ $roomGroup['color'] }}"></div>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            </div>

            <section class="flex flex-col gap-4 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-sm sm:p-6" aria-labelledby="upcoming-reservations-title">
                <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h3 id="upcoming-reservations-title" class="text-base font-semibold text-[var(--ink)]">Upcoming bookings</h3>
                        <p class="text-sm text-[var(--muted)]">{{ $upcomingReservationCount }} {{ \Illuminate\Support\Str::plural('reservation', $upcomingReservationCount) }} arriving today and in the next 7 days</p>
                    </div>
                    <a class="text-sm font-semibold text-[var(--pri-ink)] hover:underline" href="{{ route('reservations') }}">Open booking list</a>
                </div>

                @forelse ($upcomingReservations as $reservation)
                    <article wire:key="upcoming-reservation-{{ $reservation['id'] }}" class="flex flex-col gap-2 rounded-xl border border-[var(--line)] bg-[var(--page)] p-4 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex min-w-0 flex-col gap-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono text-sm font-semibold text-[var(--ink)]">{{ $reservation['code'] }}</span>
                                <span class="rounded-full bg-[var(--soft)] px-2.5 py-1 text-xs font-medium capitalize text-[var(--pri-ink)]">{{ str_replace('_', ' ', $reservation['status']) }}</span>
                            </div>
                            <p class="text-sm font-medium text-[var(--ink)]">{{ $reservation['guest'] }}</p>
                            <p class="text-xs text-[var(--muted)]">{{ $reservation['rooms'] }} · {{ $reservation['check_in'] }}–{{ $reservation['check_out'] }}</p>
                        </div>
                        <span class="shrink-0 text-xs font-medium text-[var(--muted)]">Check-in {{ $reservation['check_in'] }}</span>
                    </article>
                @empty
                    <div class="rounded-xl border border-dashed border-[var(--line)] bg-[var(--page)] px-4 py-8 text-center">
                        <p class="text-sm font-semibold text-[var(--ink)]">No upcoming arrivals</p>
                        <p class="mt-1 text-sm text-[var(--muted)]">New bookings for today and the next seven days will appear here.</p>
                    </div>
                @endforelse
            </section>
        </section>
    @endif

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

            @can('users.view')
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
            @endcan

            @can('settings.view')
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
            @endcan

            @can('activity-log.view')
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
            @endcan
        </div>
    </section>

    @if ($branchCount === 0)
        <section class="flex flex-col gap-1 rounded-2xl border border-dashed border-[var(--line)] bg-[var(--card)] px-5 py-6 text-center" aria-labelledby="no-branch-title">
            <h2 id="no-branch-title" class="text-sm font-semibold text-[var(--ink)]">No branch access yet</h2>
            <p class="mx-auto max-w-md text-sm leading-6 text-[var(--muted)]">Ask an administrator to assign an active branch to your account to see its workspace activity.</p>
        </section>
    @endif

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        @can('activity-log.view')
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
                    <p class="text-sm font-semibold text-[var(--ink)]">No activity yet</p>
                    <p class="max-w-md text-sm leading-6 text-[var(--muted)]">Audited workspace changes will appear here as your team works.</p>
                </div>
            @endif
        </section>
        @endcan

        <aside @class([
            'flex flex-col gap-5 rounded-2xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-sm sm:p-6',
            'xl:col-span-3' => ! auth()->user()?->can('activity-log.view'),
        ]) aria-labelledby="workspace-status-title">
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
                @can('roles.view')
                <div class="flex items-center justify-between gap-3 py-3">
                    <span class="text-sm text-[var(--muted)]">Permission rules</span>
                    <span class="text-sm font-semibold text-[var(--ink)]">{{ $permissionCount }}</span>
                </div>
                @endcan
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
                    {{ $canViewReservations ? 'Reservations and room availability are scoped to the active branch.' : 'Branch assignment keeps resort data and team permissions scoped to the right location.' }}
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
