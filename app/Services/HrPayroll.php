<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

class HrPayroll
{
    public const AMOUNTS = ['basic', 'premium', 'bonus', 'other_earnings', 'service_charge', 'sss', 'philhealth', 'pagibig', 'tax', 'other_deductions', 'advance_repayment', 'employer_sss', 'employer_philhealth', 'employer_pagibig', 'employer_other'];

    public const DEFAULT_FIELDS = [
        'basic' => 'Basic pay',
        'sss' => 'Employee SSS',
        'philhealth' => 'Employee PhilHealth',
        'pagibig' => 'Employee Pag-IBIG',
        'tax' => 'Withholding tax',
        'employer_sss' => 'Employer SSS',
        'employer_philhealth' => 'Employer PhilHealth',
        'employer_pagibig' => 'Employer Pag-IBIG',
    ];

    public const REMITTANCE_CATEGORIES = [
        'sss' => ['sss', 'employer_sss'],
        'philhealth' => ['philhealth', 'employer_philhealth'],
        'pagibig' => ['pagibig', 'employer_pagibig'],
        'tax' => ['tax'],
        'other' => ['other_deductions', 'employer_other'],
    ];

    public function __construct(private AccountingLedger $ledger, private HrAdvances $advances) {}

    public function createPeriod(Branch $branch, User $actor, string $start, string $end): int
    {
        $this->authorize($branch, $actor, 'hr.payroll.manage');
        Validator::make(compact('start', 'end'), [
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
        ])->validate();

        return DB::transaction(function () use ($branch, $actor, $start, $end): int {
            $this->lockBranch($branch);
            if (DB::table('hr_payroll_periods')->where('branch_id', $branch->id)
                ->where('status', '!=', 'voided')
                ->where('starts_on', '<=', $end)->where('ends_on', '>=', $start)->exists()) {
                throw ValidationException::withMessages(['start' => 'Payroll periods cannot overlap.']);
            }
            $id = DB::table('hr_payroll_periods')->insertGetId([
                'branch_id' => $branch->id, 'starts_on' => $start, 'ends_on' => $end,
                'status' => 'draft', 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($id, $actor, 'created');

            return $id;
        }, attempts: 3);
    }

    /** @param array<string, int> $amounts */
    public function saveLine(Branch $branch, User $actor, int $periodId, int $employeeId, array $amounts, ?int $advanceId = null, ?int $bonusAwardId = null): void
    {
        $this->authorize($branch, $actor, 'hr.payroll.manage');
        $rules = ['amounts' => ['required', 'array:'.implode(',', self::AMOUNTS)]];
        foreach (self::AMOUNTS as $field) {
            $rules["amounts.$field"] = ['required', 'integer', 'min:0', 'max:100000000000'];
        }
        Validator::make(compact('amounts'), $rules)->validate();
        $gross = $amounts['basic'] + $amounts['premium'] + $amounts['bonus'] + $amounts['other_earnings'] + $amounts['service_charge'];
        $deductions = $amounts['sss'] + $amounts['philhealth'] + $amounts['pagibig'] + $amounts['tax'] + $amounts['other_deductions'] + $amounts['advance_repayment'];
        if ($gross <= 0 || $deductions > $gross) {
            throw ValidationException::withMessages(['amounts' => 'Gross pay must be positive and deductions cannot exceed gross pay.']);
        }
        if (($amounts['advance_repayment'] > 0) !== ($advanceId !== null)) {
            throw ValidationException::withMessages(['advanceId' => 'Select an advance exactly when an advance repayment is entered.']);
        }
        if ($advanceId !== null && ! $actor->can('hr.advances.view')) {
            throw new AuthorizationException;
        }
        if ($bonusAwardId !== null && ! $actor->can('hr.bonuses.view')) {
            throw new AuthorizationException;
        }
        DB::transaction(function () use ($branch, $actor, $periodId, $employeeId, $amounts, $advanceId, $bonusAwardId): void {
            $this->lockBranch($branch);
            $this->period($branch, $periodId, 'draft');
            $employee = DB::table('employees')->where('branch_id', $branch->id)->where('id', $employeeId)->first();
            if ($employee === null) {
                throw ValidationException::withMessages(['employeeId' => 'Select an employee from this branch.']);
            }
            if ($advanceId !== null) {
                $advance = DB::table('hr_employee_advances')->where('branch_id', $branch->id)->where('id', $advanceId)
                    ->where('employee_id', $employeeId)->where('status', 'issued')->first();
                if ($advance === null || $amounts['advance_repayment'] > $this->advances->balance($branch, $advanceId)) {
                    throw ValidationException::withMessages(['advanceId' => 'Select an issued advance for this employee with sufficient outstanding balance.']);
                }
            }
            if ($bonusAwardId !== null) {
                $this->assertBonusAvailable($branch, $periodId, $employeeId, $bonusAwardId, $amounts['bonus']);
            }
            $old = DB::table('hr_payroll_lines')->where('period_id', $periodId)->where('employee_id', $employeeId)->first();
            $data = $amounts + [
                'employee_name' => trim($employee->first_name.' '.$employee->last_name),
                'employee_number' => $employee->employee_number, 'advance_id' => $advanceId, 'bonus_award_id' => $bonusAwardId, 'recorded_by' => $actor->id, 'updated_at' => now(),
            ];
            if ($old === null) {
                DB::table('hr_payroll_lines')->insert($data + ['period_id' => $periodId, 'employee_id' => $employeeId, 'created_at' => now()]);
            } else {
                DB::table('hr_payroll_lines')->where('id', $old->id)->update($data);
            }
            $this->event($periodId, $actor, 'line_saved', ['employee_id' => $employeeId, 'previous' => $old ? array_intersect_key((array) $old, array_flip([...self::AMOUNTS, 'advance_id', 'bonus_award_id'])) : null, 'amounts' => $amounts, 'advance_id' => $advanceId, 'bonus_award_id' => $bonusAwardId]);
        }, attempts: 3);
    }

    public function submit(Branch $branch, User $actor, int $periodId): void
    {
        $this->authorize($branch, $actor, 'hr.payroll.manage');
        DB::transaction(function () use ($branch, $actor, $periodId): void {
            $this->lockBranch($branch);
            $period = $this->period($branch, $periodId, 'draft');
            $lines = DB::table('hr_payroll_lines')->where('period_id', $periodId)->get();
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['period' => 'Add at least one payroll line before submitting.']);
            }
            $employeeIds = $lines->pluck('employee_id')->all();
            $attendanceByEmployee = DB::table('employee_attendances')->where('branch_id', $branch->id)->whereIn('employee_id', $employeeIds)
                ->whereBetween('work_date', [$period->starts_on, $period->ends_on])->orderBy('work_date')->get()->groupBy('employee_id');
            $schedulesByEmployee = DB::table('hr_schedules')->where('branch_id', $branch->id)->whereIn('employee_id', $employeeIds)
                ->whereBetween('work_date', [$period->starts_on, $period->ends_on])->orderBy('work_date')->get()->groupBy('employee_id');
            $employmentByEmployee = DB::table('hr_employment_changes')->where('branch_id', $branch->id)->whereIn('employee_id', $employeeIds)
                ->where('effective_on', '<=', $period->ends_on)->orderBy('effective_on')->orderBy('id')->get()->groupBy('employee_id');
            $salaryByEmployee = DB::table('hr_salary_changes')->where('branch_id', $branch->id)->whereIn('employee_id', $employeeIds)
                ->where('effective_on', '<=', $period->ends_on)->orderBy('effective_on')->orderBy('id')->get()->groupBy('employee_id');
            $leaveByEmployee = DB::table('hr_leave_requests')->where('branch_id', $branch->id)->whereIn('employee_id', $employeeIds)
                ->where('status', 'approved')->where('starts_on', '<=', $period->ends_on)->where('ends_on', '>=', $period->starts_on)
                ->orderBy('starts_on')->get(['employee_id', 'starts_on', 'ends_on', 'half_days'])->groupBy('employee_id');
            if (DB::table('hr_leave_requests')->where('branch_id', $branch->id)->whereIn('employee_id', $employeeIds)
                ->where('status', 'pending')->where('starts_on', '<=', $period->ends_on)->where('ends_on', '>=', $period->starts_on)->exists()) {
                throw ValidationException::withMessages(['period' => 'Review pending leave requests for included employees before submitting payroll.']);
            }
            $holidays = DB::table('hr_holidays')->where('branch_id', $branch->id)->whereNull('voided_at')
                ->whereBetween('holiday_date', [$period->starts_on, $period->ends_on])->orderBy('holiday_date')->orderBy('id')->get();
            foreach ($lines as $line) {
                if ($line->bonus_award_id !== null) {
                    $this->assertBonusAvailable($branch, $periodId, (int) $line->employee_id, (int) $line->bonus_award_id, (int) $line->bonus);
                }
                $attendance = $attendanceByEmployee->get($line->employee_id, collect());
                if ($attendance->contains(fn (object $entry): bool => $entry->approved_at === null)) {
                    throw ValidationException::withMessages(['period' => 'Every recorded attendance entry for included employees must be reviewed before submission.']);
                }
                $schedules = $schedulesByEmployee->get($line->employee_id, collect());
                if ($schedules->contains(fn (object $schedule): bool => ! $schedule->is_rest_day && ! $attendance->contains('work_date', $schedule->work_date))) {
                    throw ValidationException::withMessages(['period' => 'Scheduled work days for included employees need attendance before submission.']);
                }
                $employment = $employmentByEmployee->get($line->employee_id, collect());
                $salary = $salaryByEmployee->get($line->employee_id, collect());
                $leave = $leaveByEmployee->get($line->employee_id, collect());
                DB::table('hr_payroll_snapshots')->insert([
                    'period_id' => $periodId, 'line_id' => $line->id,
                    'inputs' => json_encode(compact('attendance', 'schedules', 'employment', 'salary', 'leave', 'holidays'), JSON_THROW_ON_ERROR),
                    'submitted_by' => $actor->id, 'created_at' => now(),
                ]);
            }
            DB::table('hr_payroll_periods')->where('id', $periodId)->update(['status' => 'submitted', 'submitted_by' => $actor->id, 'updated_at' => now()]);
            $this->event($periodId, $actor, 'submitted');
        }, attempts: 3);
    }

