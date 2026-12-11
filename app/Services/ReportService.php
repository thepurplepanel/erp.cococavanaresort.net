<?php

namespace App\Services;

use App\Enums\ReservationSource;
use App\Models\Branch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ReportService
{
    /** @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validate(Branch $branch, array $input): array
    {
        $validated = Validator::make($input, [
            'type' => ['required', Rule::in(array_keys($this->types()))],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', Rule::in(['pending', 'confirmed', 'checked_in', 'checked_out', 'cancelled', 'no_show'])],
            'source' => ['nullable', Rule::in(array_column(ReservationSource::cases(), 'value'))],
            'room_type' => ['nullable', 'integer', Rule::exists('room_types', 'id')->where('branch_id', $branch->id)],
            'company' => ['nullable', 'integer', Rule::exists('companies', 'id')->where('organization_id', $branch->organization_id)],
            'promotion' => ['nullable', 'integer', Rule::exists('promo_codes', 'id')->where('branch_id', $branch->id)],
        ])->validate();

        if (CarbonImmutable::parse($validated['from'])->diffInDays(CarbonImmutable::parse($validated['to'])) > 365) {
            throw ValidationException::withMessages(['to' => 'Choose a date range of at most 366 days.']);
        }

        return $validated;
    }

    /** @return array<string, string> */
    public function types(): array
    {
        return [
            'summary' => 'Management summary',
            'operations' => 'Daily operations',
            'reservations' => 'Reservations',
            'forecast' => 'Booking forecast',
            'occupancy' => 'Occupancy snapshots',
            'revenue' => 'Posted revenue',
            'payments' => 'Collections',
            'balances' => 'Outstanding balances',
            'audits' => 'Night-audit reconciliation',
        ];
    }

    public function permission(string $type): string
    {
        if (! array_key_exists($type, $this->types())) {
            throw new InvalidArgumentException('Unknown report type.');
        }

        return in_array($type, ['revenue', 'payments', 'balances', 'audits'], true)
            ? 'reports.finance'
            : 'reports.operations';
    }

    public function canView(User $user, string $type): bool
    {
        return $user->can($this->permission($type))
            && ($type !== 'summary' || $user->can('reports.finance'));
    }

    /**
     * @param  array{status?: ?string, source?: ?string, room_type?: ?int, company?: ?int, promotion?: ?int}  $filters
     */
    public function query(Branch $branch, string $type, string $from, string $to, array $filters = []): Builder
    {
        if (! array_key_exists($type, $this->types())) {
            throw new InvalidArgumentException('Unknown report type.');
        }
        if ($type === 'forecast') {
            throw new InvalidArgumentException('The forecast uses date-based availability, not a database query.');
        }

        $branchId = $branch->getKey();
        $dayAfter = CarbonImmutable::parse($to)->addDay()->toDateString();

        if ($type === 'operations') {
            return DB::table('reservation_rooms as rr')
                ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
                ->join('rooms', 'rooms.id', '=', 'rr.room_id')
                ->join('guests', 'guests.id', '=', 'r.guest_id')
                ->where('rr.branch_id', $branchId)
                ->whereNull('r.deleted_at')
                ->where('rr.check_in', '<', $dayAfter)
                ->where('rr.check_out', '>=', $from)
                ->select('rr.id', 'r.id as reservation_id', 'rr.check_in as event_date', 'rr.check_out as extra', 'r.code as reference',
                    'guests.first_name', 'guests.last_name', 'rooms.number as subject',
                    'rr.stay_type as category', 'r.status')
                ->orderBy('rr.check_in')->orderBy('rr.id');
        }

        if ($type === 'reservations') {
            $start = CarbonImmutable::parse($from, $branch->timezone)->startOfDay()->utc();
            $end = CarbonImmutable::parse($to, $branch->timezone)->addDay()->startOfDay()->utc();

            return DB::table('reservations as r')
                ->join('guests', 'guests.id', '=', 'r.guest_id')
                ->leftJoin('companies', 'companies.id', '=', 'r.company_id')
                ->leftJoin('promo_codes', 'promo_codes.id', '=', 'r.promo_code_id')
                ->where('r.branch_id', $branchId)->whereNull('r.deleted_at')
                ->where('r.created_at', '>=', $start)->where('r.created_at', '<', $end)
                ->when($filters['status'] ?? null, fn (Builder $query, string $value) => $query->where('r.status', $value))
                ->when($filters['source'] ?? null, fn (Builder $query, string $value) => $query->where('r.source', $value))
                ->when($filters['company'] ?? null, fn (Builder $query, int $value) => $query->where('r.company_id', $value))
                ->when($filters['promotion'] ?? null, fn (Builder $query, int $value) => $query->where('r.promo_code_id', $value))
                ->when($filters['room_type'] ?? null, fn (Builder $query, int $value) => $query->whereExists(
                    fn (Builder $subquery) => $subquery->selectRaw('1')->from('reservation_rooms as selected_rooms')
                        ->join('rooms as selected_room', 'selected_room.id', '=', 'selected_rooms.room_id')
                        ->whereColumn('selected_rooms.reservation_id', 'r.id')->where('selected_room.room_type_id', $value)
                ))
                ->select('r.id', 'r.created_at as event_date', 'r.code as reference', 'guests.first_name', 'guests.last_name',
                    'r.source as category', 'r.status', 'r.total_amount as value', 'r.discount_amount as tax',
                    'companies.name as company', 'promo_codes.code as promotion')
                ->orderByDesc('r.created_at')->orderByDesc('r.id');
        }

        if (in_array($type, ['occupancy', 'summary'], true)) {
            $query = DB::table('report_occupancy_snapshots')
                ->where('branch_id', $branchId)->where('business_date', '>=', $from)->where('business_date', '<', $dayAfter)
                ->select('id', 'business_date as event_date', 'sellable_rooms as value',
                    'occupied_rooms as tax', 'unavailable_occupied_rooms as service', 'captured_at',
                    'out_of_order_rooms', 'blocked_rooms', 'inactive_rooms', 'day_only_rooms', 'manual_blocked_rooms')
                ->orderBy('business_date');

            if ($type === 'summary') {
                $roomRevenue = DB::table('folio_items as ri')
                    ->join('folios as rf', 'rf.id', '=', 'ri.folio_id')
                    ->leftJoin('folio_items as original_room_item', 'original_room_item.id', '=', 'ri.reverses_item_id')
                    ->join('room_nights as night', 'night.id', '=', DB::raw("CASE WHEN ri.source_type = 'room_night' THEN ri.source_id ELSE original_room_item.source_id END"))
                    ->join('reservation_rooms as rr', 'rr.id', '=', 'night.reservation_room_id')
                    ->where('ri.branch_id', $branchId)->where('ri.posted_on', '>=', $from)->where('ri.posted_on', '<', $dayAfter)
                    ->where('rf.currency', $branch->currency)->where('rr.stay_type', 'night')->whereNull('ri.voided_at')
                    ->where(fn (Builder $subquery) => $subquery
                        ->where('ri.source_type', 'room_night')->orWhere('original_room_item.source_type', 'room_night'))
                    ->selectRaw('DATE(ri.posted_on) as revenue_day, SUM(ri.amount) as revenue')
                    ->groupByRaw('DATE(ri.posted_on)');
                $query->leftJoinSub($roomRevenue, 'room_revenue', fn ($join) => $join
                    ->on('room_revenue.revenue_day', '=', DB::raw('DATE(report_occupancy_snapshots.business_date)')))
                    ->selectRaw('COALESCE(room_revenue.revenue, 0) as revenue');
            }

            return $query;
        }

        if ($type === 'revenue') {
            return DB::table('folio_items as item')
                ->join('folios', 'folios.id', '=', 'item.folio_id')
                ->leftJoin('folio_items as original', 'original.id', '=', 'item.reverses_item_id')
                ->where('item.branch_id', $branchId)->where('item.posted_on', '>=', $from)->where('item.posted_on', '<', $dayAfter)
                ->select('item.id', 'folios.id as folio_id', 'item.posted_on as event_date', 'folios.folio_no as reference', 'folios.currency', 'item.description as subject',
                    'item.type as status', 'item.amount as value', 'item.tax_amount as tax',
                    'item.service_amount as service', 'item.voided_at')
                ->selectRaw("CASE WHEN item.source_type = 'room_night' OR original.source_type = 'room_night' THEN 'room' ELSE 'other' END as category")
                ->orderBy('item.posted_on')->orderBy('item.id');
        }

        if ($type === 'payments') {
            return DB::table('payments')
                ->join('folios', 'folios.id', '=', 'payments.folio_id')
                ->join('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
                ->where('payments.branch_id', $branchId)
                ->where('payments.paid_at', '>=', $from.' 00:00:00')
                ->where('payments.paid_at', '<', $dayAfter.' 00:00:00')
                ->select('payments.id', 'folios.id as folio_id', 'payments.paid_at as event_date', 'folios.folio_no as reference', 'folios.currency',
                    'payment_methods.name as subject', 'payments.type as category', 'payments.status', 'payments.amount as value')
                ->orderBy('payments.paid_at')->orderBy('payments.id');
        }

        if ($type === 'balances') {
            $charges = DB::table('folio_items')->selectRaw('COALESCE(SUM(amount + tax_amount + service_amount), 0)')
                ->whereColumn('branch_id', 'folios.branch_id')->whereColumn('folio_id', 'folios.id')->whereNull('voided_at');
            $receipts = DB::table('payments')->selectRaw('COALESCE(SUM(amount), 0)')
                ->whereColumn('branch_id', 'folios.branch_id')->whereColumn('folio_id', 'folios.id')
                ->where('status', 'completed')->whereIn('type', ['payment', 'deposit']);
            $refunds = DB::table('payments')->selectRaw('COALESCE(SUM(amount), 0)')
                ->whereColumn('branch_id', 'folios.branch_id')->whereColumn('folio_id', 'folios.id')
                ->where('status', 'completed')->where('type', 'refund');

            $balances = DB::table('folios')
                ->leftJoin('guests', 'guests.id', '=', 'folios.guest_id')
                ->leftJoin('companies', 'companies.id', '=', 'folios.company_id')
                ->where('folios.branch_id', $branchId)->where('folios.status', '<>', 'void')
                ->select('folios.id', 'folios.opened_at as event_date', 'folios.folio_no as reference',
                    'folios.status', 'folios.currency', 'guests.first_name', 'guests.last_name', 'companies.name as company')
                ->selectSub($charges, 'value')->selectSub($receipts, 'tax')->selectSub($refunds, 'service');

            return DB::query()->fromSub($balances, 'report_balances')
                ->whereRaw('(CAST(value AS SIGNED) - CAST(tax AS SIGNED) + CAST(service AS SIGNED)) <> 0')
                ->orderBy('id');
        }

        $charges = DB::table('folio_items')->join('folios', 'folios.id', '=', 'folio_items.folio_id')
            ->selectRaw('DATE(folio_items.posted_on) as charge_day, SUM(folio_items.amount + tax_amount + service_amount) as charge_total')
            ->where('folio_items.branch_id', $branchId)->where('folios.currency', $branch->currency)
            ->where('folio_items.posted_on', '>=', $from)->where('folio_items.posted_on', '<', $dayAfter)
            ->whereNull('folio_items.voided_at')->groupByRaw('DATE(folio_items.posted_on)');
        $received = DB::table('payments')->join('folios', 'folios.id', '=', 'payments.folio_id')
            ->selectRaw("DATE(payments.paid_at) as payment_day, SUM(CASE WHEN payments.type = 'refund' THEN -CAST(payments.amount AS SIGNED) ELSE CAST(payments.amount AS SIGNED) END) as payment_total")
            ->where('payments.branch_id', $branchId)->where('folios.currency', $branch->currency)
            ->where('payments.paid_at', '>=', $from.' 00:00:00')->where('payments.paid_at', '<', $dayAfter.' 00:00:00')
            ->where('payments.status', 'completed')->groupByRaw('DATE(payments.paid_at)');

        return DB::table('night_audits')
            ->leftJoinSub($charges, 'audit_charges', fn ($join) => $join
                ->on('audit_charges.charge_day', '=', DB::raw('DATE(night_audits.business_date)')))
            ->leftJoinSub($received, 'audit_payments', fn ($join) => $join
                ->on('audit_payments.payment_day', '=', DB::raw('DATE(night_audits.business_date)')))
            ->where('night_audits.branch_id', $branchId)
            ->where('night_audits.business_date', '>=', $from)->where('night_audits.business_date', '<', $dayAfter)
            ->select('night_audits.id', 'night_audits.business_date as event_date', 'night_audits.status',
                'night_audits.started_at', 'night_audits.completed_at')
            ->selectRaw('COALESCE(audit_charges.charge_total, 0) as value, COALESCE(audit_payments.payment_total, 0) as tax')
            ->orderBy('night_audits.business_date');
    }

    /** @return Collection<int, object> */
    public function forecast(Branch $branch, string $from, string $to): Collection
    {
        $today = CarbonImmutable::today($branch->timezone);
        $start = CarbonImmutable::parse($from, $branch->timezone)->startOfDay();
        $end = CarbonImmutable::parse($to, $branch->timezone)->startOfDay();
        if ($start->lessThan($today)) {
            $start = $today;
        }
        if ($start->greaterThan($end)) {
            return collect();
        }

        $eligibleRooms = $branch->rooms()->where('is_active', true)->where('status', 'available')
            ->whereIn('stay_types', ['night', 'both'])->pluck('id')->flip();
        $blocked = [];
        $branch->roomBlocks()
            ->where('block_date', '>=', $start->toDateString())
            ->where('block_date', '<', $end->addDays(2)->toDateString())
            ->get(['room_id', 'block_date', 'period'])
            ->each(function ($block) use (&$blocked, $eligibleRooms): void {
                if ($eligibleRooms->has($block->room_id)) {
                    $blocked[$block->block_date->toDateString()][$block->period->value][$block->room_id] = true;
                }
            });
        $booked = [];
        DB::table('room_nights as rn')
            ->join('reservation_rooms as rr', 'rr.id', '=', 'rn.reservation_room_id')
            ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
            ->where('rn.branch_id', $branch->id)->whereNull('r.deleted_at')->where('rr.stay_type', 'night')
            ->whereIn('r.status', ['pending', 'confirmed', 'checked_in'])
            ->where('rn.stay_date', '>=', $start->toDateString())->where('rn.stay_date', '<', $end->addDay()->toDateString())
            ->select('rn.stay_date', 'rn.room_id', 'r.status')->orderBy('rn.id')->lazy()
            ->each(function ($night) use (&$booked): void {
                $date = substr($night->stay_date, 0, 10);
                $booked[$date][$night->status][$night->room_id] = true;
            });

        $rows = collect();
        for ($date = $start; $date->lessThanOrEqualTo($end); $date = $date->addDay()) {
            $dateString = $date->toDateString();
            $unavailable = ($blocked[$dateString]['pm'] ?? []) + ($blocked[$date->addDay()->toDateString()]['am'] ?? []);
            $rows->push((object) [
                'event_date' => $dateString,
                'capacity' => $eligibleRooms->count(),
                'available' => $eligibleRooms->count() - count($unavailable),
                'pending' => count($booked[$dateString]['pending'] ?? []),
                'confirmed' => count($booked[$dateString]['confirmed'] ?? []),
                'checked_in' => count($booked[$dateString]['checked_in'] ?? []),
            ]);
        }

        return $rows;
    }

    public function forecastPage(Branch $branch, string $from, string $to, int $page): LengthAwarePaginator
    {
        $rows = $this->forecast($branch, $from, $to);

        return new LengthAwarePaginator(
            $rows->forPage($page, 25)->values(),
            $rows->count(),
            25,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()],
        );
    }

    /** @return array<string, string> */
    public function row(string $type, object $record, Branch $branch, bool $showBookingValues): array
    {
        $money = fn ($amount): string => MoneyAmount::fromMinorUnits((int) $amount);
        $guest = trim(($record->first_name ?? '').' '.($record->last_name ?? ''));

        return match ($type) {
            'operations' => [
                'Arrival' => $record->event_date, 'Departure' => $record->extra,
                'Booking' => $record->reference, 'Guest' => $guest,
                'Room' => $record->subject, 'Stay type' => $record->category, 'Current status' => $record->status,
            ],
            'reservations' => array_merge([
                'Booked' => CarbonImmutable::parse($record->event_date, 'UTC')->setTimezone($branch->timezone)->format('Y-m-d H:i'),
                'Booking' => $record->reference, 'Guest' => $guest, 'Source' => $record->category,
                'Current status' => $record->status, 'Company' => $record->company ?? '',
                'Promotion' => $record->promotion ?? '',
            ], $showBookingValues ? [
                'Current configured currency' => $branch->currency, 'Booking value' => $money($record->value), 'Discount' => $money($record->tax),
            ] : []),
            'forecast' => [
                'Stay date' => $record->event_date, 'Current eligible inventory' => (string) $record->capacity,
                'Available overnight' => (string) $record->available, 'Pending rooms' => (string) $record->pending,
                'Confirmed rooms' => (string) $record->confirmed, 'Checked-in rooms' => (string) $record->checked_in,
            ],
            'occupancy' => [
                'Business date' => $record->event_date, 'Sellable rooms' => (string) $record->value,
                'Occupied sellable rooms' => (string) $record->tax,
                'Available sellable rooms' => (string) ((int) $record->value - (int) $record->tax),
                'Occupancy' => (int) $record->value > 0 ? number_format((int) $record->tax * 100 / (int) $record->value, 1).'%' : 'N/A',
                'Out of order' => (string) $record->out_of_order_rooms, 'Blocked' => (string) $record->blocked_rooms,
                'Inactive' => (string) $record->inactive_rooms, 'Day only' => (string) $record->day_only_rooms,
                'Manual block' => (string) $record->manual_blocked_rooms,
                'Occupied but unavailable' => (string) $record->service,
                'Captured (UTC)' => $record->captured_at,
            ],
            'summary' => [
                'Business date' => $record->event_date, 'Sellable rooms' => (string) $record->value,
                'Occupied sellable rooms' => (string) $record->tax,
                'Occupancy' => (int) $record->value > 0 ? number_format((int) $record->tax * 100 / (int) $record->value, 1).'%' : 'N/A',
                'Currency' => $branch->currency, 'Overnight room revenue' => $money($record->revenue),
                'Estimated ADR' => (int) $record->service === 0 && (int) $record->tax > 0 ? $money((int) round((int) $record->revenue / (int) $record->tax)) : 'N/A',
                'Estimated RevPAR' => (int) $record->service === 0 && (int) $record->value > 0 ? $money((int) round((int) $record->revenue / (int) $record->value)) : 'N/A',
            ],
            'revenue' => [
                'Posted date' => $record->event_date, 'Folio' => $record->reference, 'Description' => $record->subject,
                'Category' => $record->category, 'Type' => $record->status,
                'Voided' => $record->voided_at === null ? 'No' : 'Yes',
                'Currency' => $record->currency, 'Net' => $money($record->value),
                'Tax' => $money($record->tax), 'Service' => $money($record->service),
                'Total' => $money((int) $record->value + (int) $record->tax + (int) $record->service),
            ],
            'payments' => [
                'Paid at (branch local)' => $record->event_date, 'Folio' => $record->reference,
                'Method' => $record->subject, 'Type' => $record->category, 'Current status' => $record->status,
                'Currency' => $record->currency, 'Amount' => $money($record->value),
            ],
            'balances' => [
                'Folio' => $record->reference, 'Guest' => $guest, 'Company' => $record->company ?? '',
                'Current status' => $record->status, 'Currency' => $record->currency,
                'Charges' => $money($record->value), 'Payments and deposits' => $money($record->tax),
                'Refunds' => $money($record->service),
                'Balance' => $money((int) $record->value - (int) $record->tax + (int) $record->service),
            ],
            'audits' => [
                'Business date' => $record->event_date, 'Audit status' => $record->status,
                'Started' => $record->started_at ?? '', 'Completed' => $record->completed_at ?? '',
                'Currency' => $branch->currency, 'Posted charges' => $money($record->value),
                'Net collections' => $money($record->tax),
            ],
        };
    }

    /** @return array<int, string> */
    public function headers(string $type, bool $showBookingValues): array
    {
        return match ($type) {
            'operations' => ['Arrival', 'Departure', 'Booking', 'Guest', 'Room', 'Stay type', 'Current status'],
            'reservations' => array_merge(['Booked', 'Booking', 'Guest', 'Source', 'Current status', 'Company', 'Promotion'],
                $showBookingValues ? ['Current configured currency', 'Booking value', 'Discount'] : []),
            'forecast' => ['Stay date', 'Current eligible inventory', 'Available overnight', 'Pending rooms', 'Confirmed rooms', 'Checked-in rooms'],
            'occupancy' => ['Business date', 'Sellable rooms', 'Occupied sellable rooms', 'Available sellable rooms', 'Occupancy',
                'Out of order', 'Blocked', 'Inactive', 'Day only', 'Manual block', 'Occupied but unavailable', 'Captured (UTC)'],
            'summary' => ['Business date', 'Sellable rooms', 'Occupied sellable rooms', 'Occupancy', 'Currency', 'Overnight room revenue', 'Estimated ADR', 'Estimated RevPAR'],
            'revenue' => ['Posted date', 'Folio', 'Description', 'Category', 'Type', 'Voided', 'Currency', 'Net', 'Tax', 'Service', 'Total'],
            'payments' => ['Paid at (branch local)', 'Folio', 'Method', 'Type', 'Current status', 'Currency', 'Amount'],
            'balances' => ['Folio', 'Guest', 'Company', 'Current status', 'Currency', 'Charges', 'Payments and deposits', 'Refunds', 'Balance'],
            'audits' => ['Business date', 'Audit status', 'Started', 'Completed', 'Currency', 'Posted charges', 'Net collections'],
        };
    }

    /** @return array<int, string> */
    public function summaries(Builder $query, string $type, string $from, string $to, Branch $branch, bool $showBookingValues): array
    {
        $summary = [];

        if (in_array($type, ['occupancy', 'summary'], true)) {
            $records = (clone $query)->get();
            $days = CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
            $sellable = (int) $records->sum('value');
            $occupied = (int) $records->sum('tax');
            $summary[] = "Captured {$records->count()} of {$days} days.";
            $summary[] = $sellable > 0
                ? 'Snapshot occupancy: '.number_format($occupied * 100 / $sellable, 1).'% ('.$occupied.' / '.$sellable.' room-nights).'
                : 'Snapshot occupancy: N/A.';
            if ($records->sum('service') > 0) {
                $summary[] = 'Occupied rooms marked unavailable: '.$records->sum('service').'.';
            }
            if ($type === 'occupancy') {
                $summary[] = 'Unavailable room-days: out of order '.$records->sum('out_of_order_rooms')
                    .', blocked '.$records->sum('blocked_rooms').', inactive '.$records->sum('inactive_rooms')
                    .', day only '.$records->sum('day_only_rooms').', manual block '.$records->sum('manual_blocked_rooms').'.';
            }
            if ($type === 'summary') {
                $revenue = (int) $records->sum('revenue');
                $summary[] = 'Overnight room revenue for captured dates ('.$branch->currency.'): '.MoneyAmount::fromMinorUnits($revenue).'.';
                $hasUnavailableOccupied = $records->sum('service') > 0;
                $summary[] = 'Estimated ADR: '.(! $hasUnavailableOccupied && $occupied > 0 ? MoneyAmount::fromMinorUnits((int) round($revenue / $occupied)) : 'N/A')
                    .'; estimated RevPAR: '.(! $hasUnavailableOccupied && $sellable > 0 ? MoneyAmount::fromMinorUnits((int) round($revenue / $sellable)) : 'N/A').'.';
            }

            return $summary;
        }

        if ($type === 'reservations') {
            $summary[] = 'Bookings: '.(clone $query)->count();
            $sources = (clone $query)->reorder()->select('r.source')->selectRaw('COUNT(*) as total')->groupBy('r.source')->get();
            foreach ($sources as $source) {
                $summary[] = 'Source '.str_replace('_', ' ', $source->source).': '.$source->total.'.';
            }
            $statuses = (clone $query)->reorder()->select('r.status')->selectRaw('COUNT(*) as total')->groupBy('r.status')->get();
            foreach ($statuses as $status) {
                $summary[] = 'Status '.str_replace('_', ' ', $status->status).': '.$status->total.'.';
            }
            if ($showBookingValues) {
                $summary[] = 'Booking value (current): '.$branch->currency.' '.MoneyAmount::fromMinorUnits((clone $query)->sum('r.total_amount')).'.';
                $summary[] = 'Discounts: '.$branch->currency.' '.MoneyAmount::fromMinorUnits((clone $query)->sum('r.discount_amount')).'.';
            }
        } elseif ($type === 'operations') {
            $summary[] = 'Room assignments matching the stay range: '.(clone $query)->count().'.';
            $dayAfter = CarbonImmutable::parse($to)->addDay()->toDateString();
            $arrivals = (clone $query)->where('rr.check_in', '>=', $from)->where('rr.check_in', '<', $dayAfter)->count();
            $departures = (clone $query)->where('rr.check_out', '>=', $from)->where('rr.check_out', '<', $dayAfter)->count();
            $inHouse = (clone $query)->where('r.status', 'checked_in')->count();
            $dayStays = (clone $query)->where('rr.stay_type', 'day')->count();
            $exceptions = (clone $query)->whereIn('r.status', ['cancelled', 'no_show'])->count();
            $summary[] = "Room arrivals: {$arrivals}; departures: {$departures}; currently checked in: {$inHouse}.";
            $summary[] = "Day-stay assignments: {$dayStays}; cancelled/no-show assignments: {$exceptions}.";
        } elseif ($type === 'audits') {
            $count = (clone $query)->count();
            $days = CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
            $summary[] = "Audit records: {$count}; dates with no audit: ".($days - $count).'.';
        } elseif ($type === 'revenue') {
            $totals = (clone $query)->reorder()->whereNull('item.voided_at')
                ->select('folios.currency')
                ->selectRaw('SUM(item.amount) as net, SUM(item.tax_amount) as tax_total, SUM(item.service_amount) as service_total')
                ->groupBy('folios.currency')->get();
            foreach ($totals as $total) {
                $summary[] = $total->currency.' net '.MoneyAmount::fromMinorUnits($total->net)
                    .' + tax '.MoneyAmount::fromMinorUnits($total->tax_total)
                    .' + service '.MoneyAmount::fromMinorUnits($total->service_total).'.';
            }
            $categories = (clone $query)->reorder()->whereNull('item.voided_at')
                ->select('folios.currency')
                ->selectRaw("CASE WHEN item.source_type = 'room_night' OR original.source_type = 'room_night' THEN 'room' ELSE 'other' END as category")
                ->selectRaw('SUM(item.amount) as total')
                ->groupBy('folios.currency', 'category')
                ->get();
            foreach ($categories as $category) {
                $summary[] = ucfirst($category->category).' net: '.$category->currency.' '.MoneyAmount::fromMinorUnits($category->total).'.';
            }
        } elseif ($type === 'payments') {
            $totals = (clone $query)->reorder()->where('payments.status', 'completed')
                ->select('folios.currency', 'payments.type')->selectRaw('SUM(payments.amount) as total')
                ->groupBy('folios.currency', 'payments.type')->get();
            foreach ($totals as $total) {
                $summary[] = ucfirst($total->type).': '.$total->currency.' '.MoneyAmount::fromMinorUnits($total->total).'.';
            }
            $methods = (clone $query)->reorder()->where('payments.status', 'completed')
                ->select('folios.currency', 'payment_methods.name', 'payments.type')->selectRaw('SUM(payments.amount) as total')
                ->groupBy('folios.currency', 'payment_methods.name', 'payments.type')->get();
            foreach ($methods as $method) {
                $summary[] = $method->name.' '.str_replace('_', ' ', $method->type).': '.$method->currency.' '.MoneyAmount::fromMinorUnits($method->total).'.';
            }
        } elseif ($type === 'balances') {
            $totals = [];
            foreach ((clone $query)->cursor() as $record) {
                $balance = (int) $record->value - (int) $record->tax + (int) $record->service;
                $totals[$record->currency] ??= ['due' => 0, 'credit' => 0];
                $totals[$record->currency][$balance < 0 ? 'credit' : 'due'] += abs($balance);
            }
            foreach ($totals as $currency => $amounts) {
                $summary[] = $currency.' due '.MoneyAmount::fromMinorUnits($amounts['due'])
                    .'; credit '.MoneyAmount::fromMinorUnits($amounts['credit']).'.';
            }
        }

        return $summary;
    }
}
