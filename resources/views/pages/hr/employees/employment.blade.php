<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use App\Services\MoneyAmount;
use App\Services\HrPayroll;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Employment history')] class extends Component
{
    #[Locked]
    public int $employeeId;
    public string $effectiveOn = '';
    public string $position = '';
    public string $employmentType = '';
    public string $status = 'active';
    public string $reason = '';
    public string $salaryDate = '';
    public string $rate = '';
    public string $rateUnit = 'monthly';
    public string $salaryReason = '';
    public string $defaultsDate = '';
    public string $defaultsReason = '';
    public array $payrollDefaults = [];

    public function mount(int $employee): void
    {
        [, $branch] = $this->context();
        $this->employeeId = $employee;
        $record = $this->employee($branch);
        $this->effectiveOn = now($branch->timezone)->toDateString();
        $this->salaryDate = $this->effectiveOn;
        $this->defaultsDate = $this->effectiveOn;
        $this->payrollDefaults = array_fill_keys(array_keys(HrPayroll::DEFAULT_FIELDS), '0');
        $latest = DB::table('hr_employment_changes')->where('branch_id', $branch->id)->where('employee_id', $record->id)
            ->where('effective_on', '<=', $this->effectiveOn)->orderByDesc('effective_on')->orderByDesc('id')->first();
        $this->position = $latest->position ?? $record->position;
        $this->employmentType = $latest->employment_type ?? $record->employment_type;
        $this->status = $latest->status ?? 'active';
    }

    public function addEmployment(): void
    {
        [$user, $branch] = $this->context('hr.employees.manage');
        $employee = $this->employee($branch);
        $data = $this->validate([
            'effectiveOn' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$employee->hired_on->toDateString()],
            'position' => ['required', 'string', 'max:100'],
            'employmentType' => ['required', 'string', 'max:100'],
            'status' => ['required', Rule::in(['active', 'on_leave', 'separated'])],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        DB::table('hr_employment_changes')->insert([
            'branch_id' => $branch->id, 'employee_id' => $employee->id, 'effective_on' => $data['effectiveOn'],
            'position' => $data['position'], 'employment_type' => $data['employmentType'], 'status' => $data['status'],
            'reason' => $data['reason'], 'recorded_by' => $user->id, 'created_at' => now(),
        ]);
        $this->reset('reason');
        session()->flash('status', 'Employment change recorded.');
    }

    public function addSalary(): void
    {
        [$user, $branch] = $this->context('hr.payroll.manage');
        abort_unless($user->can('hr.payroll.view'), 403);
        $employee = $this->employee($branch);
        $data = $this->validate([
            'salaryDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$employee->hired_on->toDateString()],
            'rate' => ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D', 'numeric', 'min:0.01', 'max:1000000000'],
            'rateUnit' => ['required', Rule::in(['monthly', 'daily', 'hourly'])],
            'salaryReason' => ['required', 'string', 'max:255'],
        ]);
        DB::table('hr_salary_changes')->insert([
            'branch_id' => $branch->id, 'employee_id' => $employee->id, 'effective_on' => $data['salaryDate'],
            'rate' => MoneyAmount::toMinorUnits($data['rate']), 'rate_unit' => $data['rateUnit'],
            'reason' => $data['salaryReason'], 'recorded_by' => $user->id, 'created_at' => now(),
        ]);
        $this->reset('rate', 'salaryReason');
        session()->flash('status', 'Salary change recorded. Payroll amounts still require manual review.');
    }

    public function with(): array
    {
        [$user, $branch] = $this->context();
        $employee = $this->employee($branch);
        return [
            'employee' => $employee,
            'history' => DB::table('hr_employment_changes')->where('branch_id', $branch->id)->where('employee_id', $employee->id)->orderByDesc('effective_on')->orderByDesc('id')->get(),
            'salaries' => $user->can('hr.payroll.view') ? DB::table('hr_salary_changes')->where('branch_id', $branch->id)->where('employee_id', $employee->id)->orderByDesc('effective_on')->orderByDesc('id')->get() : collect(),
            'payrollDefaultHistory' => $user->can('hr.payroll.view') ? DB::table('hr_employee_payroll_defaults')->where('branch_id', $branch->id)->where('employee_id', $employee->id)->orderByDesc('effective_on')->orderByDesc('id')->get() : collect(),
        ];
    }

    public function copyPayrollDefaults(int $id): void
    {
        [$user, $branch] = $this->context('hr.payroll.manage');
        abort_unless($user->can('hr.payroll.view'), 403);
        $employee = $this->employee($branch);
        $record = DB::table('hr_employee_payroll_defaults')->where('branch_id', $branch->id)->where('employee_id', $employee->id)->where('id', $id)->first();
        abort_unless($record !== null, 404);
        foreach (array_keys(HrPayroll::DEFAULT_FIELDS) as $field) {
            $this->payrollDefaults[$field] = MoneyAmount::fromMinorUnits((int) $record->$field);
        }
    }

    public function addPayrollDefaults(): void
    {
        [$user, $branch] = $this->context('hr.payroll.manage');
        abort_unless($user->can('hr.payroll.view'), 403);
        $employee = $this->employee($branch);
        $rules = [
            'defaultsDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$employee->hired_on->toDateString()],
            'defaultsReason' => ['required', 'string', 'max:255'],
            'payrollDefaults' => ['required', 'array:'.implode(',', array_keys(HrPayroll::DEFAULT_FIELDS))],
        ];
        foreach (array_keys(HrPayroll::DEFAULT_FIELDS) as $field) {
            $rules["payrollDefaults.$field"] = ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D', 'numeric', 'min:0', 'max:1000000000'];
        }
        $data = $this->validate($rules);
        $amounts = [];
        foreach (array_keys(HrPayroll::DEFAULT_FIELDS) as $field) {
            $amounts[$field] = MoneyAmount::toMinorUnits($data['payrollDefaults'][$field]);
        }
        DB::table('hr_employee_payroll_defaults')->insert($amounts + [
            'branch_id' => $branch->id, 'employee_id' => $employee->id, 'effective_on' => $data['defaultsDate'],
            'reason' => $data['defaultsReason'], 'recorded_by' => $user->id, 'created_at' => now(),
        ]);
        $this->reset('defaultsReason');
        session()->flash('status', 'Payroll defaults recorded. Existing payroll lines were not changed.');
    }

    private function employee(Branch $branch): Employee
    {
        return Employee::query()->where('branch_id', $branch->id)->findOrFail($this->employeeId);
    }

    private function context(?string $ability = null): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.employees.view') && ($ability === null || $user->can($ability)), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <div><a href="{{ route('hr.employees') }}" class="text-sm text-brand">Employees</a><h2 class="text-2xl font-semibold text-ink">{{ $employee->first_name }} {{ $employee->last_name }}</h2><p class="text-sm text-muted">Employee {{ $employee->employee_number }} · Hired {{ $employee->hired_on->toDateString() }}</p></div>
    @if (session('status')) <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm text-ink">{{ session('status') }}</div> @endif
    <section class="phase1-card flex flex-col gap-3"><h3 class="text-lg font-semibold">Employment history</h3><p class="text-sm text-muted">The latest entry for an effective date supersedes earlier entries; history is retained.</p>@forelse ($history as $item)<div wire:key="employment-{{ $item->id }}" class="rounded-xl border border-border p-3">{{ $item->effective_on }} · {{ $item->position }} · {{ $item->employment_type }} · {{ ucfirst(str_replace('_', ' ', $item->status)) }}<p class="text-sm text-muted">{{ $item->reason }}</p></div>@empty <p class="text-sm text-muted">No changes recorded.</p> @endforelse</section>
    @can('hr.employees.manage')
        <form wire:submit="addEmployment" class="phase1-card grid gap-4 sm:grid-cols-2"><h3 class="text-lg font-semibold sm:col-span-2">Record employment change</h3>
            @foreach (['effectiveOn' => 'Effective date', 'position' => 'Position', 'employmentType' => 'Employment type', 'reason' => 'Reason'] as $field => $label)<div class="flex flex-col gap-2"><label for="employment-{{ $field }}">{{ $label }}</label><input id="employment-{{ $field }}" class="phase1-input" type="{{ $field === 'effectiveOn' ? 'date' : 'text' }}" wire:model="{{ $field }}" required>@error($field) <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>@endforeach
            <div class="flex flex-col gap-2"><label for="employment-status">Status</label><select class="phase1-input" id="employment-status" wire:model="status"><option value="active">Active</option><option value="on_leave">On leave</option><option value="separated">Separated</option></select>@error('status') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><button class="phase1-button phase1-button-primary w-fit self-end" type="submit" wire:loading.attr="disabled">Record change</button></form>
    @endcan
    @can('hr.payroll.view')
        <section class="phase1-card flex flex-col gap-3"><h3 class="text-lg font-semibold">Salary history</h3>@forelse ($salaries as $salary)<div wire:key="salary-{{ $salary->id }}" class="rounded-xl border border-border p-3">{{ $salary->effective_on }} · {{ MoneyAmount::fromMinorUnits($salary->rate) }} / {{ $salary->rate_unit }}<p class="text-sm text-muted">{{ $salary->reason }}</p></div>@empty <p class="text-sm text-muted">No salary recorded.</p> @endforelse</section>
        @can('hr.payroll.manage')
            <form wire:submit="addSalary" class="phase1-card grid gap-4 sm:grid-cols-2"><h3 class="text-lg font-semibold sm:col-span-2">Record salary change</h3>
                @foreach (['salaryDate' => 'Effective date', 'rate' => 'Rate', 'salaryReason' => 'Reason'] as $field => $label)<div class="flex flex-col gap-2"><label for="salary-{{ $field }}">{{ $label }}</label><input id="salary-{{ $field }}" class="phase1-input" type="{{ $field === 'salaryDate' ? 'date' : ($field === 'rate' ? 'number' : 'text') }}" @if ($field === 'rate') step="0.01" min="0.01" @endif wire:model="{{ $field }}" required>@error($field) <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>@endforeach
                <div class="flex flex-col gap-2"><label for="salary-unit">Rate unit</label><select id="salary-unit" class="phase1-input" wire:model="rateUnit"><option value="monthly">Monthly</option><option value="daily">Daily</option><option value="hourly">Hourly</option></select>@error('rateUnit') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled">Record salary</button></form>
        @endcan
        <section class="phase1-card flex flex-col gap-3">
            <h3 class="text-lg font-semibold">Payroll defaults history</h3>
            <p class="text-sm text-muted">Amounts are for one payroll period, not monthly rates. These defaults are independent of salary history and must be kept in sync manually. The latest record for an effective date supersedes earlier entries; history is retained. Verify contribution timing and amounts for each payroll.</p>
            @forelse ($payrollDefaultHistory as $default)
                <div wire:key="payroll-default-{{ $default->id }}" class="rounded-xl border border-border p-3">
                    <p class="font-medium">Effective {{ $default->effective_on }} · {{ $default->reason }}</p>
                    <div class="grid gap-2 text-sm sm:grid-cols-2 lg:grid-cols-4">@foreach (HrPayroll::DEFAULT_FIELDS as $field => $label)<p>{{ $label }}: {{ MoneyAmount::fromMinorUnits($default->$field) }}</p>@endforeach</div>
                    @can('hr.payroll.manage')<button class="text-sm text-brand" type="button" wire:click="copyPayrollDefaults({{ $default->id }})" wire:loading.attr="disabled">Copy amounts to update form</button>@endcan
                </div>
            @empty <p class="text-sm text-muted">No payroll defaults recorded.</p> @endforelse
        </section>
        @can('hr.payroll.manage')
            <form wire:submit="addPayrollDefaults" class="phase1-card grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <h3 class="text-lg font-semibold sm:col-span-2 lg:col-span-3">Record or update payroll defaults</h3>
                <div class="flex flex-col gap-2"><label for="defaults-date">Effective date</label><input id="defaults-date" type="date" class="phase1-input" wire:model="defaultsDate" required>@error('defaultsDate') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                @foreach (HrPayroll::DEFAULT_FIELDS as $field => $label)
                    <div class="flex flex-col gap-2" wire:key="default-field-{{ $field }}"><label for="defaults-{{ $field }}">{{ $label }} per payroll</label><input id="defaults-{{ $field }}" class="phase1-input" type="number" step="0.01" min="0" wire:model="payrollDefaults.{{ $field }}" required>@error('payrollDefaults.'.$field) <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                @endforeach
                <div class="flex flex-col gap-2"><label for="defaults-reason">Reason</label><input id="defaults-reason" class="phase1-input" wire:model="defaultsReason" maxlength="255" required>@error('defaultsReason') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <button class="phase1-button phase1-button-primary w-fit self-end" type="submit" wire:loading.attr="disabled">Save payroll defaults</button>
            </form>
        @endcan
    @endcan
</div>