    public function returnToDraft(Branch $branch, User $actor, int $periodId, string $reason): void
    {
        $this->authorize($branch, $actor, 'hr.payroll.approve');
        Validator::make(compact('reason'), ['reason' => ['required', 'string', 'max:255']])->validate();
        DB::transaction(function () use ($branch, $actor, $periodId, $reason): void {
            $this->lockBranch($branch);
            $this->period($branch, $periodId, 'submitted');
            DB::table('hr_payroll_periods')->where('id', $periodId)->update(['status' => 'draft', 'submitted_by' => null, 'updated_at' => now()]);
            $this->event($periodId, $actor, 'returned', ['reason' => $reason]);
        }, attempts: 3);
    }

    public function approve(Branch $branch, User $actor, int $periodId, string $date, int $expenseId, int $payableId, int $statutoryId, bool $reviewed, ?int $serviceChargeId = null): void
    {
        $this->authorize($branch, $actor, 'hr.payroll.approve');
        Validator::make(compact('date', 'reviewed'), ['date' => ['required', 'date_format:Y-m-d'], 'reviewed' => ['accepted']])->validate();
        DB::transaction(function () use ($branch, $actor, $periodId, $date, $expenseId, $payableId, $statutoryId, $serviceChargeId): void {
            $this->lockBranch($branch);
            $period = $this->period($branch, $periodId, 'submitted');
            if ((int) $period->submitted_by === $actor->id || (int) $period->created_by === $actor->id
                || DB::table('hr_payroll_events')->where('period_id', $periodId)->where('event', 'line_saved')->where('actor_id', $actor->id)->exists()) {
                throw ValidationException::withMessages(['period' => 'Payroll must be approved by someone other than its preparer.']);
            }
            if ($date < $period->ends_on) {
                throw ValidationException::withMessages(['date' => 'Posting date cannot precede the end of the payroll period.']);
            }
            $this->account($branch, $expenseId, 'expense');
            $this->account($branch, $payableId, 'liability');
            $this->account($branch, $statutoryId, 'liability');
            if ($payableId === $statutoryId) {
                throw ValidationException::withMessages(['accounts' => 'Payroll and deduction liabilities must use different accounts.']);
            }
            $totals = $this->totals($periodId);
            if ($totals['service_charge'] > 0) {
                if ($serviceChargeId === null || in_array($serviceChargeId, [$payableId, $statutoryId], true)) {
                    throw ValidationException::withMessages(['serviceChargeId' => 'Select a separate service charge liability account.']);
                }
                $this->account($branch, $serviceChargeId, 'liability');
            } elseif ($serviceChargeId !== null) {
                throw ValidationException::withMessages(['serviceChargeId' => 'Do not select a service charge account when no service charges are included.']);
            }
            $advanceCredits = [];
            foreach (DB::table('hr_payroll_lines')->where('period_id', $periodId)->where('advance_repayment', '>', 0)->get() as $line) {
                $advance = DB::table('hr_employee_advances')->where('branch_id', $branch->id)->where('id', $line->advance_id)
                    ->where('employee_id', $line->employee_id)->where('status', 'issued')->first();
                if ($advance === null || $advance->issued_on > $date || $line->advance_repayment > $this->advances->balance($branch, (int) $line->advance_id)) {
                    throw ValidationException::withMessages(['period' => 'An advance repayment is invalid, exceeds its balance, or predates the advance.']);
                }
                $accountId = (int) $advance->receivable_account_id;
                $advanceCredits[$accountId] = ($advanceCredits[$accountId] ?? 0) + $line->advance_repayment;
            }
            $lines = [];
            $expense = $totals['gross'] - $totals['service_charge'] + $totals['employer'];
            if ($expense > 0) {
                $lines[] = ['account_id' => $expenseId, 'debit' => $expense, 'credit' => 0];
            }
            if ($totals['service_charge'] > 0) {
                $lines[] = ['account_id' => $serviceChargeId, 'debit' => $totals['service_charge'], 'credit' => 0];
            }
            if ($totals['net'] > 0) {
                $lines[] = ['account_id' => $payableId, 'debit' => 0, 'credit' => $totals['net']];
            }
            if ($totals['deductions'] - $totals['advances'] + $totals['employer'] > 0) {
                $lines[] = ['account_id' => $statutoryId, 'debit' => 0, 'credit' => $totals['deductions'] - $totals['advances'] + $totals['employer']];
            }
            foreach ($advanceCredits as $accountId => $amount) {
                $lines[] = ['account_id' => $accountId, 'debit' => 0, 'credit' => $amount];
            }
            $entryId = $this->ledger->post($branch, $date, 'Payroll '.$period->starts_on.' to '.$period->ends_on, $lines, $actor, 'hr_payroll_accrual', $periodId);
            DB::table('hr_payroll_periods')->where('id', $periodId)->update([
                'status' => 'approved', 'approved_by' => $actor->id, 'approved_on' => $date,
                'journal_entry_id' => $entryId, 'payroll_liability_account_id' => $payableId,
                'deduction_liability_account_id' => $statutoryId, 'service_charge_liability_account_id' => $serviceChargeId, 'updated_at' => now(),
            ]);
            $this->event($periodId, $actor, 'approved', ['journal_entry_id' => $entryId]);
        }, attempts: 3);
    }

