<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HrReports
{
    public const TYPES = [
        'payroll' => 'Payroll register',
        'contributions' => 'Employee and employer contributions',
        'remittances' => 'Payroll remittances',
        'attendance' => 'Attendance',
        'leave' => 'Leave requests',
        'advances' => 'Issued advances and current balances',
        'bonuses' => 'Bonus awards',
    ];

    /** @return array<string, string> */
    public function available(User $user): array
    {
        return array_filter(self::TYPES, fn (string $title, string $type): bool => $this->canView($user, $type), ARRAY_FILTER_USE_BOTH);
    }

    public function canView(User $user, string $type): bool
    {
        if (! $user->can('hr.reports.view')) {
            return false;
        }

        return match ($type) {
            'payroll', 'contributions', 'remittances' => $user->can('hr.payroll.view'),
            'attendance' => $user->can('hr.employees.view') && $user->can('hr.attendance.view'),
            'leave' => $user->can('hr.employees.view') && $user->can('hr.leave.view'),
            'advances' => $user->can('hr.employees.view') && $user->can('hr.advances.view'),
            'bonuses' => $user->can('hr.employees.view') && $user->can('hr.bonuses.view') && $user->can('hr.payroll.view'),
            default => false,
        };
    }

    /** @param array<string, mixed> $input
     * @return array{type: string, from: string, to: string}
     */
    public function validate(array $input): array
    {
        $data = Validator::make($input, [
            'type' => ['required', Rule::in(array_keys(self::TYPES))],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();
        if (CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) > 365) {
            throw ValidationException::withMessages(['to' => 'Choose a date range of at most 366 days.']);
        }

        return $data;
    }

    /** @param array{type: string, from: string, to: string} $filters
     * @return array{title: string, headers: list<string>, rows: list<list<string>>, note: string}
     */
    public function report(Branch $branch, User $user, array $filters): array
    {
        $filters = $this->validate($filters);
        $type = $filters['type'];
        if ($user->current_branch_id !== $branch->id || ! $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists()
            || ! $this->canView($user, $type)) {
            throw new AuthorizationException;
        }
        $from = $filters['from'];
        $to = $filters['to'];
        $rows = [];
        $money = fn ($amount): string => MoneyAmount::fromMinorUnits((int) $amount);

        if (in_array($type, ['payroll', 'contributions'], true)) {
            $lines = DB::table('hr_payroll_lines as line')->join('hr_payroll_periods as period', 'period.id', '=', 'line.period_id')
                ->where('period.branch_id', $branch->id)->whereIn('period.status', ['approved', 'paid'])->whereBetween('period.ends_on', [$from, $to])
                ->orderBy('period.ends_on')->orderBy('line.employee_name')->orderBy('line.id')
                ->get(['line.*', 'period.starts_on', 'period.ends_on', 'period.status']);
            foreach ($lines as $line) {
                if ($type === 'payroll') {
                    $gross = $line->basic + $line->premium + $line->bonus + $line->other_earnings + $line->service_charge;
                    $deductions = $line->sss + $line->philhealth + $line->pagibig + $line->tax + $line->other_deductions + $line->advance_repayment;
                    $employer = $line->employer_sss + $line->employer_philhealth + $line->employer_pagibig + $line->employer_other;
                    $rows[] = [$line->starts_on, $line->ends_on, $line->employee_number, $line->employee_name, $money($gross), $money($line->service_charge), $money($deductions), $money($gross - $deductions), $money($employer), $line->status];
                } else {
                    $rows[] = [$line->starts_on, $line->ends_on, $line->employee_number, $line->employee_name,
                        $money($line->sss), $money($line->employer_sss), $money($line->philhealth), $money($line->employer_philhealth),
                        $money($line->pagibig), $money($line->employer_pagibig), $money($line->tax), $money($line->employer_other)];
                }
            }
            $headers = $type === 'payroll'
                ? ['From', 'To', 'Employee number', 'Employee', 'Gross', 'Service charge share', 'Deductions', 'Net', 'Employer contributions', 'Status']
                : ['From', 'To', 'Employee number', 'Employee', 'SSS employee', 'SSS employer', 'PhilHealth employee', 'PhilHealth employer', 'Pag-IBIG employee', 'Pag-IBIG employer', 'Tax', 'Other employer'];
            $note = 'Currently approved and paid periods ending within the selected dates; voided periods are excluded even if voided later. Amounts are manually reviewed; figures are not statutory filings or an as-of historical report.';
        } elseif ($type === 'remittances') {
            $records = DB::table('hr_payroll_remittances as remittance')->join('hr_payroll_periods as period', 'period.id', '=', 'remittance.period_id')
                ->where('period.branch_id', $branch->id)->whereIn('period.status', ['approved', 'paid'])->whereBetween('remittance.paid_on', [$from, $to])
                ->orderBy('remittance.paid_on')->orderBy('remittance.id')->get(['remittance.*', 'period.starts_on', 'period.ends_on']);
            foreach ($records as $record) {
                $rows[] = [$record->paid_on, $record->starts_on, $record->ends_on, $record->category, $money($record->amount)];
            }
            $headers = ['Paid on', 'Period from', 'Period to', 'Category', 'Amount'];
            $note = 'Recorded remittances paid within the selected dates, excluding payroll that is currently voided. This is not an as-of historical report.';
        } elseif ($type === 'attendance') {
            $records = DB::table('employee_attendances as attendance')->join('employees', function ($join): void {
                $join->on('employees.id', '=', 'attendance.employee_id')->on('employees.branch_id', '=', 'attendance.branch_id');
            })->where('attendance.branch_id', $branch->id)->whereBetween('attendance.work_date', [$from, $to])
                ->orderBy('attendance.work_date')->orderBy('employees.last_name')->orderBy('attendance.id')
                ->get(['attendance.*', 'employees.employee_number', 'employees.first_name', 'employees.last_name']);
            foreach ($records as $record) {
                $rows[] = [$record->work_date, $record->employee_number, trim($record->first_name.' '.$record->last_name), $record->status,
                    $record->starts_at ?? '', $record->ends_at ?? '', (string) $record->late_minutes, (string) $record->overtime_minutes, $record->approved_at === null ? 'Pending' : 'Approved'];
            }
            $headers = ['Date', 'Employee number', 'Employee', 'Status', 'Start', 'End', 'Late minutes', 'Overtime minutes', 'Review'];
            $note = 'Current attendance records, including unapproved entries.';
        } elseif ($type === 'leave') {
            $records = DB::table('hr_leave_requests as leave')->join('employees', function ($join): void {
                $join->on('employees.id', '=', 'leave.employee_id')->on('employees.branch_id', '=', 'leave.branch_id');
            })->where('leave.branch_id', $branch->id)->where('leave.starts_on', '<=', $to)->where('leave.ends_on', '>=', $from)
                ->orderBy('leave.starts_on')->orderBy('leave.id')->get(['leave.*', 'employees.employee_number', 'employees.first_name', 'employees.last_name']);
            foreach ($records as $record) {
                $rows[] = [$record->starts_on, $record->ends_on, $record->employee_number, trim($record->first_name.' '.$record->last_name),
                    $record->leave_type, (string) ($record->half_days / 2), $record->status];
            }
            $headers = ['From', 'To', 'Employee number', 'Employee', 'Leave type', 'Days', 'Status'];
            $note = 'Requests overlapping the selected dates; days are the entire request, not prorated to the filter.';
        } elseif ($type === 'advances') {
            $repayments = DB::table('hr_payroll_lines as line')->join('hr_payroll_periods as period', 'period.id', '=', 'line.period_id')
                ->where('period.branch_id', $branch->id)->whereIn('period.status', ['approved', 'paid'])->whereNotNull('line.advance_id')
                ->groupBy('line.advance_id')->selectRaw('line.advance_id, SUM(line.advance_repayment) as repaid');
            $records = DB::table('hr_employee_advances as advance')->join('employees', function ($join): void {
                $join->on('employees.id', '=', 'advance.employee_id')->on('employees.branch_id', '=', 'advance.branch_id');
            })->leftJoinSub($repayments, 'repayments', 'repayments.advance_id', '=', 'advance.id')
                ->where('advance.branch_id', $branch->id)->where('advance.status', 'issued')->whereBetween('advance.issued_on', [$from, $to])
                ->orderBy('advance.issued_on')->orderBy('advance.id')
                ->get(['advance.*', 'employees.employee_number', 'employees.first_name', 'employees.last_name', 'repayments.repaid']);
            foreach ($records as $record) {
                $rows[] = [$record->issued_on, (string) $record->id, $record->employee_number, trim($record->first_name.' '.$record->last_name),
                    $money($record->amount), $money($record->repaid ?? 0), $money($record->amount - (int) $record->repaid)];
            }
            $headers = ['Issued on', 'Advance', 'Employee number', 'Employee', 'Issued', 'Repaid', 'Current balance'];
            $note = 'Advances issued during the selected dates; balances include all approved repayments to date, not just the selected range.';
        } else {
            $start = CarbonImmutable::parse($from, $branch->timezone)->startOfDay()->utc();
            $end = CarbonImmutable::parse($to, $branch->timezone)->addDay()->startOfDay()->utc();
            $records = DB::table('hr_bonus_awards as award')->join('employees', function ($join): void {
                $join->on('employees.id', '=', 'award.employee_id')->on('employees.branch_id', '=', 'award.branch_id');
            })->where('award.branch_id', $branch->id)->where('award.created_at', '>=', $start)->where('award.created_at', '<', $end)
                ->orderBy('award.created_at')->orderBy('award.id')->get(['award.*', 'employees.employee_number', 'employees.first_name', 'employees.last_name']);
            foreach ($records as $record) {
                $rows[] = [CarbonImmutable::parse($record->created_at, 'UTC')->setTimezone($branch->timezone)->toDateString(),
                    $record->employee_number, trim($record->first_name.' '.$record->last_name), $record->category, (string) $record->year, $money($record->amount), $record->status];
            }
            $headers = ['Requested on', 'Employee number', 'Employee', 'Category', 'Year', 'Amount', 'Status'];
            $note = 'Awards requested within the selected dates, shown with their current status; approval does not mean payment.';
        }

        return ['title' => self::TYPES[$type], 'headers' => $headers, 'rows' => $rows, 'note' => $note];
    }
}
