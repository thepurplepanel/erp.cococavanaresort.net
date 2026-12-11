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

class HrLeave
{
    public function setAllowance(Branch $branch, User $actor, int $employeeId, int $year, string $type, int $halfDays): void
    {
        $this->authorize($branch, $actor, 'hr.leave.manage');
        Validator::make(compact('year', 'type', 'halfDays'), [
            'year' => ['required', 'integer', 'between:1900,2100'], 'type' => ['required', Rule::in(['vacation', 'sick', 'other'])],
            'halfDays' => ['required', 'integer', 'between:0,732'],
        ])->validate();
        DB::transaction(function () use ($branch, $actor, $employeeId, $year, $type, $halfDays): void {
            $this->lockBranch($branch);
            $this->employee($branch, $employeeId);
            $used = $this->used($branch, $employeeId, $year, $type);
            if ($halfDays < $used) {
                throw ValidationException::withMessages(['allowance' => 'The allowance cannot be less than approved leave.']);
            }
            $old = DB::table('hr_leave_allowances')->where('branch_id', $branch->id)->where('employee_id', $employeeId)->where('year', $year)->where('leave_type', $type)->first();
            if ($old === null) {
                $id = DB::table('hr_leave_allowances')->insertGetId([
                    'branch_id' => $branch->id, 'employee_id' => $employeeId, 'year' => $year, 'leave_type' => $type,
                    'half_days' => $halfDays, 'recorded_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                $id = $old->id;
                DB::table('hr_leave_allowances')->where('id', $id)->update(['half_days' => $halfDays, 'recorded_by' => $actor->id, 'updated_at' => now()]);
            }
            DB::table('hr_leave_allowance_events')->insert([
                'allowance_id' => $id, 'previous_half_days' => $old?->half_days, 'new_half_days' => $halfDays,
                'actor_id' => $actor->id, 'created_at' => now(),
            ]);
        }, attempts: 3);
    }

    public function request(Branch $branch, User $actor, int $employeeId, string $type, string $start, string $end, int $halfDays): void
    {
        $this->authorize($branch, $actor, 'hr.leave.manage');
        Validator::make(compact('type', 'start', 'end', 'halfDays'), [
            'type' => ['required', Rule::in(['vacation', 'sick', 'other'])],
            'start' => ['required', 'date_format:Y-m-d'], 'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
            'halfDays' => ['required', 'integer', 'between:1,732'],
        ])->validate();
        $first = CarbonImmutable::parse($start);
        $last = CarbonImmutable::parse($end);
        if ($first->year !== $last->year || $halfDays > ($first->diffInDays($last) + 1) * 2) {
            throw ValidationException::withMessages(['request' => 'Split leave across calendar years and enter no more than two half-days per calendar day.']);
        }
        DB::transaction(function () use ($branch, $actor, $employeeId, $type, $start, $end, $halfDays): void {
            $this->lockBranch($branch);
            $this->employee($branch, $employeeId);
            $this->assertPayrollUnlocked($branch, $employeeId, $start, $end);
            if (DB::table('hr_leave_requests')->where('branch_id', $branch->id)->where('employee_id', $employeeId)
                ->whereIn('status', ['pending', 'approved'])->where('starts_on', '<=', $end)->where('ends_on', '>=', $start)->exists()) {
                throw ValidationException::withMessages(['request' => 'This leave overlaps an existing request.']);
            }
            $id = DB::table('hr_leave_requests')->insertGetId([
                'branch_id' => $branch->id, 'employee_id' => $employeeId, 'leave_type' => $type,
                'starts_on' => $start, 'ends_on' => $end, 'half_days' => $halfDays,
                'status' => 'pending', 'requested_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($id, $actor, 'requested');
        }, attempts: 3);
    }

    public function review(Branch $branch, User $actor, int $id, bool $approve, string $reason): void
    {
        $this->authorize($branch, $actor, 'hr.leave.approve');
        if (! $approve) {
            Validator::make(compact('reason'), ['reason' => ['required', 'string', 'max:255']])->validate();
        }
        DB::transaction(function () use ($branch, $actor, $id, $approve, $reason): void {
            $this->lockBranch($branch);
            $request = DB::table('hr_leave_requests')->where('branch_id', $branch->id)->where('id', $id)->lockForUpdate()->first();
            if ($request === null || $request->status !== 'pending') {
                throw ValidationException::withMessages(['request' => 'Leave request is unavailable or already reviewed.']);
            }
            if ((int) $request->requested_by === $actor->id) {
                throw ValidationException::withMessages(['request' => 'A different user must review this request.']);
            }
            $this->assertPayrollUnlocked($branch, (int) $request->employee_id, $request->starts_on, $request->ends_on);
            if ($approve) {
                $year = (int) substr($request->starts_on, 0, 4);
                $allowance = DB::table('hr_leave_allowances')->where('branch_id', $branch->id)->where('employee_id', $request->employee_id)
                    ->where('year', $year)->where('leave_type', $request->leave_type)->value('half_days');
                if ($allowance === null || $this->used($branch, (int) $request->employee_id, $year, $request->leave_type) + $request->half_days > $allowance) {
                    throw ValidationException::withMessages(['request' => 'The approved leave would exceed the recorded allowance.']);
                }
            }
            DB::table('hr_leave_requests')->where('id', $id)->update([
                'status' => $approve ? 'approved' : 'rejected', 'reviewed_by' => $actor->id,
                'review_reason' => $approve ? null : $reason, 'updated_at' => now(),
            ]);
            $this->event($id, $actor, $approve ? 'approved' : 'rejected', $approve ? null : $reason);
        }, attempts: 3);
    }

    public function cancel(Branch $branch, User $actor, int $id, string $reason): void
    {
        $this->authorize($branch, $actor, 'hr.leave.approve');
        Validator::make(compact('reason'), ['reason' => ['required', 'string', 'max:255']])->validate();
        DB::transaction(function () use ($branch, $actor, $id, $reason): void {
            $this->lockBranch($branch);
            $request = DB::table('hr_leave_requests')->where('branch_id', $branch->id)->where('id', $id)->lockForUpdate()->first();
            if ($request === null || ! in_array($request->status, ['pending', 'approved'], true)) {
                throw ValidationException::withMessages(['request' => 'Leave request cannot be cancelled.']);
            }
            $this->assertPayrollUnlocked($branch, (int) $request->employee_id, $request->starts_on, $request->ends_on);
            DB::table('hr_leave_requests')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->event($id, $actor, 'cancelled', $reason);
        }, attempts: 3);
    }

    private function used(Branch $branch, int $employeeId, int $year, string $type): int
    {
        return (int) DB::table('hr_leave_requests')->where('branch_id', $branch->id)->where('employee_id', $employeeId)
            ->where('leave_type', $type)->where('status', 'approved')->whereBetween('starts_on', ["$year-01-01", "$year-12-31"])->sum('half_days');
    }

    private function employee(Branch $branch, int $id): void
    {
        if (! DB::table('employees')->where('branch_id', $branch->id)->where('id', $id)->exists()) {
            throw ValidationException::withMessages(['employeeId' => 'Select an employee from this branch.']);
        }
    }

    private function authorize(Branch $branch, User $actor, string $permission): void
    {
        if ($actor->current_branch_id !== $branch->id || ! $actor->can('hr.leave.view') || ! $actor->can($permission)
            || ! $actor->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists()) {
            throw new AuthorizationException;
        }
    }

    private function lockBranch(Branch $branch): void
    {
        Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
    }

    private function assertPayrollUnlocked(Branch $branch, int $employeeId, string $start, string $end): void
    {
        $locked = DB::table('hr_payroll_periods as period')->join('hr_payroll_lines as line', 'line.period_id', '=', 'period.id')
            ->where('period.branch_id', $branch->id)->where('line.employee_id', $employeeId)
            ->whereIn('period.status', ['submitted', 'approved', 'paid'])->where('period.starts_on', '<=', $end)
            ->where('period.ends_on', '>=', $start)->exists();
        if ($locked) {
            throw ValidationException::withMessages(['request' => 'Leave is locked by submitted or finalized payroll. Return submitted payroll to draft before changes.']);
        }
    }

    private function event(int $id, User $actor, string $event, ?string $reason = null): void
    {
        DB::table('hr_leave_events')->insert([
            'request_id' => $id, 'actor_id' => $actor->id, 'event' => $event, 'reason' => $reason, 'created_at' => now(),
        ]);
    }
}
