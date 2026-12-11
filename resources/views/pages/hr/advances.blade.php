<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\HrAdvances;
use App\Services\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Employee advances')] class extends Component
{
    public string $employeeId = '';
    public string $amount = '';
    public string $advanceId = '';
    public string $issuedOn = '';
    public string $receivableId = '';
    public string $methodId = '';
    public string $reason = '';
    public string $voidAdvanceId = '';
    public string $voidDate = '';
    public string $voidReason = '';
    public bool $voidConfirmed = false;

    public function mount(): void
    {
        [, $branch] = $this->context();
        $this->issuedOn = now($branch->timezone)->toDateString();
        $this->voidDate = $this->issuedOn;
    }

    public function requestAdvance(): void
    {
        [$user, $branch] = $this->context('hr.advances.manage');
        $this->validate([
            'employeeId' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D', 'numeric', 'min:0.01', 'max:1000000000'],
        ]);
        app(HrAdvances::class)->request($branch, $user, (int) $this->employeeId, MoneyAmount::toMinorUnits($this->amount));
        $this->reset('employeeId', 'amount');
        session()->flash('status', 'Advance submitted for review.');
    }

    public function review(bool $approve): void
    {
        [$user, $branch] = $this->context('hr.advances.approve');
        $rules = ['advanceId' => ['required', 'integer', 'min:1']];
        if ($approve) {
            $rules += ['issuedOn' => ['required', 'date_format:Y-m-d'], 'receivableId' => ['required', 'integer', 'min:1'], 'methodId' => ['required', 'integer', 'min:1']];
        } else {
            $rules['reason'] = ['required', 'string', 'max:255'];
        }
        $this->validate($rules);
        app(HrAdvances::class)->review($branch, $user, (int) $this->advanceId, $approve, $this->issuedOn, (int) $this->receivableId, (int) $this->methodId, $this->reason);
        $this->reset('advanceId', 'receivableId', 'methodId', 'reason');
        session()->flash('status', $approve ? 'Advance issued and posted.' : 'Advance rejected.');
    }

    public function with(): array
    {
        [$user, $branch] = $this->context();
        $repayments = DB::table('hr_payroll_lines as line')->join('hr_payroll_periods as period', 'period.id', '=', 'line.period_id')
            ->where('period.branch_id', $branch->id)->whereIn('period.status', ['approved', 'paid'])
            ->whereNotNull('line.advance_id')->groupBy('line.advance_id')->selectRaw('line.advance_id, SUM(line.advance_repayment) as repaid');
        return [
            'employees' => $user->can('hr.advances.manage') ? DB::table('employees')->where('branch_id', $branch->id)->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get() : collect(),
            'advances' => DB::table('hr_employee_advances as advances')
                ->join('employees', function ($join): void {
                    $join->on('employees.id', '=', 'advances.employee_id')->on('employees.branch_id', '=', 'advances.branch_id');
                })->leftJoinSub($repayments, 'repayments', 'repayments.advance_id', '=', 'advances.id')
                ->where('advances.branch_id', $branch->id)->orderByDesc('advances.id')->limit(100)
                ->get(['advances.*', 'employees.first_name', 'employees.last_name', 'repayments.repaid']),
            'accounts' => $user->can('hr.advances.approve') ? DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('is_active', true)->where('type', 'asset')->whereNull('financial_kind')->orderBy('code')->get(['id', 'code', 'name']) : collect(),
            'methods' => $user->can('hr.advances.approve') ? DB::table('payment_methods')->where('branch_id', $branch->id)->where('is_active', true)->whereNotNull('accounting_account_id')->orderBy('name')->get(['id', 'name']) : collect(),
        ];
    }

    public function voidIssued(): void
    {
        [$user, $branch] = $this->context('hr.advances.approve');
        $this->validate([
            'voidAdvanceId' => ['required', 'integer', 'min:1'],
            'voidDate' => ['required', 'date_format:Y-m-d'],
            'voidReason' => ['required', 'string', 'max:255'],
            'voidConfirmed' => ['accepted'],
        ]);
        app(HrAdvances::class)->voidIssued($branch, $user, (int) $this->voidAdvanceId, $this->voidDate, $this->voidReason, $this->voidConfirmed);
        $this->reset('voidAdvanceId', 'voidReason', 'voidConfirmed');
        session()->flash('status', 'Advance accounting entry reversed.');
    }

    private function context(?string $ability = null): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.employees.view') && $user->can('hr.advances.view') && ($ability === null || $user->can($ability)), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <div><h2 class="text-2xl font-semibold tracking-tight text-ink">Employee advances</h2><p class="text-sm text-muted">Advances require a separate reviewer and are posted when issued. Repayments are recorded in approved payroll.</p></div>
    @if (session('status')) <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm text-ink">{{ session('status') }}</div> @endif
    @foreach (['advance', 'accounts'] as $field) @error($field) <p class="text-sm text-danger">{{ $message }}</p> @enderror @endforeach
    @can('hr.advances.manage')
        <form wire:submit="requestAdvance" class="phase1-card grid gap-4 sm:grid-cols-3">
            <div class="flex flex-col gap-2"><label for="advance-employee">Employee</label><select class="phase1-input" id="advance-employee" wire:model="employeeId" required><option value="">Select employee</option>@foreach ($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->first_name }} {{ $employee->last_name }} ({{ $employee->employee_number }})</option>@endforeach</select>@error('employeeId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <div class="flex flex-col gap-2"><label for="advance-amount">Amount</label><input id="advance-amount" class="phase1-input" type="number" step="0.01" min="0.01" wire:model="amount" required>@error('amount') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <button type="submit" class="phase1-button phase1-button-primary self-end" wire:loading.attr="disabled">Request advance</button>
        </form>
    @endcan
    <section class="phase1-card flex flex-col gap-3">
        <h3 class="text-lg font-semibold">Recent advances</h3>
        @forelse ($advances as $advance)
            <div wire:key="advance-{{ $advance->id }}" class="rounded-xl border border-border bg-app p-4"><p class="font-medium">#{{ $advance->id }} · {{ $advance->first_name }} {{ $advance->last_name }}</p><p class="text-sm text-muted">{{ ucfirst($advance->status) }} · Amount {{ MoneyAmount::fromMinorUnits($advance->amount) }} @if ($advance->status === 'issued') · Outstanding {{ MoneyAmount::fromMinorUnits($advance->amount - (int) $advance->repaid) }} @elseif ($advance->status === 'voided') · {{ $advance->voided_on }} · {{ $advance->void_reason }} @endif</p></div>
        @empty <p class="text-sm text-muted">No advances recorded.</p> @endforelse
    </section>
    @can('hr.advances.approve')
        <section class="phase1-card flex flex-col gap-4">
            <h3 class="text-lg font-semibold">Review advance</h3>
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="flex flex-col gap-2"><label for="advance-review">Pending advance</label><select id="advance-review" class="phase1-input" wire:model="advanceId"><option value="">Select advance</option>@foreach ($advances->where('status', 'pending') as $advance)<option value="{{ $advance->id }}">#{{ $advance->id }} · {{ $advance->first_name }} {{ $advance->last_name }} · {{ MoneyAmount::fromMinorUnits($advance->amount) }}</option>@endforeach</select>@error('advanceId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <div class="flex flex-col gap-2"><label for="advance-date">Issue date</label><input id="advance-date" class="phase1-input" type="date" wire:model="issuedOn">@error('issuedOn') <p class="text-sm text-danger">{{ $message }}</p> @enderror @error('date') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <div class="flex flex-col gap-2"><label for="advance-receivable">Employee advances receivable account</label><select id="advance-receivable" class="phase1-input" wire:model="receivableId"><option value="">Select account</option>@foreach ($accounts as $account)<option value="{{ $account->id }}">{{ $account->code }} - {{ $account->name }}</option>@endforeach</select>@error('receivableId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <div class="flex flex-col gap-2"><label for="advance-method">Payment method</label><select id="advance-method" class="phase1-input" wire:model="methodId"><option value="">Select method</option>@foreach ($methods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach</select>@error('methodId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
                <div class="flex flex-col gap-2 sm:col-span-2"><label for="advance-reason">Reason if rejecting</label><input id="advance-reason" class="phase1-input" wire:model="reason">@error('reason') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            </div>
            <div class="flex flex-wrap gap-3"><button class="phase1-button phase1-button-primary" type="button" wire:click="review(true)" wire:loading.attr="disabled">Approve and issue</button><button class="phase1-button phase1-button-secondary" type="button" wire:click="review(false)" wire:loading.attr="disabled">Reject</button></div>
        </section>
        <form wire:submit="voidIssued" wire:confirm="Void the issued advance and reverse its accounting entry?" class="phase1-card grid gap-4 sm:grid-cols-2">
            <h3 class="text-lg font-semibold sm:col-span-2">Void issued advance</h3>
            <p class="text-sm text-muted sm:col-span-2">This only reverses accounting; it does not recover money. Verify any refund separately. Remove the advance from draft payroll or void related posted payroll first.</p>
            <div class="flex flex-col gap-2"><label for="advance-void-id">Issued advance</label><select id="advance-void-id" class="phase1-input" wire:model="voidAdvanceId" required><option value="">Select advance</option>@foreach ($advances->where('status', 'issued') as $advance)<option value="{{ $advance->id }}">#{{ $advance->id }} · {{ $advance->first_name }} {{ $advance->last_name }}</option>@endforeach</select>@error('voidAdvanceId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <div class="flex flex-col gap-2"><label for="advance-void-date">Reversal date</label><input id="advance-void-date" type="date" class="phase1-input" wire:model="voidDate" required>@error('voidDate') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <div class="flex flex-col gap-2 sm:col-span-2"><label for="advance-void-reason">Reason</label><input id="advance-void-reason" class="phase1-input" wire:model="voidReason" maxlength="255" required>@error('voidReason') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <label class="flex gap-2 sm:col-span-2"><input type="checkbox" wire:model="voidConfirmed"> I verified any refund or external correction and understand this only reverses accounting records.</label>@error('voidConfirmed') <p class="text-sm text-danger sm:col-span-2">{{ $message }}</p> @enderror
            <button type="submit" class="phase1-button phase1-button-secondary w-fit" wire:loading.attr="disabled">Void advance</button>
        </form>
    @endcan
</div>
