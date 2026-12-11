<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Payslip')] class extends Component
{
    #[Locked]
    public int $periodId;
    #[Locked]
    public int $lineId;

    public function mount(int $period, int $line): void
    {
        $this->periodId = $period;
        $this->lineId = $line;
    }

    public function with(): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.payroll.view'), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        $period = DB::table('hr_payroll_periods')->where('branch_id', $branch->id)->where('id', $this->periodId)
            ->whereIn('status', ['approved', 'paid'])->first();
        abort_unless($period !== null, 404);
        $line = DB::table('hr_payroll_lines')->where('period_id', $period->id)->where('id', $this->lineId)->first();
        abort_unless($line !== null, 404);
        $gross = $line->basic + $line->premium + $line->bonus + $line->other_earnings + $line->service_charge;
        $deductions = $line->sss + $line->philhealth + $line->pagibig + $line->tax + $line->other_deductions + $line->advance_repayment;
        return compact('branch', 'period', 'line', 'gross', 'deductions');
    }
};
?>

<div class="mx-auto flex w-full max-w-3xl flex-col gap-6">
    <div class="flex flex-wrap items-center justify-between gap-3 print:hidden">
        <a class="text-sm text-brand" href="{{ route('hr.payroll.period', $period->id) }}">Back to payroll</a>
        <button class="phase1-button phase1-button-secondary" type="button" onclick="window.print()">Print payslip</button>
    </div>
    <section class="phase1-card flex flex-col gap-5">
        <div><h2 class="text-2xl font-semibold text-ink">Payslip</h2><p>{{ $branch->name }} · {{ $period->starts_on }} – {{ $period->ends_on }}</p></div>
        <div><p class="font-semibold">{{ $line->employee_name }}</p><p class="text-sm text-muted">Employee number: {{ $line->employee_number }} · {{ ucfirst($period->status) }}</p></div>
        <div class="grid gap-6 sm:grid-cols-2">
            <div><h3 class="font-semibold">Earnings</h3>@foreach (['basic' => 'Basic', 'premium' => 'Premiums', 'bonus' => 'Bonus', 'other_earnings' => 'Other earnings', 'service_charge' => 'Service charge share'] as $field => $label)<div class="flex justify-between gap-4 border-b border-border py-2"><span>{{ $label }}</span><span>{{ MoneyAmount::fromMinorUnits($line->$field) }}</span></div>@endforeach</div>
            <div><h3 class="font-semibold">Deductions</h3>@foreach (['sss' => 'SSS', 'philhealth' => 'PhilHealth', 'pagibig' => 'Pag-IBIG', 'tax' => 'Withholding tax', 'other_deductions' => 'Other deductions', 'advance_repayment' => 'Advance repayment'] as $field => $label)<div class="flex justify-between gap-4 border-b border-border py-2"><span>{{ $label }}</span><span>{{ MoneyAmount::fromMinorUnits($line->$field) }}</span></div>@endforeach</div>
        </div>
        <div class="border-t border-border pt-4 font-semibold">Gross {{ $branch->currency }} {{ MoneyAmount::fromMinorUnits($gross) }} · Deductions {{ MoneyAmount::fromMinorUnits($deductions) }} · Net {{ MoneyAmount::fromMinorUnits($gross - $deductions) }}</div>
    </section>
</div>
