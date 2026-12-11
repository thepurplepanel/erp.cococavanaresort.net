<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\ReportService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app'), Title('Reports')] class extends Component
{
    use WithPagination;

    public string $type = 'operations';
    public string $from = '';
    public string $to = '';
    public string $status = '';
    public string $source = '';
    public string $room_type = '';
    public string $company = '';
    public string $promotion = '';

    /** @var array<string, mixed> */
    #[Locked]
    public array $applied = [];

    public function mount(): void
    {
        [$user, $branch] = $this->context();
        $this->type = $user->can('reports.operations') ? 'operations' : 'revenue';
        $this->from = now($branch->timezone)->startOfMonth()->toDateString();
        $this->to = now($branch->timezone)->toDateString();
        $this->applyFilters();
    }

    public function applyFilters(): void
    {
        [$user, $branch] = $this->context();
        $reports = app(ReportService::class);
        $filters = $reports->validate($branch, [
            'type' => $this->type, 'from' => $this->from, 'to' => $this->to,
            'status' => $this->status, 'source' => $this->source, 'room_type' => $this->room_type,
            'company' => $this->company, 'promotion' => $this->promotion,
        ]);
        abort_unless($reports->canView($user, $filters['type']), 403);
        $this->applied = $filters;
        $this->resetPage();
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function report(): array
    {
        [$user, $branch] = $this->context();
        $reports = app(ReportService::class);
        $filters = $reports->validate($branch, $this->applied);
        abort_unless($reports->canView($user, $filters['type']), 403);
        $type = $filters['type'];
        $showValues = $user->can('reports.finance');
        if ($type === 'forecast') {
            $summaries = [];
            $records = $reports->forecastPage($branch, $filters['from'], $filters['to'], $this->getPage());
        } else {
            $query = $reports->query($branch, $type, $filters['from'], $filters['to'], $filters);
            $summaries = $reports->summaries($query, $type, $filters['from'], $filters['to'], $branch, $showValues);
            $records = $query->paginate(25);
        }
        $records->getCollection()->transform(fn (object $record): array => [
            'cells' => $reports->row($type, $record, $branch, $showValues),
            'reservation_id' => $type === 'operations' ? $record->reservation_id : ($type === 'reservations' ? $record->id : null),
            'folio_id' => in_array($type, ['revenue', 'payments'], true) ? $record->folio_id : ($type === 'balances' ? $record->id : null),
        ]);

        return [
            'branch' => $branch,
            'types' => array_filter($reports->types(), fn (string $label, string $key): bool => $reports->canView($user, $key), ARRAY_FILTER_USE_BOTH),
            'headers' => $reports->headers($type, $showValues),
            'summaries' => $summaries,
            'records' => $records,
            'roomTypes' => $branch->roomTypes()->orderBy('name')->get(['id', 'name']),
            'companies' => \App\Models\Company::query()->where('organization_id', $branch->organization_id)->orderBy('name')->get(['id', 'name']),
            'promotions' => $branch->promoCodes()->orderBy('code')->get(['id', 'code']),
        ];
    }

    /** @return array{User, Branch} */
    private function context(): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && ($user->can('reports.operations') || $user->can('reports.finance')), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $branch->is_active && $user->branches()->whereKey($branch->id)->exists(), 403);

        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <h2 class="text-2xl font-semibold tracking-tight text-ink">Reports</h2>
        <p class="text-sm text-muted">{{ $this->report['branch']->name }} · {{ $this->report['branch']->timezone }} · Values reflect the current ledger unless stated otherwise.</p>
    </section>

    <form class="phase1-card flex flex-col gap-4" wire:submit="applyFilters">
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="flex flex-col gap-1 text-sm">Report
                <select class="phase1-input" wire:model.live="type">
                    @foreach ($this->report['types'] as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="flex flex-col gap-1 text-sm">From
                <input class="phase1-input" type="date" wire:model="from" required>
                @error('from') <span class="text-danger">{{ $message }}</span> @enderror
            </label>
            <label class="flex flex-col gap-1 text-sm">To
                <input class="phase1-input" type="date" wire:model="to" required>
                @error('to') <span class="text-danger">{{ $message }}</span> @enderror
            </label>
        </div>
        @if ($type === 'reservations')
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="flex flex-col gap-1 text-sm">Status
                    <select class="phase1-input" wire:model="status"><option value="">All statuses</option>
                        @foreach (\App\Enums\ReservationStatus::cases() as $option) <option value="{{ $option->value }}">{{ ucfirst(str_replace('_', ' ', $option->value)) }}</option> @endforeach
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-sm">Source
                    <select class="phase1-input" wire:model="source"><option value="">All sources</option>
                        @foreach (\App\Enums\ReservationSource::cases() as $option) <option value="{{ $option->value }}">{{ $option->label() }}</option> @endforeach
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-sm">Room type
                    <select class="phase1-input" wire:model="room_type"><option value="">All room types</option>
                        @foreach ($this->report['roomTypes'] as $option) <option value="{{ $option->id }}">{{ $option->name }}</option> @endforeach
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-sm">Company
                    <select class="phase1-input" wire:model="company"><option value="">All companies</option>
                        @foreach ($this->report['companies'] as $option) <option value="{{ $option->id }}">{{ $option->name }}</option> @endforeach
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-sm">Promotion
                    <select class="phase1-input" wire:model="promotion"><option value="">All promotions</option>
                        @foreach ($this->report['promotions'] as $option) <option value="{{ $option->id }}">{{ $option->code }}</option> @endforeach
                    </select>
                </label>
            </div>
        @endif
        @if ($errors->any()) <div role="alert" class="text-sm text-danger">{{ $errors->first() }}</div> @endif
        <button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled">Apply filters</button>
    </form>

    <section class="phase1-card flex flex-col gap-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h3 class="text-lg font-semibold">{{ $this->report['types'][$applied['type']] }}</h3>
                <p class="text-sm text-muted">{{ $applied['from'] }} to {{ $applied['to'] }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a class="phase1-button phase1-button-secondary" href="{{ route('reports.export', $applied) }}">Export CSV</a>
                <a class="phase1-button phase1-button-secondary" href="{{ route('reports.print', array_merge($applied, ['page' => $this->report['records']->currentPage()])) }}">Print this page</a>
            </div>
        </div>
        @if ($applied['type'] === 'summary')
            <p class="text-sm text-muted">Estimates use same-day audit-time snapshots, not confirmed full-night occupancy. ADR is current posted overnight room revenue excluding tax and service divided by occupied sellable rooms; RevPAR uses sellable rooms. Only captured dates and {{ $this->report['branch']->currency }} revenue are included. Late charges and missing snapshots affect the result.</p>
        @elseif ($applied['type'] === 'occupancy')
            <p class="text-sm text-muted">Snapshots show the rooms sellable and checked in at the time a same-day night audit completed, not final full-night occupancy. Earlier or backdated audits have no snapshot. Day stays are excluded; manually blocked periods are not sellable.</p>
        @elseif ($applied['type'] === 'forecast')
            <p class="text-sm text-muted">Today onward: overnight availability uses current active room settings and AM/PM blocks, including day-stay conflicts. Booking counts show pending, confirmed and checked-in overnight rooms, including any now unavailable. This is a current forecast, not historical availability.</p>
        @elseif ($applied['type'] === 'operations')
            <p class="text-sm text-muted">Room assignments overlapping the selected dates, including exceptions. Statuses are current, not historical in-house counts.</p>
        @elseif ($applied['type'] === 'reservations')
            <p class="text-sm text-muted">Selected by booking creation date in the branch timezone; status and booking values are current. Booking value is not revenue. Historical booking currency was not stored separately.</p>
        @elseif ($applied['type'] === 'revenue')
            <p class="text-sm text-muted">Amounts are posted folio items by business date, excluding currently voided items from totals. Reversals appear on their posting date. Invoices and deposits are not additional revenue.</p>
        @elseif ($applied['type'] === 'payments')
            <p class="text-sm text-muted">Grouped by payment date as stored in branch local time. Totals exclude payments currently voided. Refunds are shown separately.</p>
        @elseif ($applied['type'] === 'balances')
            <p class="text-sm text-muted">Nonzero current balances of non-void folios, regardless of selected dates. Positive balances are due; negative balances are credits. These are not historical as-of balances.</p>
        @elseif ($applied['type'] === 'audits')
            <p class="text-sm text-muted">Amounts reflect the current ledger by business/payment date, not a frozen audit snapshot. Totals include only {{ $this->report['branch']->currency }}. Dates without an audit appear in the missing count.</p>
        @endif
        @foreach ($this->report['summaries'] as $summary) <p class="text-sm font-semibold text-ink">{{ $summary }}</p> @endforeach
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr>@foreach ($this->report['headers'] as $header) <th scope="col" class="border-b border-border p-2">{{ $header }}</th> @endforeach <th scope="col" class="border-b border-border p-2">Details</th></tr></thead>
                <tbody>
                    @forelse ($this->report['records'] as $index => $record)
                        <tr wire:key="report-row-{{ $index }}">
                            @foreach ($record['cells'] as $cell) <td class="border-b border-border p-2">{{ $cell }}</td> @endforeach
                            <td class="border-b border-border p-2">
                                @if ($record['reservation_id'] && auth()->user()->can('reservations.manage'))
                                    <a class="text-brand" href="{{ route('reservations.edit', $record['reservation_id']) }}">Booking</a>
                                @elseif ($record['folio_id'] && auth()->user()->can('billing.view'))
                                    <a class="text-brand" href="{{ route('billing.folios.show', $record['folio_id']) }}">Folio</a>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td class="p-3 text-muted" colspan="{{ count($this->report['headers']) + 1 }}">No matching records.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($this->report['records']->hasPages())
            <nav class="flex flex-wrap items-center gap-3" aria-label="Report pages">
                <button type="button" class="phase1-button phase1-button-secondary" wire:click="previousPage" wire:loading.attr="disabled" @disabled($this->report['records']->onFirstPage())>Previous</button>
                <span class="text-sm text-muted">Page {{ $this->report['records']->currentPage() }} of {{ $this->report['records']->lastPage() }}</span>
                <button type="button" class="phase1-button phase1-button-secondary" wire:click="nextPage" wire:loading.attr="disabled" @disabled(! $this->report['records']->hasMorePages())>Next</button>
            </nav>
        @endif
    </section>
</div>
