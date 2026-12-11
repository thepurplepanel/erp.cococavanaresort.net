<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\HrLeave;
use App\Services\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Leave')] class extends Component
{
    public string $employeeId = '';
    public string $year = '';
    public string $leaveType = 'vacation';
    public string $allowanceDays = '';
    public string $startsOn = '';
    public string $endsOn = '';
    public string $requestDays = '';
    public string $requestId = '';
    public string $reason = '';

    public function mount(): void
    {
        [, $branch] = $this->context();
        $today = now($branch->timezone);
        $this->year = $today->format('Y');
        $this->startsOn = $today->toDateString();
        $this->endsOn = $this->startsOn;
    }

    public function saveAllowance(): void
    {
        [$user, $branch] = $this->context('hr.leave.manage');
        $this->validate([
            'employeeId' => ['required', 'integer', 'min:1'], 'year' => ['required', 'integer', 'between:1900,2100'],
            'allowanceDays' => ['required', 'regex:/^\d+(?:\.(?:0|5))?$/D', 'numeric', 'between:0,366'],
        ]);
        app(HrLeave::class)->setAllowance($branch, $user, (int) $this->employeeId, (int) $this->year, $this->leaveType, intdiv(MoneyAmount::toMinorUnits($this->allowanceDays), 50));
        session()->flash('status', 'Leave allowance saved.');
    }

    public function requestLeave(): void
    {
        [$user, $branch] = $this->context('hr.leave.manage');
        $this->validate([
            'employeeId' => ['required', 'integer', 'min:1'], 'startsOn' => ['required', 'date_format:Y-m-d'],
            'endsOn' => ['required', 'date_format:Y-m-d', 'after_or_equal:startsOn'],
            'requestDays' => ['required', 'regex:/^\d+(?:\.(?:0|5))?$/D', 'numeric', 'between:0.5,366'],
        ]);
        app(HrLeave::class)->request($branch, $user, (int) $this->employeeId, $this->leaveType, $this->startsOn, $this->endsOn, intdiv(MoneyAmount::toMinorUnits($this->requestDays), 50));
        session()->flash('status', 'Leave request submitted.');
    }

    public function review(bool $approve): void
    {
        [$user, $branch] = $this->context('hr.leave.approve');
        $this->validate(['requestId' => ['required', 'integer', 'min:1']]);
        app(HrLeave::class)->review($branch, $user, (int) $this->requestId, $approve, $this->reason);
        $this->reset('requestId', 'reason');
        session()->flash('status', $approve ? 'Leave approved.' : 'Leave rejected.');
    }

    public function cancel(): void
    {
        [$user, $branch] = $this->context('hr.leave.approve');
        $this->validate(['requestId' => ['required', 'integer', 'min:1']]);
        app(HrLeave::class)->cancel($branch, $user, (int) $this->requestId, $this->reason);
        $this->reset('requestId', 'reason');
        session()->flash('status', 'Leave cancelled.');
    }

    public function with(): array
    {
        [$user, $branch] = $this->context();
        $validYear = preg_match('/^\d{4}$/D', $this->year) === 1 && (int) $this->year >= 1900 && (int) $this->year <= 2100;
        $used = DB::table('hr_leave_requests')->where('branch_id', $branch->id)->where('status', 'approved')
            ->whereBetween('starts_on', [$validYear ? $this->year.'-01-01' : '1900-01-01', $validYear ? $this->year.'-12-31' : '1900-01-01'])
            ->groupBy('employee_id', 'leave_type')->selectRaw('employee_id, leave_type, SUM(half_days) as used');
        return [
            'employees' => $user->can('hr.leave.manage') ? DB::table('employees')->where('branch_id', $branch->id)->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get() : collect(),
            'allowances' => DB::table('hr_leave_allowances as allowance')
                ->join('employees', function ($join): void { $join->on('employees.id', '=', 'allowance.employee_id')->on('employees.branch_id', '=', 'allowance.branch_id'); })
                ->leftJoinSub($used, 'used', function ($join): void { $join->on('used.employee_id', '=', 'allowance.employee_id')->on('used.leave_type', '=', 'allowance.leave_type'); })
                ->where('allowance.branch_id', $branch->id)->when($validYear, fn ($query) => $query->where('allowance.year', (int) $this->year), fn ($query) => $query->whereRaw('1 = 0'))
                ->orderBy('employees.last_name')->orderBy('employees.first_name')->orderBy('allowance.id')->limit(100)
                ->get(['allowance.*', 'employees.first_name', 'employees.last_name', 'used.used']),
            'requests' => DB::table('hr_leave_requests as request')
                ->join('employees', function ($join): void { $join->on('employees.id', '=', 'request.employee_id')->on('employees.branch_id', '=', 'request.branch_id'); })
                ->where('request.branch_id', $branch->id)->orderByDesc('request.id')->limit(100)
                ->get(['request.*', 'employees.first_name', 'employees.last_name']),
        ];
    }

    private function context(?string $ability = null): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.employees.view') && $user->can('hr.leave.view') && ($ability === null || $user->can($ability)), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <div><h2 class="text-2xl font-semibold text-ink">Leave</h2><p class="text-sm text-muted">Enter reviewed allowances and leave days manually. Leave records do not automatically change attendance or payroll.</p></div>
    @if (session('status')) <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm text-ink">{{ session('status') }}</div> @endif
    @foreach (['allowance', 'request', 'reason'] as $field) @error($field) <p class="text-sm text-danger">{{ $message }}</p> @enderror @endforeach
    @can('hr.leave.manage')
        <section class="phase1-card flex flex-col gap-4">
            <h3 class="text-lg font-semibold">Employee and leave type</h3>
            <div class="grid gap-4 sm:grid-cols-2"><div class="flex flex-col gap-2"><label for="leave-employee">Employee</label><select class="phase1-input" id="leave-employee" wire:model="employeeId"><option value="">Select employee</option>@foreach ($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->first_name }} {{ $employee->last_name }} ({{ $employee->employee_number }})</option>@endforeach</select>@error('employeeId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><div class="flex flex-col gap-2"><label for="leave-type">Leave type</label><select id="leave-type" class="phase1-input" wire:model="leaveType"><option value="vacation">Vacation</option><option value="sick">Sick</option><option value="other">Other</option></select>@error('type') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div></div>
            <form wire:submit="saveAllowance" class="grid gap-4 border-t border-border pt-4 sm:grid-cols-3"><div class="flex flex-col gap-2"><label for="leave-year">Allowance year</label><input id="leave-year" class="phase1-input" type="number" wire:model.live="year" required>@error('year') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><div class="flex flex-col gap-2"><label for="leave-allowance">Allowance days</label><input id="leave-allowance" class="phase1-input" type="number" step="0.5" min="0" wire:model="allowanceDays" required>@error('allowanceDays') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><button class="phase1-button phase1-button-secondary self-end" type="submit" wire:loading.attr="disabled">Save allowance</button></form>
            <form wire:submit="requestLeave" class="grid gap-4 border-t border-border pt-4 sm:grid-cols-2"><h3 class="font-semibold sm:col-span-2">Request leave</h3>@foreach (['startsOn' => 'From', 'endsOn' => 'To', 'requestDays' => 'Leave days (excluding non-leave days)'] as $field => $label)<div class="flex flex-col gap-2"><label for="leave-{{ $field }}">{{ $label }}</label><input id="leave-{{ $field }}" class="phase1-input" type="{{ $field === 'requestDays' ? 'number' : 'date' }}" @if ($field === 'requestDays') min="0.5" step="0.5" @endif wire:model="{{ $field }}" required>@error($field) <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>@endforeach<button class="phase1-button phase1-button-primary w-fit self-end" type="submit" wire:loading.attr="disabled">Submit leave</button></form>
        </section>
    @else
        <div class="flex flex-col gap-2"><label for="leave-year-view">Allowance year</label><input id="leave-year-view" class="phase1-input" type="number" wire:model.live="year"></div>
    @endcan
    <section class="phase1-card flex flex-col gap-3"><h3 class="text-lg font-semibold">Allowances and remaining days</h3>@forelse ($allowances as $allowance)<div wire:key="allowance-{{ $allowance->id }}" class="rounded-xl border border-border p-3">{{ $allowance->first_name }} {{ $allowance->last_name }} · {{ ucfirst($allowance->leave_type) }} · {{ $allowance->half_days / 2 }} days total · {{ ($allowance->half_days - (int) $allowance->used) / 2 }} days remaining</div>@empty <p class="text-sm text-muted">No allowances for this year.</p> @endforelse</section>
    <section class="phase1-card flex flex-col gap-3"><h3 class="text-lg font-semibold">Recent requests</h3>@forelse ($requests as $request)<div wire:key="leave-{{ $request->id }}" class="rounded-xl border border-border p-3">#{{ $request->id }} · {{ $request->first_name }} {{ $request->last_name }} · {{ ucfirst($request->leave_type) }} · {{ $request->starts_on }} – {{ $request->ends_on }} · {{ $request->half_days / 2 }} days · {{ ucfirst($request->status) }}</div>@empty <p class="text-sm text-muted">No leave requests.</p> @endforelse</section>
    @can('hr.leave.approve')
        <section class="phase1-card grid gap-4 sm:grid-cols-2"><h3 class="text-lg font-semibold sm:col-span-2">Review or cancel leave</h3><div class="flex flex-col gap-2"><label for="leave-review">Request</label><select id="leave-review" class="phase1-input" wire:model="requestId"><option value="">Select request</option>@foreach ($requests->whereIn('status', ['pending', 'approved']) as $request)<option value="{{ $request->id }}">#{{ $request->id }} · {{ $request->first_name }} {{ $request->last_name }} · {{ $request->starts_on }} · {{ $request->status }}</option>@endforeach</select>@error('requestId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><div class="flex flex-col gap-2"><label for="leave-reason">Reason for rejection or cancellation</label><input id="leave-reason" class="phase1-input" wire:model="reason"></div><div class="flex flex-wrap gap-3 sm:col-span-2"><button type="button" class="phase1-button phase1-button-primary" wire:click="review(true)" wire:loading.attr="disabled">Approve</button><button type="button" class="phase1-button phase1-button-secondary" wire:click="review(false)" wire:loading.attr="disabled">Reject</button><button type="button" class="phase1-button phase1-button-secondary" wire:click="cancel" wire:loading.attr="disabled">Cancel leave</button></div></section>
    @endcan
</div>
