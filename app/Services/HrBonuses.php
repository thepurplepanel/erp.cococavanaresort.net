<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HrBonuses
{
    /** @return array{basic: int, estimate: ?int, awarded: int, remaining: ?int} */
    public function estimate(Branch $branch, User $actor, int $employeeId, int $year): array
    {
        $this->authorize($branch, $actor, 'hr.bonuses.view');
        Validator::make(compact('year'), ['year' => ['required', 'integer', 'between:1900,2100']])->validate();
        if (! DB::table('employees')->where('branch_id', $branch->id)->where('id', $employeeId)->exists()) {
            throw ValidationException::withMessages(['employeeId' => 'Select an employee from this branch.']);
        }
        $start = "$year-01-01";
        $end = "$year-12-31";
        $periods = DB::table('hr_payroll_periods as period')->join('hr_payroll_lines as line', 'line.period_id', '=', 'period.id')
            ->where('period.branch_id', $branch->id)->where('line.employee_id', $employeeId)->whereIn('period.status', ['approved', 'paid'])
            ->where('period.starts_on', '<=', $end)->where('period.ends_on', '>=', $start)->get(['period.starts_on', 'period.ends_on', 'line.basic']);
        $crossesYear = $periods->contains(fn (object $period): bool => $period->starts_on < $start || $period->ends_on > $end);
        $basic = (int) $periods->filter(fn (object $period): bool => $period->starts_on >= $start && $period->ends_on <= $end)->sum('basic');
        $estimate = $crossesYear ? null : intdiv($basic + 6, 12);
        $awarded = (int) DB::table('hr_bonus_awards')->where('branch_id', $branch->id)->where('employee_id', $employeeId)
            ->where('category', 'thirteenth')->where('year', $year)->whereIn('status', ['pending', 'approved'])->sum('amount');

        return ['basic' => $basic, 'estimate' => $estimate, 'awarded' => $awarded, 'remaining' => $estimate === null ? null : max(0, $estimate - $awarded)];
    }

    public function request(Branch $branch, User $actor, int $employeeId, string $category, int $year, int $amount, string $reason, string $overrideReason): void
    {
        $this->authorize($branch, $actor, 'hr.bonuses.manage');
        Validator::make(compact('category', 'year', 'amount', 'reason', 'overrideReason'), [
            'category' => ['required', Rule::in(['thirteenth', 'summer', 'other'])],
            'year' => ['required', 'integer', 'between:1900,2100'], 'amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'reason' => ['required', 'string', 'max:255'], 'overrideReason' => ['nullable', 'string', 'max:255'],
        ])->validate();
        DB::transaction(function () use ($branch, $actor, $employeeId, $category, $year, $amount, $reason, $overrideReason): void {
            $this->lockBranch($branch);
            if (! DB::table('employees')->where('branch_id', $branch->id)->where('id', $employeeId)->exists()) {
                throw ValidationException::withMessages(['employeeId' => 'Select an employee from this branch.']);
            }
            $estimate = $category === 'thirteenth' ? $this->estimate($branch, $actor, $employeeId, $year) : null;
            if ($estimate !== null && ($estimate['remaining'] === null || $amount > $estimate['remaining']) && trim($overrideReason) === '') {
                throw ValidationException::withMessages(['overrideReason' => 'Explain the manual calculation or why this award exceeds the remaining estimate.']);
            }
            $id = DB::table('hr_bonus_awards')->insertGetId([
                'branch_id' => $branch->id, 'employee_id' => $employeeId, 'category' => $category, 'year' => $year,
                'amount' => $amount, 'basic_earned' => $estimate['basic'] ?? null, 'estimate' => $estimate['estimate'] ?? null,
                'reason' => $reason, 'status' => 'pending', 'requested_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($id, $actor, 'requested', trim($overrideReason) !== '' ? $overrideReason : null);
        }, attempts: 3);
    }

    public function review(Branch $branch, User $actor, int $id, bool $approve, string $reason): void
    {
        $this->authorize($branch, $actor, 'hr.bonuses.approve');
        if (! $approve) {
            Validator::make(compact('reason'), ['reason' => ['required', 'string', 'max:255']])->validate();
        }
        DB::transaction(function () use ($branch, $actor, $id, $approve, $reason): void {
            $this->lockBranch($branch);
            $award = DB::table('hr_bonus_awards')->where('branch_id', $branch->id)->where('id', $id)->lockForUpdate()->first();
            if ($award === null || $award->status !== 'pending') {
                throw ValidationException::withMessages(['award' => 'Award is unavailable or already reviewed.']);
            }
            if ((int) $award->requested_by === $actor->id) {
                throw ValidationException::withMessages(['award' => 'A different user must review this award.']);
            }
            DB::table('hr_bonus_awards')->where('id', $id)->update([
                'status' => $approve ? 'approved' : 'rejected', 'reviewed_by' => $actor->id,
                'review_reason' => $approve ? null : $reason, 'updated_at' => now(),
            ]);
            $this->event($id, $actor, $approve ? 'approved' : 'rejected', $approve ? null : $reason);
        }, attempts: 3);
    }

    public function void(Branch $branch, User $actor, int $id, string $reason): void
    {
        $this->authorize($branch, $actor, 'hr.bonuses.approve');
        Validator::make(compact('reason'), ['reason' => ['required', 'string', 'max:255']])->validate();
        DB::transaction(function () use ($branch, $actor, $id, $reason): void {
            $this->lockBranch($branch);
            $award = DB::table('hr_bonus_awards')->where('branch_id', $branch->id)->where('id', $id)->lockForUpdate()->first();
            if ($award === null || ! in_array($award->status, ['pending', 'approved'], true)) {
                throw ValidationException::withMessages(['award' => 'Award cannot be voided.']);
            }
            $used = DB::table('hr_payroll_lines as line')->join('hr_payroll_periods as period', 'period.id', '=', 'line.period_id')
                ->where('period.branch_id', $branch->id)->where('line.bonus_award_id', $id)->whereIn('period.status', ['submitted', 'approved', 'paid'])->exists();
            if ($used) {
                throw ValidationException::withMessages(['award' => 'Award is attached to submitted or finalized payroll.']);
            }
            DB::table('hr_bonus_awards')->where('id', $id)->update(['status' => 'voided', 'updated_at' => now()]);
            $this->event($id, $actor, 'voided', $reason);
        }, attempts: 3);
    }

    private function authorize(Branch $branch, User $actor, string $permission): void
    {
        if ($actor->current_branch_id !== $branch->id || ! $actor->can('hr.bonuses.view') || ! $actor->can('hr.payroll.view') || ! $actor->can($permission)
            || ! $actor->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists()) {
            throw new AuthorizationException;
        }
    }

    private function lockBranch(Branch $branch): void
    {
        Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
    }

    private function event(int $id, User $actor, string $event, ?string $reason = null): void
    {
        DB::table('hr_bonus_award_events')->insert(['award_id' => $id, 'actor_id' => $actor->id, 'event' => $event, 'reason' => $reason, 'created_at' => now()]);
    }
}
