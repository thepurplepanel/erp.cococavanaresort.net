<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\HrPayroll;
use App\Services\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Payroll period')] class extends Component
{
    #[Locked]
    public int $periodId;
    public string $employeeId = '';
    public string $advanceId = '';
    public string $bonusAwardId = '';
    public array $amounts = [];
    public string $postingDate = '';
    public string $expenseId = '';
    public string $payableId = '';
    public string $deductionId = '';
    public string $serviceChargeId = '';
    public string $paymentDate = '';
    public string $methodId = '';
    public string $reason = '';
    public bool $reviewed = false;
    public string $voidDate = '';
    public string $voidReason = '';
    public bool $voidConfirmed = false;
    public string $remittanceCategory = 'sss';
    public string $remittanceAmount = '';
    public string $remittanceDate = '';
    public string $remittanceMethod = '';
    #[Locked]
    public string $remittanceKey = '';

    public function mount(int $period): void
    {
        [, $branch] = $this->context();
        $this->periodId = $period;
        $this->record($branch);
        $this->postingDate = now($branch->timezone)->toDateString();
        $this->paymentDate = $this->postingDate;
        $this->remittanceDate = $this->postingDate;
        $this->voidDate = $this->postingDate;
        $this->remittanceKey = (string) Str::uuid();
        $this->amounts = array_fill_keys(HrPayroll::AMOUNTS, '0');
        $this->advanceId = '';
        $this->bonusAwardId = '';
    }

    public function updatedEmployeeId(): void
    {
        [, $branch] = $this->context('hr.payroll.manage');
        $this->record($branch);
        $this->amounts = array_fill_keys(HrPayroll::AMOUNTS, '0');
        $this->advanceId = '';
        $this->bonusAwardId = '';
        if (! ctype_digit($this->employeeId)) {
            return;
        }
        $line = DB::table('hr_payroll_lines')->where('period_id', $this->periodId)
            ->where('employee_id', $this->employeeId)->first();
        if ($line !== null) {
            $this->advanceId = $line->advance_id === null ? '' : (string) $line->advance_id;
            $this->bonusAwardId = $line->bonus_award_id === null ? '' : (string) $line->bonus_award_id;
            foreach (HrPayroll::AMOUNTS as $field) {
                $this->amounts[$field] = MoneyAmount::fromMinorUnits($line->$field);
            }
        }
    }

    public function saveLine(): void
    {
        [$user, $branch] = $this->context('hr.payroll.manage');
        $rules = [
            'employeeId' => ['required', 'integer', 'min:1'],
            'advanceId' => ['nullable', 'integer', 'min:1'],
            'bonusAwardId' => ['nullable', 'integer', 'min:1'],
            'amounts' => ['required', 'array:'.implode(',', HrPayroll::AMOUNTS)],
        ];
        foreach (HrPayroll::AMOUNTS as $field) {
            $rules["amounts.$field"] = ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D', 'numeric', 'min:0', 'max:1000000000'];
        }
        $this->validate($rules);
        $minor = [];
        foreach (HrPayroll::AMOUNTS as $field) {
            $minor[$field] = MoneyAmount::toMinorUnits($this->amounts[$field]);
        }
        app(HrPayroll::class)->saveLine($branch, $user, $this->periodId, (int) $this->employeeId, $minor, $this->advanceId === '' ? null : (int) $this->advanceId, $this->bonusAwardId === '' ? null : (int) $this->bonusAwardId);
        session()->flash('status', 'Payroll line saved.');
    }

    public function loadPayrollDefaults(): void
    {
        [, $branch] = $this->context('hr.payroll.manage');
        $this->validate(['employeeId' => ['required', 'integer', 'min:1']]);
        $period = $this->record($branch);
        if ($period->status !== 'draft') {
            throw ValidationException::withMessages(['period' => 'Payroll defaults can only be loaded into a draft period.']);
        }
        $defaults = DB::table('hr_employee_payroll_defaults as defaults')
            ->join('employees', function ($join): void {
                $join->on('employees.id', '=', 'defaults.employee_id')->on('employees.branch_id', '=', 'defaults.branch_id');
            })
            ->where('defaults.branch_id', $branch->id)->where('defaults.employee_id', $this->employeeId)
            ->where('defaults.effective_on', '<=', $period->ends_on)
            ->orderByDesc('defaults.effective_on')->orderByDesc('defaults.id')->select('defaults.*')->first();
        if ($defaults === null) {
            throw ValidationException::withMessages(['employeeId' => 'No payroll defaults are available for this employee by the end of this period.']);
        }
        foreach (array_keys(HrPayroll::DEFAULT_FIELDS) as $field) {
            $this->amounts[$field] = MoneyAmount::fromMinorUnits((int) $defaults->$field);
        }
        session()->flash('status', 'Defaults effective '.$defaults->effective_on.' loaded into the form. Review and save the payroll line.');
    }

    public function submit(): void
    {
        [$user, $branch] = $this->context('hr.payroll.manage');
        app(HrPayroll::class)->submit($branch, $user, $this->periodId);
        session()->flash('status', 'Payroll submitted for review.');
    }

    public function returnToDraft(): void
    {
        [$user, $branch] = $this->context('hr.payroll.approve');
        app(HrPayroll::class)->returnToDraft($branch, $user, $this->periodId, $this->reason);
        session()->flash('status', 'Payroll returned to draft.');
    }

    public function approve(): void
    {
        [$user, $branch] = $this->context('hr.payroll.approve');
        $this->validate([
            'postingDate' => ['required', 'date_format:Y-m-d'],
            'expenseId' => ['required', 'integer', 'min:1'], 'payableId' => ['required', 'integer', 'min:1'],
            'deductionId' => ['required', 'integer', 'min:1'],
            'serviceChargeId' => ['nullable', 'integer', 'min:1'],
            'reviewed' => ['accepted'],
        ]);
        app(HrPayroll::class)->approve($branch, $user, $this->periodId, $this->postingDate, (int) $this->expenseId, (int) $this->payableId, (int) $this->deductionId, $this->reviewed, $this->serviceChargeId === '' ? null : (int) $this->serviceChargeId);
        session()->flash('status', 'Payroll approved and posted to accounting.');
    }

    public function pay(): void
    {
        [$user, $branch] = $this->context('hr.payroll.pay');
        $this->validate(['paymentDate' => ['required', 'date_format:Y-m-d'], 'methodId' => ['required', 'integer', 'min:1']]);
        app(HrPayroll::class)->pay($branch, $user, $this->periodId, $this->paymentDate, (int) $this->methodId);
        session()->flash('status', 'Payroll payment recorded.');
    }

    public function remit(): void
    {
        [$user, $branch] = $this->context('hr.payroll.remit');
        $this->validate([
            'remittanceCategory' => ['required', 'in:sss,philhealth,pagibig,tax,other'],
            'remittanceAmount' => ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D', 'numeric', 'min:0.01', 'max:10000000000'],
            'remittanceDate' => ['required', 'date_format:Y-m-d'],
            'remittanceMethod' => ['required', 'integer', 'min:1'],
        ]);
        app(HrPayroll::class)->remit($branch, $user, $this->periodId, $this->remittanceCategory, MoneyAmount::toMinorUnits($this->remittanceAmount), $this->remittanceDate, (int) $this->remittanceMethod, $this->remittanceKey);
        $this->remittanceKey = (string) Str::uuid();
        $this->remittanceAmount = '';
        session()->flash('status', 'Remittance recorded.');
    }

    public function voidPosted(): void
    {
        [$user, $branch] = $this->context('hr.payroll.approve');
        $this->validate([
            'voidDate' => ['required', 'date_format:Y-m-d'],
            'voidReason' => ['required', 'string', 'max:255'],
            'voidConfirmed' => ['accepted'],
        ]);
        app(HrPayroll::class)->voidPosted($branch, $user, $this->periodId, $this->voidDate, $this->voidReason, $this->voidConfirmed);
        session()->flash('status', 'Payroll and its related accounting entries were reversed.');
    }

    public function with(): array
    {
        [$user, $branch] = $this->context();
        $period = $this->record($branch);
        return [
            'period' => $period,
            'voidEvent' => $period->status === 'voided' ? DB::table('hr_payroll_events')->where('period_id', $period->id)->where('event', 'voided')->latest('id')->first() : null,
            'events' => DB::table('hr_payroll_events as event')->join('users', 'users.id', '=', 'event.actor_id')
                ->where('event.period_id', $period->id)->orderByDesc('event.id')->limit(100)
                ->get(['event.id', 'event.event', 'event.created_at', 'users.name as actor_name']),
            'lines' => DB::table('hr_payroll_lines')->where('period_id', $period->id)->orderBy('employee_name')->orderBy('id')->get(),
            'snapshots' => $period->status === 'draft' ? collect() : DB::table('hr_payroll_snapshots')->where('period_id', $period->id)->orderBy('id')->get()->keyBy('line_id')->map(fn ($snapshot) => json_decode($snapshot->inputs, true, 512, JSON_THROW_ON_ERROR)),
            'totals' => app(HrPayroll::class)->totals($period->id),
            'remittanceBalances' => in_array($period->status, ['approved', 'paid'], true) ? app(HrPayroll::class)->remittanceBalances($branch, $period->id) : [],
            'remittances' => in_array($period->status, ['approved', 'paid'], true) ? DB::table('hr_payroll_remittances')->where('period_id', $period->id)->orderBy('paid_on')->orderBy('id')->get() : collect(),
            'employees' => $user->can('hr.payroll.manage') && $period->status === 'draft'
                ? DB::table('employees')->where('branch_id', $branch->id)->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get(['id', 'first_name', 'last_name', 'employee_number']) : collect(),
            'advances' => $user->can('hr.advances.view') && $period->status === 'draft' && ctype_digit($this->employeeId)
                ? DB::table('hr_employee_advances')->where('branch_id', $branch->id)->where('employee_id', $this->employeeId)->where('status', 'issued')->orderBy('id')->get(['id', 'amount']) : collect(),
            'awards' => $user->can('hr.bonuses.view') && $period->status === 'draft' && ctype_digit($this->employeeId)
                ? DB::table('hr_bonus_awards')->where('branch_id', $branch->id)->where('employee_id', $this->employeeId)->where('status', 'approved')->orderBy('id')->get(['id', 'category', 'year', 'amount']) : collect(),
            'accounts' => $user->can('hr.payroll.approve') && $period->status === 'submitted'
                ? DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('is_active', true)->whereIn('type', ['expense', 'liability'])->orderBy('code')->get(['id', 'code', 'name', 'type']) : collect(),
            'methods' => (($user->can('hr.payroll.pay') && $period->status === 'approved') || ($user->can('hr.payroll.remit') && in_array($period->status, ['approved', 'paid'], true)))
                ? DB::table('payment_methods')->where('branch_id', $branch->id)->where('is_active', true)->whereNotNull('accounting_account_id')->orderBy('name')->get(['id', 'name']) : collect(),
        ];
    }

    private function record(Branch $branch): object
    {
        return DB::table('hr_payroll_periods')->where('branch_id', $branch->id)->where('id', $this->periodId)->first() ?? abort(404);
    }

    private function context(?string $ability = null): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.payroll.view') && ($ability === null || $user->can($ability)), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <div><a class="text-sm text-brand" href="{{ route('hr.payroll') }}">Payroll periods</a><h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $period->starts_on }} – {{ $period->ends_on }}</h2><p class="text-sm text-muted">Status: {{ ucfirst($period->status) }}. Enter independently reviewed figures; deductions are not automatically calculated.</p></div>
    @if (session('status')) <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm text-ink">{{ session('status') }}</div> @endif
    @if ($voidEvent !== null)
        @php($voidDetails = json_decode($voidEvent->details, true, 512, JSON_THROW_ON_ERROR))
        <p class="phase1-card text-sm text-muted">Voided on {{ $voidDetails['date'] }}: {{ $voidDetails['reason'] }}. Original payroll remains available for audit. Create a new period to replace it.</p>
    @endif
    @foreach (['period', 'accounts', 'date', 'amounts', 'reason', 'methodId', 'advanceId', 'bonusAwardId', 'remittance'] as $errorField) @error($errorField) <p class="text-sm text-danger">{{ $message }}</p> @enderror @endforeach
    @if ($period->status === 'draft')
        @can('hr.payroll.manage')
            <form wire:submit="saveLine" class="phase1-card flex flex-col gap-4">
                <h3 class="text-lg font-semibold">Employee earnings and deductions</h3>
                <div class="flex flex-col gap-2"><label for="pay-employee">Employee</label><select id="pay-employee" class="phase1-input" wire:model.live="employeeId" required><option value="">Select employee</option>@foreach ($employees as $employee)<option value="{{ $employee->id }}" wire:key="pay-employee-{{ $employee->id }}">{{ $employee->first_name }} {{ $employee->last_name }} ({{ $employee->employee_number }})</option>@endforeach</select>@error('employeeId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <div class="flex flex-col gap-2"><button type="button" class="phase1-button phase1-button-secondary w-fit" wire:click="loadPayrollDefaults" wire:confirm="Replace basic pay and government amounts in this form with the employee's payroll defaults?" wire:loading.attr="disabled">Load employee payroll defaults</button><p class="text-sm text-muted">Loads the latest record effective by the period end, including changes within the period. Basic pay and government amounts are per payroll; verify proration, eligibility and contribution timing. Other entries are unchanged. Save the line to apply.</p></div>
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach (['basic' => 'Basic pay', 'premium' => 'Premiums', 'bonus' => 'Bonuses', 'other_earnings' => 'Other earnings', 'service_charge' => 'Service charge share', 'sss' => 'SSS deduction', 'philhealth' => 'PhilHealth deduction', 'pagibig' => 'Pag-IBIG deduction', 'tax' => 'Withholding tax', 'other_deductions' => 'Other deductions', 'employer_sss' => 'Employer SSS', 'employer_philhealth' => 'Employer PhilHealth', 'employer_pagibig' => 'Employer Pag-IBIG', 'employer_other' => 'Other employer contributions'] as $field => $label)
                        <div class="flex flex-col gap-2" wire:key="pay-field-{{ $field }}"><label for="pay-{{ $field }}">{{ $label }}</label><input id="pay-{{ $field }}" class="phase1-input" type="number" step="0.01" min="0" wire:model="amounts.{{ $field }}" required>@error('amounts.'.$field) <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                    @endforeach
                </div>
                <p class="text-sm text-muted">Service charge shares are entered manually; eligibility, hours or days, collection totals, distribution and payment deadlines must be independently verified. These amounts must already be recognized and reconciled as a separate accounting liability. This page does not calculate or certify legal compliance.</p>
                @can('hr.advances.view')
                    <div class="grid gap-4 sm:grid-cols-2"><div class="flex flex-col gap-2"><label for="advance-id">Advance to repay</label><select id="advance-id" class="phase1-input" wire:model="advanceId"><option value="">None</option>@foreach ($advances as $advance)<option value="{{ $advance->id }}">#{{ $advance->id }} · Issued {{ MoneyAmount::fromMinorUnits($advance->amount) }}</option>@endforeach</select></div><div class="flex flex-col gap-2"><label for="advance-repayment">Advance repayment</label><input id="advance-repayment" class="phase1-input" type="number" step="0.01" min="0" wire:model="amounts.advance_repayment" required>@error('amounts.advance_repayment') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div></div>
                @endcan
                @can('hr.bonuses.view')
                    <div class="flex flex-col gap-2"><label for="bonus-award">Approved award included in bonus pay</label><select id="bonus-award" class="phase1-input" wire:model="bonusAwardId"><option value="">None</option>@foreach ($awards as $award)<option value="{{ $award->id }}">#{{ $award->id }} · {{ ucfirst($award->category) }} {{ $award->year }} · {{ MoneyAmount::fromMinorUnits($award->amount) }}</option>@endforeach</select><p class="text-sm text-muted">Include the selected award amount in the bonus field above. An award can only be used once in submitted or finalized payroll.</p></div>
                @endcan
                <button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled">Save employee line</button>
            </form>
            <button type="button" class="phase1-button phase1-button-secondary w-fit" wire:click="submit" wire:loading.attr="disabled">Submit for review</button>
        @endcan
    @endif
    <section class="phase1-card flex flex-col gap-3">
        <h3 class="text-lg font-semibold">Payroll register</h3>
        @forelse ($lines as $line)
            @php($gross = $line->basic + $line->premium + $line->bonus + $line->other_earnings + $line->service_charge)
            @php($deductions = $line->sss + $line->philhealth + $line->pagibig + $line->tax + $line->other_deductions + $line->advance_repayment)
            <div wire:key="pay-line-{{ $line->id }}" class="rounded-xl border border-border bg-app p-4">
                <p class="font-medium">{{ $line->employee_name }} ({{ $line->employee_number }})</p><p class="text-sm text-muted">Gross {{ MoneyAmount::fromMinorUnits($gross) }} · Deductions {{ MoneyAmount::fromMinorUnits($deductions) }} · Net {{ MoneyAmount::fromMinorUnits($gross - $deductions) }}</p>
                <details class="mt-2"><summary class="cursor-pointer text-sm text-brand">Review breakdown and submitted inputs</summary>
                    <div class="mt-2 grid gap-2 text-sm sm:grid-cols-2">
                        @foreach (['basic' => 'Basic', 'premium' => 'Premiums', 'bonus' => 'Bonus', 'other_earnings' => 'Other earnings', 'service_charge' => 'Service charge share', 'sss' => 'SSS', 'philhealth' => 'PhilHealth', 'pagibig' => 'Pag-IBIG', 'tax' => 'Tax', 'other_deductions' => 'Other deductions', 'advance_repayment' => 'Advance repayment', 'employer_sss' => 'Employer SSS', 'employer_philhealth' => 'Employer PhilHealth', 'employer_pagibig' => 'Employer Pag-IBIG', 'employer_other' => 'Other employer contributions'] as $field => $label)
                            <p>{{ $label }}: {{ MoneyAmount::fromMinorUnits($line->$field) }}</p>
                        @endforeach
                    </div>
                    @if ($snapshots->has($line->id))
                        @php($snapshot = $snapshots->get($line->id))
                        <div class="mt-3 flex flex-col gap-2 text-sm"><p class="font-medium">Attendance ({{ count($snapshot['attendance']) }} records) · Scheduled days ({{ count($snapshot['schedules']) }})</p>
                            @forelse ($snapshot['attendance'] as $attendance) <p>{{ $attendance['work_date'] }} · {{ str_replace('_', ' ', $attendance['status']) }} · Late {{ $attendance['late_minutes'] }} min · Overtime {{ $attendance['overtime_minutes'] }} min</p> @empty <p>No attendance recorded for this period. Review eligibility and pay manually.</p> @endforelse
                            @if (count($snapshot['schedules']) === 0) <p>No schedules recorded for this period.</p> @endif
                            @forelse ($snapshot['salary'] as $salary) <p>Salary effective {{ $salary['effective_on'] }}: {{ MoneyAmount::fromMinorUnits($salary['rate']) }} / {{ $salary['rate_unit'] }}</p> @empty <p>No salary history recorded. Verify basic pay manually.</p> @endforelse
                            @foreach ($snapshot['employment'] as $employment) <p>Employment effective {{ $employment['effective_on'] }}: {{ $employment['position'] }} · {{ $employment['status'] }}</p> @endforeach
                            @foreach ($snapshot['leave'] as $leave) <p>Approved leave {{ $leave['starts_on'] }} – {{ $leave['ends_on'] }}: {{ $leave['half_days'] / 2 }} days total (may span periods).</p> @endforeach
                            @foreach ($snapshot['holidays'] as $holiday) <p>Holiday {{ $holiday['holiday_date'] }}: {{ $holiday['name'] }} · {{ str_replace('_', ' ', $holiday['kind']) }}</p> @endforeach
                        </div>
                    @endif
                </details>
                @if (in_array($period->status, ['approved', 'paid'], true)) <a class="text-sm text-brand" href="{{ route('hr.payroll.payslip', [$period->id, $line->id]) }}">View payslip</a> @endif
            </div>
        @empty <p class="text-sm text-muted">No payroll lines.</p> @endforelse
        <p class="font-medium">Gross {{ MoneyAmount::fromMinorUnits($totals['gross']) }} · Deductions {{ MoneyAmount::fromMinorUnits($totals['deductions']) }} · Net {{ MoneyAmount::fromMinorUnits($totals['net']) }} · Employer contributions {{ MoneyAmount::fromMinorUnits($totals['employer']) }}</p>
    </section>
    @if ($period->status === 'submitted')
        @can('hr.payroll.approve')
            <form wire:submit="approve" class="phase1-card grid gap-4 sm:grid-cols-2">
                <h3 class="text-lg font-semibold sm:col-span-2">Review and post</h3>
                <p class="text-sm text-muted sm:col-span-2">Verify each amount and account before approval. All deductions and employer contributions post to the selected deductions liability account.</p>
                <div class="flex flex-col gap-2"><label for="posting-date">Posting date</label><input id="posting-date" type="date" class="phase1-input" wire:model="postingDate" required>@error('postingDate') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                @foreach (['expenseId' => ['Payroll expense', 'expense'], 'payableId' => ['Net payroll payable', 'liability'], 'deductionId' => ['Deductions payable', 'liability']] as $field => [$label, $type])
                    <div class="flex flex-col gap-2" wire:key="account-select-{{ $field }}"><label for="{{ $field }}">{{ $label }}</label><select id="{{ $field }}" class="phase1-input" wire:model="{{ $field }}" required><option value="">Select account</option>@foreach ($accounts->where('type', $type) as $account)<option value="{{ $account->id }}">{{ $account->code }} - {{ $account->name }}</option>@endforeach</select>@error($field) <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                @endforeach
                @if ($totals['service_charge'] > 0)
                    <div class="flex flex-col gap-2 sm:col-span-2"><label for="service-charge-account">Service charge liability</label><select id="service-charge-account" class="phase1-input" wire:model="serviceChargeId" required><option value="">Select a separate liability account</option>@foreach ($accounts->where('type', 'liability') as $account)<option value="{{ $account->id }}">{{ $account->code }} - {{ $account->name }}</option>@endforeach</select>@error('serviceChargeId') <p class="text-sm text-danger">{{ $message }}</p> @enderror<p class="text-sm text-muted">Total shares {{ MoneyAmount::fromMinorUnits($totals['service_charge']) }} will debit this liability, not payroll expense. Verify the recorded liability and distribution independently.</p></div>
                @endif
                <label class="flex items-start gap-2 sm:col-span-2"><input type="checkbox" wire:model="reviewed"> I reviewed the payroll breakdown, submitted inputs, statutory amounts and account mappings.</label>@error('reviewed') <p class="text-sm text-danger sm:col-span-2">{{ $message }}</p> @enderror
                <button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled">Approve and post</button>
            </form>
            <form wire:submit="returnToDraft" class="phase1-card flex flex-col gap-3"><label for="return-reason">Reason for returning payroll</label><input id="return-reason" class="phase1-input" wire:model="reason" required><button class="phase1-button phase1-button-secondary w-fit" type="submit">Return to draft</button></form>
        @endcan
    @endif
    @if ($period->status === 'approved' && $totals['net'] === 0)
        <p class="phase1-card text-sm text-muted">No payroll payment is required because the net amount is zero. The period remains approved.</p>
    @elseif ($period->status === 'approved')
        @can('hr.payroll.pay')
            <form wire:submit="pay" wire:confirm="Record the entire net payroll as paid using this single payment method?" class="phase1-card grid gap-4 sm:grid-cols-3">
                <p class="text-sm text-muted sm:col-span-3">This records the entire net payroll as one payment from one payment method. Individual payments and split methods are not tracked.</p>
                <div class="flex flex-col gap-2"><label for="payment-date">Payment date</label><input id="payment-date" class="phase1-input" type="date" wire:model="paymentDate" required>@error('paymentDate') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <div class="flex flex-col gap-2"><label for="pay-method">Payment method</label><select id="pay-method" class="phase1-input" wire:model="methodId" required><option value="">Select method</option>@foreach ($methods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach</select></div>
                <button class="phase1-button phase1-button-primary self-end" type="submit" wire:loading.attr="disabled">Record payment</button>
            </form>
        @endcan
    @endif
    @if (in_array($period->status, ['approved', 'paid'], true))
        @can('hr.payroll.approve')
            <form wire:submit="voidPosted" wire:confirm="Void the entire payroll and reverse all its accounting entries?" class="phase1-card grid gap-4 sm:grid-cols-2">
                <h3 class="text-lg font-semibold sm:col-span-2">Void posted payroll</h3>
                <p class="text-sm text-muted sm:col-span-2">This reverses the entire payroll, its aggregate payment and all remittances together. It does not retrieve money from employees or agencies. Resolve and verify any real-world refunds separately before proceeding. Re-enter corrected payroll in a new period. Payment and remittance permissions are also required when applicable.</p>
                <div class="flex flex-col gap-2"><label for="pay-void-date">Reversal date</label><input id="pay-void-date" type="date" class="phase1-input" wire:model="voidDate" required>@error('voidDate') <p class="text-sm text-danger">{{ $message }}</p> @enderror @error('date') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <div class="flex flex-col gap-2"><label for="pay-void-reason">Reason</label><input id="pay-void-reason" class="phase1-input" wire:model="voidReason" maxlength="255" required>@error('voidReason') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <label class="flex gap-2 sm:col-span-2"><input type="checkbox" wire:model="voidConfirmed"> I verified any payment and remittance refunds or external corrections and understand this only reverses accounting records.</label>@error('voidConfirmed') <p class="text-sm text-danger sm:col-span-2">{{ $message }}</p> @enderror
                <button class="phase1-button phase1-button-secondary w-fit" type="submit" wire:loading.attr="disabled">Void entire payroll</button>
            </form>
        @endcan
        <section class="phase1-card flex flex-col gap-3"><h3 class="text-lg font-semibold">Deduction and contribution liabilities</h3><p class="text-sm text-muted">Employee deductions and employer shares are combined by category. Amounts are manually reviewed, not statutory filings.</p>
            @foreach ($remittanceBalances as $category => $balance)<div class="rounded-xl border border-border p-3">{{ ucfirst($category) }} · Due {{ MoneyAmount::fromMinorUnits($balance['due']) }} · Remitted {{ MoneyAmount::fromMinorUnits($balance['paid']) }} · Remaining {{ MoneyAmount::fromMinorUnits($balance['remaining']) }}</div>@endforeach
            @foreach ($remittances as $remittance)<p wire:key="remittance-{{ $remittance->id }}" class="text-sm text-muted">{{ $remittance->paid_on }} · {{ ucfirst($remittance->category) }} · {{ MoneyAmount::fromMinorUnits($remittance->amount) }}</p>@endforeach
        </section>
        @can('hr.payroll.remit')
            <form wire:submit="remit" class="phase1-card grid gap-4 sm:grid-cols-2"><h3 class="text-lg font-semibold sm:col-span-2">Record remittance</h3>
                <div class="flex flex-col gap-2"><label for="remit-category">Category</label><select id="remit-category" class="phase1-input" wire:model="remittanceCategory">@foreach (array_keys(HrPayroll::REMITTANCE_CATEGORIES) as $category)<option value="{{ $category }}">{{ ucfirst($category) }}</option>@endforeach</select>@error('remittanceCategory') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <div class="flex flex-col gap-2"><label for="remit-amount">Amount</label><input id="remit-amount" class="phase1-input" type="number" step="0.01" min="0.01" wire:model="remittanceAmount" required>@error('remittanceAmount') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <div class="flex flex-col gap-2"><label for="remit-date">Date</label><input id="remit-date" class="phase1-input" type="date" wire:model="remittanceDate" required>@error('remittanceDate') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <div class="flex flex-col gap-2"><label for="remit-method">Payment method</label><select id="remit-method" class="phase1-input" wire:model="remittanceMethod" required><option value="">Select method</option>@foreach ($methods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach</select>@error('remittanceMethod') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled">Record remittance</button>
            </form>
        @endcan
    @endif
    <section class="phase1-card flex flex-col gap-3">
        <h3 class="text-lg font-semibold">Recent payroll activity</h3>
        <p class="text-sm text-muted">The latest 100 events, shown in server time.</p>
        @foreach ($events as $event)
            <p class="text-sm" wire:key="payroll-event-{{ $event->id }}">{{ $event->created_at }} · {{ $event->actor_name }} · {{ str_replace('_', ' ', ucfirst($event->event)) }}</p>
        @endforeach
    </section>
</div>
