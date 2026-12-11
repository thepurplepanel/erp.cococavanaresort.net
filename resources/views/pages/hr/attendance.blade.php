<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Attendance')] class extends Component
{
    public string $workDate = '';
    public string $employeeId = '';
    public string $status = 'present';
    public string $startsAt = '';
    public string $endsAt = '';
    public string $lateMinutes = '0';
    public string $overtimeMinutes = '0';

    public function mount(): void
    {
        $branch = $this->authorizedBranch();
        $this->workDate = now($branch->timezone)->toDateString();
    }

    public function save(): void
    {
        $branch = $this->authorizedBranch(true);
        $data = $this->validate([
            'workDate' => ['required', 'date_format:Y-m-d'],
            'employeeId' => ['required', 'integer', Rule::exists('employees', 'id')->where('branch_id', $branch->id)],
            'status' => ['required', Rule::in(['present', 'half_day', 'absent', 'leave'])],
            'startsAt' => ['nullable', 'required_with:endsAt', 'date_format:H:i'],
            'endsAt' => ['nullable', 'required_with:startsAt', 'date_format:H:i', 'different:startsAt'],
            'lateMinutes' => ['required', 'integer', 'between:0,1440'],
            'overtimeMinutes' => ['required', 'integer', 'between:0,1440'],
        ]);
        if (in_array($data['status'], ['absent', 'leave'], true) && ($this->startsAt !== '' || $this->endsAt !== '' || (int) $data['lateMinutes'] > 0 || (int) $data['overtimeMinutes'] > 0)) {
            throw ValidationException::withMessages(['status' => 'Absence or leave cannot include work times, lateness, or overtime.']);
        }
        DB::transaction(function () use ($branch, $data): void {
            Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
            $this->assertUnlocked($branch, (int) $data['employeeId'], $data['workDate']);
            $record = DB::table('employee_attendances')->where('branch_id', $branch->id)
                ->where('employee_id', $data['employeeId'])->where('work_date', $data['workDate'])->first();
            $userId = auth()->id();
            $details = [
                'status' => $data['status'], 'starts_at' => $data['startsAt'] ?: null, 'ends_at' => $data['endsAt'] ?: null,
                'late_minutes' => (int) $data['lateMinutes'], 'overtime_minutes' => (int) $data['overtimeMinutes'],
                'approved_by' => null, 'approved_at' => null,
            ];
            if ($record === null) {
                $id = DB::table('employee_attendances')->insertGetId($details + [
                    'branch_id' => $branch->id, 'employee_id' => $data['employeeId'], 'work_date' => $data['workDate'],
                    'recorded_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                $id = $record->id;
                DB::table('employee_attendances')->where('id', $id)->update($details + [
                    'recorded_by' => $userId, 'updated_at' => now(),
                ]);
            }
            DB::table('employee_attendance_events')->insert([
                'attendance_id' => $id, 'previous_status' => $record?->status, 'new_status' => $data['status'],
                'event' => 'saved', 'previous_data' => $record === null ? null : json_encode(array_intersect_key((array) $record, array_flip(array_keys($details))), JSON_THROW_ON_ERROR),
                'new_data' => json_encode($details, JSON_THROW_ON_ERROR), 'recorded_by' => $userId, 'created_at' => now(),
            ]);
        }, attempts: 3);
        session()->flash('status', 'Attendance saved.');
    }

    public function approve(int $id): void
    {
        $branch = $this->authorizedBranch(false, true);
        DB::transaction(function () use ($branch, $id): void {
            Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
            $record = DB::table('employee_attendances')->where('branch_id', $branch->id)->where('id', $id)->lockForUpdate()->first();
            if ($record === null || $record->approved_at !== null) {
                throw ValidationException::withMessages(['attendance' => 'Attendance is unavailable or already approved.']);
            }
            if ((int) $record->recorded_by === auth()->id()) {
                throw ValidationException::withMessages(['attendance' => 'A different user must approve this attendance.']);
            }
            $this->assertUnlocked($branch, (int) $record->employee_id, $record->work_date);
            DB::table('employee_attendances')->where('id', $id)->update(['approved_by' => auth()->id(), 'approved_at' => now(), 'updated_at' => now()]);
            DB::table('employee_attendance_events')->insert([
                'attendance_id' => $id, 'previous_status' => $record->status, 'new_status' => $record->status,
                'event' => 'approved', 'recorded_by' => auth()->id(), 'created_at' => now(),
            ]);
        }, attempts: 3);
        session()->flash('status', 'Attendance approved.');
    }

    private function assertUnlocked(Branch $branch, int $employeeId, string $date): void
    {
        $locked = DB::table('hr_payroll_periods as period')->join('hr_payroll_lines as line', 'line.period_id', '=', 'period.id')
            ->where('period.branch_id', $branch->id)->where('line.employee_id', $employeeId)
            ->whereIn('period.status', ['submitted', 'approved', 'paid'])
            ->where('period.starts_on', '<=', $date)->where('period.ends_on', '>=', $date)->exists();
        if ($locked) {
            throw ValidationException::withMessages(['attendance' => 'Attendance is locked by submitted or finalized payroll. Return submitted payroll to draft before making changes.']);
        }
    }

    public function with(): array
    {
        $branch = $this->authorizedBranch();
        $validDate = Validator::make(['date' => $this->workDate], ['date' => ['required', 'date_format:Y-m-d']])->passes();
        return [
            'employees' => DB::table('employees')->where('branch_id', $branch->id)->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get(),
            'records' => DB::table('employee_attendances as attendance')
                ->join('employees', function ($join): void {
                    $join->on('employees.id', '=', 'attendance.employee_id')->on('employees.branch_id', '=', 'attendance.branch_id');
                })
                ->where('attendance.branch_id', $branch->id)
                ->when($validDate, fn ($query) => $query->where('attendance.work_date', $this->workDate), fn ($query) => $query->whereRaw('1 = 0'))
                ->orderBy('employees.last_name')->orderBy('employees.first_name')->orderBy('employees.id')
                ->get(['employees.first_name', 'employees.last_name', 'attendance.id', 'attendance.status', 'attendance.starts_at', 'attendance.ends_at', 'attendance.late_minutes', 'attendance.overtime_minutes', 'attendance.approved_at']),
        ];
    }

    private function authorizedBranch(bool $manage = false, bool $approve = false): Branch
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.employees.view') && $user->can('hr.attendance.view') && (! $manage || $user->can('hr.attendance.manage')) && (! $approve || $user->can('hr.attendance.approve')), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return $branch;
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <div><h2 class="text-2xl font-semibold tracking-tight text-ink">Attendance</h2><p class="text-sm text-muted">Manual daily records require a separate reviewer. Leave, late and overtime entries do not automatically determine payroll amounts.</p></div>
    @if (session('status')) <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm text-ink">{{ session('status') }}</div> @endif
    @error('attendance') <p class="text-sm text-danger">{{ $message }}</p> @enderror
    <section class="phase1-card flex flex-col gap-4">
        <div class="flex flex-col gap-2"><label class="text-sm font-medium text-ink" for="work-date">Date</label><input id="work-date" class="phase1-input" type="date" wire:model.live="workDate">@error('workDate') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
        @can('hr.attendance.manage')
            <form wire:submit="save" class="grid gap-4 sm:grid-cols-3">
                <div class="flex flex-col gap-2"><label class="text-sm font-medium text-ink" for="attendance-employee">Employee</label><select class="phase1-input" id="attendance-employee" wire:model="employeeId" required><option value="">Select employee</option>@foreach ($employees as $employee)<option value="{{ $employee->id }}" wire:key="option-{{ $employee->id }}">{{ $employee->first_name }} {{ $employee->last_name }} ({{ $employee->employee_number }})</option>@endforeach</select>@error('employeeId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <div class="flex flex-col gap-2"><label class="text-sm font-medium text-ink" for="attendance-status">Status</label><select class="phase1-input" id="attendance-status" wire:model="status"><option value="present">Present</option><option value="half_day">Half day</option><option value="absent">Absent</option><option value="leave">Leave</option></select>@error('status') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                @foreach (['startsAt' => 'Start time', 'endsAt' => 'End time', 'lateMinutes' => 'Late minutes', 'overtimeMinutes' => 'Overtime minutes'] as $field => $label)
                    <div class="flex flex-col gap-2" wire:key="attendance-field-{{ $field }}"><label class="text-sm font-medium text-ink" for="attendance-{{ $field }}">{{ $label }}</label><input id="attendance-{{ $field }}" class="phase1-input" type="{{ in_array($field, ['startsAt', 'endsAt'], true) ? 'time' : 'number' }}" wire:model="{{ $field }}">@error($field) <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                @endforeach
                <button class="phase1-button phase1-button-primary self-end" type="submit" wire:loading.attr="disabled">Save attendance</button>
            </form>
        @endcan
        <h3 class="text-lg font-semibold text-ink">Daily records</h3>
        @forelse ($records as $record)
            <div wire:key="attendance-{{ $record->id }}" class="flex flex-wrap justify-between gap-3 rounded-xl border border-border bg-app p-4"><span>{{ $record->first_name }} {{ $record->last_name }} · {{ ucfirst(str_replace('_', ' ', $record->status)) }} @if ($record->starts_at) · {{ $record->starts_at }} – {{ $record->ends_at }} @if ($record->ends_at < $record->starts_at) (next day) @endif @endif · Late {{ $record->late_minutes }} min · Overtime {{ $record->overtime_minutes }} min</span><span>{{ $record->approved_at ? 'Approved' : 'Pending review' }}</span>@if (! $record->approved_at) @can('hr.attendance.approve') <button type="button" class="phase1-button phase1-button-secondary" wire:click="approve({{ $record->id }})" wire:loading.attr="disabled">Approve</button> @endcan @endif</div>
        @empty
            <p class="text-sm text-muted">No attendance recorded for this date.</p>
        @endforelse
    </section>
</div>
