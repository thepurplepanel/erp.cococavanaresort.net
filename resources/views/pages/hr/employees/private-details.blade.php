<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Private employee details')] class extends Component
{
    private const FIELDS = [
        'birthDate' => 'birth_date', 'address' => 'address', 'sssNumber' => 'sss_number',
        'philhealthNumber' => 'philhealth_number', 'pagibigNumber' => 'pagibig_number',
        'taxNumber' => 'tax_number', 'bankName' => 'bank_name', 'bankAccount' => 'bank_account',
        'emergencyName' => 'emergency_name', 'emergencyPhone' => 'emergency_phone',
    ];

    #[Locked]
    public int $employeeId;
    public string $birthDate = '';
    public string $address = '';
    public string $sssNumber = '';
    public string $philhealthNumber = '';
    public string $pagibigNumber = '';
    public string $taxNumber = '';
    public string $bankName = '';
    public string $bankAccount = '';
    public string $emergencyName = '';
    public string $emergencyPhone = '';

    public function mount(int $employee): void
    {
        [, $branch] = $this->context();
        $this->employeeId = $employee;
        $this->employee($branch);
        $details = DB::table('hr_employee_private_details')->where('branch_id', $branch->id)->where('employee_id', $employee)->first();
        if ($details !== null) {
            foreach (self::FIELDS as $property => $column) {
                $this->$property = $details->$column === null ? '' : Crypt::decryptString($details->$column);
            }
        }
    }

    public function save(): void
    {
        [$user, $branch] = $this->context('hr.employees.sensitive.manage');
        $this->employee($branch);
        $rules = [];
        foreach (self::FIELDS as $property => $column) {
            $rules[$property] = ['nullable', 'string', 'max:'.($property === 'address' ? 1000 : 255)];
        }
        $rules['birthDate'] = ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'];
        $data = $this->validate($rules);
        DB::transaction(function () use ($user, $branch, $data): void {
            Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
            $old = DB::table('hr_employee_private_details')->where('branch_id', $branch->id)->where('employee_id', $this->employeeId)->first();
            $values = [];
            $changed = [];
            foreach (self::FIELDS as $property => $column) {
                $value = trim($data[$property] ?? '');
                $previous = $old === null || $old->$column === null ? '' : Crypt::decryptString($old->$column);
                if ($value !== $previous) {
                    $changed[] = $column;
                }
                $values[$column] = $value === '' ? null : Crypt::encryptString($value);
            }
            if ($changed === []) {
                return;
            }
            if ($old === null) {
                $id = DB::table('hr_employee_private_details')->insertGetId($values + [
                    'branch_id' => $branch->id, 'employee_id' => $this->employeeId, 'updated_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                $id = $old->id;
                DB::table('hr_employee_private_details')->where('id', $id)->update($values + ['updated_by' => $user->id, 'updated_at' => now()]);
            }
            DB::table('hr_employee_private_events')->insert([
                'private_details_id' => $id, 'actor_id' => $user->id,
                'fields' => json_encode($changed, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }, attempts: 3);
        session()->flash('status', 'Private details saved.');
    }

    public function with(): array
    {
        [, $branch] = $this->context();
        return ['employee' => $this->employee($branch)];
    }

    private function employee(Branch $branch): Employee
    {
        return Employee::query()->where('branch_id', $branch->id)->findOrFail($this->employeeId);
    }

    private function context(?string $ability = null): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.employees.view') && $user->can('hr.employees.sensitive.view') && ($ability === null || $user->can($ability)), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <div><a class="text-sm text-brand" href="{{ route('hr.employees') }}">Employees</a><h2 class="text-2xl font-semibold text-ink">Private details · {{ $employee->first_name }} {{ $employee->last_name }}</h2><p class="text-sm text-muted">Restricted information is encrypted in storage. Only enter information required for employment and payroll.</p></div>
    @if (session('status')) <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm text-ink">{{ session('status') }}</div> @endif
    <form wire:submit="save" class="phase1-card flex flex-col gap-4" autocomplete="off">
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach (['birthDate' => 'Birth date', 'address' => 'Address', 'sssNumber' => 'SSS number', 'philhealthNumber' => 'PhilHealth number', 'pagibigNumber' => 'Pag-IBIG number', 'taxNumber' => 'Tax identification number', 'bankName' => 'Bank or payment provider', 'bankAccount' => 'Bank or account number', 'emergencyName' => 'Emergency contact name', 'emergencyPhone' => 'Emergency contact phone'] as $field => $label)
                <div class="flex flex-col gap-2" wire:key="private-{{ $field }}"><label for="private-{{ $field }}">{{ $label }}</label><input id="private-{{ $field }}" class="phase1-input" type="{{ $field === 'birthDate' ? 'date' : 'text' }}" wire:model="{{ $field }}" @cannot('hr.employees.sensitive.manage') disabled @endcannot>@error($field) <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            @endforeach
        </div>
        @can('hr.employees.sensitive.manage') <button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled">Save private details</button> @endcan
    </form>
</div>