    public function pay(Branch $branch, User $actor, int $periodId, string $date, int $methodId): void
    {
        $this->authorize($branch, $actor, 'hr.payroll.pay');
        Validator::make(compact('date'), ['date' => ['required', 'date_format:Y-m-d']])->validate();
        DB::transaction(function () use ($branch, $actor, $periodId, $date, $methodId): void {
            $this->lockBranch($branch);
            $period = $this->period($branch, $periodId, 'approved');
            if ($date < $period->approved_on) {
                throw ValidationException::withMessages(['date' => 'Payment cannot precede payroll posting.']);
            }
            $method = DB::table('payment_methods')->where('branch_id', $branch->id)->where('id', $methodId)->where('is_active', true)->first();
            if ($method === null || $method->accounting_account_id === null) {
                throw ValidationException::withMessages(['methodId' => 'Select a mapped, active payment method in this branch.']);
            }
            $this->account($branch, (int) $method->accounting_account_id, 'asset', true);
            $net = $this->totals($periodId)['net'];
            if ($net <= 0) {
                throw ValidationException::withMessages(['period' => 'This payroll has no net amount to pay.']);
            }
            $entryId = $this->ledger->post($branch, $date, 'Payroll payment '.$period->starts_on.' to '.$period->ends_on, [
                ['account_id' => (int) $period->payroll_liability_account_id, 'debit' => $net, 'credit' => 0],
                ['account_id' => (int) $method->accounting_account_id, 'debit' => 0, 'credit' => $net],
            ], $actor, 'hr_payroll_payment', $periodId);
            DB::table('hr_payroll_periods')->where('id', $periodId)->update([
                'status' => 'paid', 'paid_by' => $actor->id, 'paid_on' => $date, 'payment_entry_id' => $entryId, 'updated_at' => now(),
            ]);
            $this->event($periodId, $actor, 'paid', ['journal_entry_id' => $entryId, 'payment_method_id' => $methodId]);
        }, attempts: 3);
    }

