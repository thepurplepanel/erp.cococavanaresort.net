<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class HrAdvances
{
    public function __construct(private AccountingLedger $ledger) {}

    public function request(Branch $branch, User $actor, int $employeeId, int $amount): void
    {
        $this->authorize($branch, $actor, 'hr.advances.manage');
        Validator::make(compact('amount'), ['amount' => ['required', 'integer', 'min:1', 'max:100000000000']])->validate();
        if (! DB::table('employees')->where('branch_id', $branch->id)->where('id', $employeeId)->exists()) {
            throw ValidationException::withMessages(['employeeId' => 'Select an employee from this branch.']);
        }
        DB::table('hr_employee_advances')->insert([
            'branch_id' => $branch->id, 'employee_id' => $employeeId, 'amount' => $amount,
            'status' => 'pending', 'requested_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function review(Branch $branch, User $actor, int $id, bool $approve, string $date, int $receivableId, int $methodId, string $reason): void
    {
        $this->authorize($branch, $actor, 'hr.advances.approve');
        if ($approve) {
            Validator::make(compact('date'), ['date' => ['required', 'date_format:Y-m-d']])->validate();
        } else {
            Validator::make(compact('reason'), ['reason' => ['required', 'string', 'max:255']])->validate();
        }
        DB::transaction(function () use ($branch, $actor, $id, $approve, $date, $receivableId, $methodId, $reason): void {
            Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
            $advance = DB::table('hr_employee_advances')->where('branch_id', $branch->id)->where('id', $id)->lockForUpdate()->first();
            if ($advance === null || $advance->status !== 'pending') {
                throw ValidationException::withMessages(['advance' => 'Advance is unavailable or already reviewed.']);
            }
            if ((int) $advance->requested_by === $actor->id) {
                throw ValidationException::withMessages(['advance' => 'An advance must be reviewed by someone other than its requester.']);
            }
            if (! $approve) {
                DB::table('hr_employee_advances')->where('id', $id)->update([
                    'status' => 'rejected', 'reviewed_by' => $actor->id, 'review_reason' => $reason, 'updated_at' => now(),
                ]);

                return;
            }
            $receivable = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $receivableId)
                ->where('is_active', true)->where('type', 'asset')->whereNull('financial_kind')->first();
            $method = DB::table('payment_methods')->where('branch_id', $branch->id)->where('id', $methodId)
                ->where('is_active', true)->first();
            $cash = $method === null || $method->accounting_account_id === null ? null
                : DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $method->accounting_account_id)
                    ->where('is_active', true)->where('type', 'asset')->whereNotNull('financial_kind')->first();
            if ($receivable === null || $cash === null) {
                throw ValidationException::withMessages(['accounts' => 'Select an active receivable account and mapped payment method in this branch.']);
            }
            $entryId = $this->ledger->post($branch, $date, 'Employee advance #'.$id, [
                ['account_id' => $receivableId, 'debit' => (int) $advance->amount, 'credit' => 0],
                ['account_id' => (int) $cash->id, 'debit' => 0, 'credit' => (int) $advance->amount],
            ], $actor, 'hr_advance', $id);
            DB::table('hr_employee_advances')->where('id', $id)->update([
                'status' => 'issued', 'reviewed_by' => $actor->id, 'issued_on' => $date,
                'receivable_account_id' => $receivableId, 'journal_entry_id' => $entryId, 'updated_at' => now(),
            ]);
        }, attempts: 3);
    }

    public function balance(Branch $branch, int $id): int
    {
        $advance = DB::table('hr_employee_advances')->where('branch_id', $branch->id)->where('id', $id)->where('status', 'issued')->first();
        if ($advance === null) {
            throw ValidationException::withMessages(['advance' => 'Select an issued advance from this branch.']);
        }
        $repaid = DB::table('hr_payroll_lines as line')->join('hr_payroll_periods as period', 'period.id', '=', 'line.period_id')
            ->where('period.branch_id', $branch->id)->whereIn('period.status', ['approved', 'paid'])
            ->where('line.advance_id', $id)->sum('line.advance_repayment');

        return (int) $advance->amount - (int) $repaid;
    }

    public function voidIssued(Branch $branch, User $actor, int $id, string $date, string $reason, bool $confirmed): void
    {
        $this->authorize($branch, $actor, 'hr.advances.approve');
        Validator::make(compact('date', 'reason', 'confirmed'), [
            'date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:255'],
            'confirmed' => ['accepted'],
        ])->validate();
        DB::transaction(function () use ($branch, $actor, $id, $date, $reason): void {
            Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
            $advance = DB::table('hr_employee_advances')->where('branch_id', $branch->id)->where('id', $id)->lockForUpdate()->first();
            if ($advance === null || $advance->status !== 'issued' || $advance->journal_entry_id === null) {
                throw ValidationException::withMessages(['advance' => 'Only an issued advance can be voided.']);
            }
            if (DB::table('hr_payroll_lines as line')->join('hr_payroll_periods as period', 'period.id', '=', 'line.period_id')
                ->where('period.branch_id', $branch->id)->where('period.status', '!=', 'voided')->where('line.advance_id', $id)->exists()) {
                throw ValidationException::withMessages(['advance' => 'Remove this advance from draft payroll or void related posted payroll first.']);
            }
            $reversal = $this->ledger->reverseHrSource($branch, (int) $advance->journal_entry_id, $date, $reason, $actor, 'hr_advance', $id);
            DB::table('hr_employee_advances')->where('id', $id)->update([
                'status' => 'voided', 'voided_by' => $actor->id, 'voided_on' => $date,
                'void_reason' => $reason, 'reversal_entry_id' => $reversal, 'updated_at' => now(),
            ]);
        }, attempts: 3);
    }

    private function authorize(Branch $branch, User $actor, string $permission): void
    {
        if ($actor->current_branch_id !== $branch->id || ! $actor->can('hr.advances.view') || ! $actor->can($permission)
            || ! $actor->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists()) {
            throw new AuthorizationException;
        }
    }
}
