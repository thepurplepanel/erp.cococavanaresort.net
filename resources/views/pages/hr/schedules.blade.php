<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Schedules')] class extends Component
{
    public string $workDate = '';
    public string $employeeId = '';
    public bool $restDay = false;
    public string $startsAt = '';
    public string $endsAt = '';

    public function mount(): void
    {
        [, $branch] = $this->context();
        $this->workDate = now($branch->timezone)->toDateString();
    }

    public function save(): void
    {
        [$user, $branch] = $this->context('hr.attendance.manage');
        $rules = [
            'workDate' => ['required', 'date_format:Y-m-d'],
            'employeeId' => ['required', 'integer', Rule::exists('employees', 'id')->where('branch_id', $branch->id)],
            'restDay' => ['boolean'],
        ];
        if (! $this->restDay) {
            $rules['startsAt'] = ['required', 'date_format:H:i'];
            $rules['endsAt'] = ['required', 'date_format:H:i', 'different:startsAt'];
        }
        $this->validate($rules);
        DB::transaction(function () use ($branch, $user): void {
            Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
            $old = DB::table('hr_schedules')->where('branch_id', $branch->id)->where('employee_id', $this->employeeId)->where('work_date', $this->workDate)->first();
            $data = ['is_rest_day' => $this->restDay, 'starts_at' => $this->restDay ? null : $this->startsAt, 'ends_at' => $this->restDay ? null : $this->endsAt];
            if ($old === null) {
                $id = DB::table('hr_schedules')->insertGetId($data + ['branch_id' => $branch->id, 'employee_id' => $this->employeeId, 'work_date' => $this->workDate, 'recorded_by' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $id = $old->id;
                DB::table('hr_schedules')->where('id', $id)->update($data + ['recorded_by' => $user->id, 'updated_at' => now()]);
            }
            DB::table('hr_schedule_events')->insert([
                'schedule_id' => $id, 'actor_id' => $user->id,
                'before' => $old === null ? null : json_encode(['is_rest_day' => $old->is_rest_day, 'starts_at' => $old->starts_at, 'ends_at' => $old->ends_at], JSON_THROW_ON_ERROR),
                'after' => json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }, attempts: 3);
        session()->flash('status', 'Schedule saved.');
    }

    public function with(): array
    {
        [$user, $branch] = $this->context();
        $validDate = Validator::make(['date' => $this->workDate], ['date' => ['required', 'date_format:Y-m-d']])->passes();
        return [
            'employees' => $user->can('hr.attendance.manage') ? DB::table('employees')->where('branch_id', $branch->id)->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get() : collect(),
            'schedules' => DB::table('hr_schedules as schedule')->join('employees', function ($join): void {
                $join->on('employees.id', '=', 'schedule.employee_id')->on('employees.branch_id', '=', 'schedule.branch_id');
            })->where('schedule.branch_id', $branch->id)
                ->when($validDate, fn ($query) => $query->where('schedule.work_date', $this->workDate), fn ($query) => $query->whereRaw('1 = 0'))
                ->orderBy('employees.last_name')->orderBy('employees.first_name')->orderBy('employees.id')
                ->get(['schedule.*', 'employees.first_name', 'employees.last_name']),
        ];
    }

    private function context(?string $ability = null): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.employees.view') && $user->can('hr.attendance.view') && ($ability === null || $user->can($ability)), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <div><h2 class="text-2xl font-semibold text-ink">Schedules</h2><p class="text-sm text-muted">Enter daily shifts or rest days. An end time before the start time means the following day.</p></div>
    @if (session('status')) <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm text-ink">{{ session('status') }}</div> @endif
    <section class="phase1-card flex flex-col gap-4">
        <div class="flex flex-col gap-2"><label for="schedule-date">Work date</label><input id="schedule-date" class="phase1-input" type="date" wire:model.live="workDate">@error('workDate') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
        @can('hr.attendance.manage')
            <form wire:submit="save" class="grid gap-4 sm:grid-cols-2">
                <div class="flex flex-col gap-2"><label for="schedule-employee">Employee</label><select id="schedule-employee" class="phase1-input" wire:model="employeeId" required><option value="">Select employee</option>@foreach ($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->first_name }} {{ $employee->last_name }} ({{ $employee->employee_number }})</option>@endforeach</select>@error('employeeId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <label class="flex items-center gap-2"><input type="checkbox" wire:model.live="restDay"> Rest day</label>
                @if (! $restDay)
                    <div class="flex flex-col gap-2"><label for="schedule-start">Start time</label><input id="schedule-start" class="phase1-input" type="time" wire:model="startsAt" required>@error('startsAt') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                    <div class="flex flex-col gap-2"><label for="schedule-end">End time</label><input id="schedule-end" class="phase1-input" type="time" wire:model="endsAt" required>@error('endsAt') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                @endif
                <button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled">Save schedule</button>
            </form>
        @endcan
        <h3 class="text-lg font-semibold">Scheduled for this date</h3>
        @forelse ($schedules as $schedule)
            <div wire:key="schedule-{{ $schedule->id }}" class="rounded-xl border border-border p-3">{{ $schedule->first_name }} {{ $schedule->last_name }} · @if ($schedule->is_rest_day) Rest day @else {{ $schedule->starts_at }} – {{ $schedule->ends_at }} @if ($schedule->ends_at < $schedule->starts_at) (next day) @endif @endif</div>
        @empty <p class="text-sm text-muted">No schedules for this date.</p> @endforelse
    </section>
</div>