    public function voidPosted(Branch $branch, User $actor, int $periodId, string $date, string $reason, bool $confirmed): void
    {
        $this->authorize($branch, $actor, 'hr.payroll.approve');
        Validator::make(compact('date', 'reason', 'confirmed'), [
            'date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:255'],
            'confirmed' => ['accepted'],
        ])->validate();
        DB::transaction(function () use ($branch, $actor, $periodId, $date, $reason): void {
            $this->lockBranch($branch);
            $period = DB::table('hr_payroll_periods')->where('branch_id', $branch->id)->where('id', $periodId)->lockForUpdate()->first();
            if ($period === null || ! in_array($period->status, ['approved', 'paid'], true) || $period->journal_entry_id === null) {
                throw ValidationException::withMessages(['period' => 'Only posted payroll can be voided.']);
            }
            if (($period->status === 'paid') !== ($period->payment_entry_id !== null)) {
                throw ValidationException::withMessages(['period' => 'Payroll payment status does not match its journal entry.']);
            }
            $remittances = DB::table('hr_payroll_remittances')->where('period_id', $periodId)->orderBy('id')->get();
            if ($period->payment_entry_id !== null) {
                $this->authorize($branch, $actor, 'hr.payroll.pay');
            }
            if ($remittances->isNotEmpty()) {
                $this->authorize($branch, $actor, 'hr.payroll.remit');
            }
            $reversals = [];
            foreach ($remittances as $remittance) {
                if ($remittance->journal_entry_id === null) {
                    throw ValidationException::withMessages(['period' => 'A remittance is missing its journal entry.']);
                }
                $reversals[] = $this->ledger->reverseHrSource($branch, (int) $remittance->journal_entry_id, $date, $reason, $actor, 'hr_payroll_remittance', (int) $remittance->id);
            }
            if ($period->payment_entry_id !== null) {
                $reversals[] = $this->ledger->reverseHrSource($branch, (int) $period->payment_entry_id, $date, $reason, $actor, 'hr_payroll_payment', $periodId);
            }
            $reversals[] = $this->ledger->reverseHrSource($branch, (int) $period->journal_entry_id, $date, $reason, $actor, 'hr_payroll_accrual', $periodId);
            DB::table('hr_payroll_periods')->where('id', $periodId)->update(['status' => 'voided', 'updated_at' => now()]);
            $this->event($periodId, $actor, 'voided', ['date' => $date, 'reason' => $reason, 'reversal_entry_ids' => $reversals]);
        }, attempts: 3);
    }

    public function remit(Branch $branch, User $actor, int $periodId, string $category, int $amount, string $date, int $methodId, string $requestKey): void
    {
        $this->authorize($branch, $actor, 'hr.payroll.remit');
        Validator::make(compact('category', 'amount', 'date', 'methodId', 'requestKey'), [
            'category' => ['required', Rule::in(array_keys(self::REMITTANCE_CATEGORIES))],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'date' => ['required', 'date_format:Y-m-d'], 'methodId' => ['required', 'integer', 'min:1'],
            'requestKey' => ['required', 'uuid'],
        ])->validate();
        DB::transaction(function () use ($branch, $actor, $periodId, $category, $amount, $date, $methodId, $requestKey): void {
            $this->lockBranch($branch);
            $period = DB::table('hr_payroll_periods')->where('branch_id', $branch->id)->where('id', $periodId)->lockForUpdate()->first();
            if ($period === null || ! in_array($period->status, ['approved', 'paid'], true)) {
                throw ValidationException::withMessages(['period' => 'Only approved payroll can be remitted.']);
            }
            if (DB::table('hr_payroll_remittances')->where('request_key', $requestKey)->exists()) {
                throw ValidationException::withMessages(['remittance' => 'This remittance request was already recorded.']);
            }
            if ($date < $period->approved_on) {
                throw ValidationException::withMessages(['date' => 'Remittance cannot precede payroll posting.']);
            }
            $balances = $this->remittanceBalances($branch, $periodId);
            if ($amount > $balances[$category]['remaining']) {
                throw ValidationException::withMessages(['remittance' => 'The amount exceeds the remaining liability for this category.']);
            }
            $method = DB::table('payment_methods')->where('branch_id', $branch->id)->where('id', $methodId)->where('is_active', true)->first();
            if ($method === null || $method->accounting_account_id === null) {
                throw ValidationException::withMessages(['methodId' => 'Select a mapped, active payment method in this branch.']);
            }
            $this->account($branch, (int) $method->accounting_account_id, 'asset', true);
            $id = DB::table('hr_payroll_remittances')->insertGetId([
                'period_id' => $periodId, 'category' => $category, 'amount' => $amount,
                'request_key' => $requestKey, 'paid_on' => $date, 'payment_method_id' => $methodId,
                'recorded_by' => $actor->id, 'created_at' => now(),
            ]);
            $entryId = $this->ledger->post($branch, $date, 'Payroll remittance '.$category.' #'.$id, [
                ['account_id' => (int) $period->deduction_liability_account_id, 'debit' => $amount, 'credit' => 0],
                ['account_id' => (int) $method->accounting_account_id, 'debit' => 0, 'credit' => $amount],
            ], $actor, 'hr_payroll_remittance', $id);
            DB::table('hr_payroll_remittances')->where('id', $id)->update(['journal_entry_id' => $entryId]);
            $this->event($periodId, $actor, 'remitted', ['remittance_id' => $id, 'category' => $category, 'journal_entry_id' => $entryId]);
        }, attempts: 3);
    }

    /** @return array<string, array{due: int, paid: int, remaining: int}> */
    public function remittanceBalances(Branch $branch, int $periodId): array
    {
        if (! DB::table('hr_payroll_periods')->where('branch_id', $branch->id)->where('id', $periodId)->exists()) {
            throw ValidationException::withMessages(['period' => 'Payroll period is unavailable.']);
        }
        $lines = DB::table('hr_payroll_lines')->where('period_id', $periodId)->get();
        $paid = DB::table('hr_payroll_remittances')->where('period_id', $periodId)->groupBy('category')
            ->selectRaw('category, SUM(amount) as total')->pluck('total', 'category');
        $result = [];
        foreach (self::REMITTANCE_CATEGORIES as $category => $fields) {
            $due = 0;
            foreach ($lines as $line) {
                foreach ($fields as $field) {
                    $due += (int) $line->$field;
                }
            }
            $paidAmount = (int) ($paid[$category] ?? 0);
            $result[$category] = ['due' => $due, 'paid' => $paidAmount, 'remaining' => $due - $paidAmount];
        }

        return $result;
    }

    /** @return array{gross: int, deductions: int, net: int, employer: int, advances: int, service_charge: int} */
    public function totals(int $periodId): array
    {
        $totals = ['gross' => 0, 'deductions' => 0, 'net' => 0, 'employer' => 0, 'advances' => 0, 'service_charge' => 0];
        foreach (DB::table('hr_payroll_lines')->where('period_id', $periodId)->get() as $line) {
            $totals['gross'] += $line->basic + $line->premium + $line->bonus + $line->other_earnings + $line->service_charge;
            $totals['service_charge'] += $line->service_charge;
            $totals['deductions'] += $line->sss + $line->philhealth + $line->pagibig + $line->tax + $line->other_deductions + $line->advance_repayment;
            $totals['advances'] += $line->advance_repayment;
            $totals['employer'] += $line->employer_sss + $line->employer_philhealth + $line->employer_pagibig + $line->employer_other;
        }
        $totals['net'] = $totals['gross'] - $totals['deductions'];

        return $totals;
    }

    private function authorize(Branch $branch, User $actor, string $permission): void
    {
        if ($actor->current_branch_id !== $branch->id || ! $actor->can('hr.payroll.view') || ! $actor->can($permission)
            || ! $actor->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists()) {
            throw new AuthorizationException;
        }
    }

    private function lockBranch(Branch $branch): void
    {
        Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
    }

    private function period(Branch $branch, int $id, string $status): stdClass
    {
        $period = DB::table('hr_payroll_periods')->where('branch_id', $branch->id)->where('id', $id)->lockForUpdate()->first();
        if ($period === null || $period->status !== $status) {
            throw ValidationException::withMessages(['period' => 'Payroll period is unavailable or not in the required status.']);
        }

        return $period;
    }

    private function account(Branch $branch, int $id, string $type, bool $financial = false): void
    {
        $query = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $id)->where('is_active', true)->where('type', $type);
        if ($financial) {
            $query->whereNotNull('financial_kind');
        }

        if (! $query->exists()) {
            throw ValidationException::withMessages(['accounts' => 'Select active accounts of the required types from this branch.']);
        }
    }

    private function assertBonusAvailable(Branch $branch, int $periodId, int $employeeId, int $awardId, int $bonus): void
    {
        $award = DB::table('hr_bonus_awards')->where('branch_id', $branch->id)->where('id', $awardId)
            ->where('employee_id', $employeeId)->where('status', 'approved')->first();
        $used = DB::table('hr_payroll_lines as line')->join('hr_payroll_periods as period', 'period.id', '=', 'line.period_id')
            ->where('period.branch_id', $branch->id)->where('line.bonus_award_id', $awardId)->where('period.id', '!=', $periodId)
            ->whereIn('period.status', ['submitted', 'approved', 'paid'])->exists();
        if ($award === null || $used || $bonus < $award->amount) {
            throw ValidationException::withMessages(['bonusAwardId' => 'Select an unused approved award for this employee and include its amount in bonus pay.']);
        }
    }

    /** @param array<string, mixed>|null $details */
    private function event(int $periodId, User $actor, string $event, ?array $details = null): void
    {
        DB::table('hr_payroll_events')->insert([
            'period_id' => $periodId, 'actor_id' => $actor->id, 'event' => $event,
            'details' => $details === null ? null : json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
