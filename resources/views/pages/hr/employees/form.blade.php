<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Employee profile')] class extends Component
{
    #[Locked]
    public ?int $employeeId = null;
    public string $employeeNumber = '';
    public string $firstName = '';
    public string $lastName = '';
    public string $position = '';
    public string $employmentType = '';
    public string $hiredOn = '';
    public string $email = '';
    public string $phone = '';

    public function mount(?int $employee = null): void
    {
        $branch = $this->authorizedBranch();
        if ($employee === null) {
            return;
        }
        $record = Employee::query()->where('branch_id', $branch->id)->findOrFail($employee);
        $this->employeeId = $record->id;
        $this->employeeNumber = $record->employee_number;
        $this->firstName = $record->first_name;
        $this->lastName = $record->last_name;
        $this->position = $record->position;
        $this->employmentType = $record->employment_type;
        $this->hiredOn = $record->hired_on->toDateString();
        $this->email = $record->email ?? '';
        $this->phone = $record->phone ?? '';
    }

    public function save(): void
    {
        $branch = $this->authorizedBranch();
        $data = $this->validate([
            'employeeNumber' => ['required', 'string', 'max:50', Rule::unique('employees', 'employee_number')->where('branch_id', $branch->id)->ignore($this->employeeId)],
            'firstName' => ['required', 'string', 'max:100'],
            'lastName' => ['required', 'string', 'max:100'],
            'position' => [$this->employeeId === null ? 'required' : 'nullable', 'string', 'max:100'],
            'employmentType' => [$this->employeeId === null ? 'required' : 'nullable', 'string', 'max:100'],
            'hiredOn' => [$this->employeeId === null ? 'required' : 'nullable', 'date_format:Y-m-d'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
        ]);
        $attributes = [
            'employee_number' => $data['employeeNumber'], 'first_name' => $data['firstName'],
            'last_name' => $data['lastName'],
            'email' => $data['email'] ?: null, 'phone' => $data['phone'] ?: null,
        ];
        if ($this->employeeId === null) {
            DB::transaction(function () use ($attributes, $branch, $data): void {
                $employee = Employee::query()->create($attributes + [
                    'branch_id' => $branch->id, 'position' => $data['position'],
                    'employment_type' => $data['employmentType'], 'hired_on' => $data['hiredOn'],
                ]);
                DB::table('hr_employment_changes')->insert([
                    'branch_id' => $branch->id, 'employee_id' => $employee->id, 'effective_on' => $data['hiredOn'],
                    'position' => $data['position'], 'employment_type' => $data['employmentType'],
                    'status' => 'active', 'reason' => 'Initial employment', 'recorded_by' => auth()->id(), 'created_at' => now(),
                ]);
            }, attempts: 3);
        } else {
            Employee::query()->where('branch_id', $branch->id)->findOrFail($this->employeeId)->update($attributes);
        }
        session()->flash('status', 'Employee saved.');
        $this->redirect(route('hr.employees'));
    }

    private function authorizedBranch(): Branch
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.employees.view') && $user->can('hr.employees.manage'), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return $branch;
    }
};
?>

<div class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $employeeId === null ? 'Add employee' : 'Edit employee' }}</h2>
    <form class="phase1-card flex flex-col gap-5" wire:submit="save">
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach (['employeeNumber' => 'Employee number', 'firstName' => 'First name', 'lastName' => 'Last name', 'position' => 'Position', 'employmentType' => 'Employment type', 'hiredOn' => 'Hire date', 'email' => 'Email', 'phone' => 'Phone'] as $field => $label)
                @if ($employeeId !== null && in_array($field, ['position', 'employmentType', 'hiredOn'], true)) @continue @endif
                <div class="flex flex-col gap-2" wire:key="employee-field-{{ $field }}">
                    <label class="text-sm font-medium text-ink" for="employee-{{ $field }}">{{ $label }}</label>
                    <input class="phase1-input" id="employee-{{ $field }}" type="{{ $field === 'hiredOn' ? 'date' : ($field === 'email' ? 'email' : 'text') }}" wire:model="{{ $field }}" @required(! in_array($field, ['email', 'phone'], true))>
                    @error($field) <p class="text-sm text-danger">{{ $message }}</p> @enderror
                </div>
            @endforeach
        </div>
        <div class="flex flex-wrap justify-end gap-3 border-t border-border pt-4">
            <a class="phase1-button phase1-button-secondary" href="{{ route('hr.employees') }}">Cancel</a>
            <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled">Save employee</button>
        </div>
    </form>
</div>
