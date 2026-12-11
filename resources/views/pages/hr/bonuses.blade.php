<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\HrBonuses;
use App\Services\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Bonuses')] class extends Component
{
    public string $employeeId = '';
    public string $category = 'thirteenth';
    public string $year = '';
    public string $amount = '';
    public string $reason = '';
    public string $overrideReason = '';
    public string $awardId = '';
    public string $reviewReason = '';
    #[Locked]
    public ?array $estimate = null;

    public function mount(): void
    {
        [, $branch] = $this->context();
        $this->year = now($branch->timezone)->format('Y');
    }

    public function updatedEmployeeId(): void { $this->estimate = null; }
    public function updatedYear(): void { $this->estimate = null; }

    public function calculate(): void
    {
        [$user, $branch] = $this->context();
        $this->validate(['employeeId' => ['required', 'integer', 'min:1'], 'year' => ['required', 'integer', 'between:1900,2100']]);
        $this->estimate = app(HrBonuses::class)->estimate($branch, $user, (int) $this->employeeId, (int) $this->year);
    }

    public function requestAward(): void
    {
        [$user, $branch] = $this->context('hr.bonuses.manage');
        $this->validate([
            'employeeId' => ['required', 'integer', 'min:1'], 'category' => ['required', 'in:thirteenth,summer,other'],
            'year' => ['required', 'integer', 'between:1900,2100'], 'amount' => ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D', 'numeric', 'min:0.01', 'max:1000000000'],
            'reason' => ['required', 'string', 'max:255'], 'overrideReason' => ['nullable', 'string', 'max:255'],
        ]);
        app(HrBonuses::class)->request($branch, $user, (int) $this->employeeId, $this->category, (int) $this->year, MoneyAmount::toMinorUnits($this->amount), $this->reason, $this->overrideReason);
        $this->reset('amount', 'reason', 'overrideReason', 'estimate');
        session()->flash('status', 'Award submitted for review.');
    }

    public function review(bool $approve): void
    {
        [$user, $branch] = $this->context('hr.bonuses.approve');
        $this->validate(['awardId' => ['required', 'integer', 'min:1']]);
        app(HrBonuses::class)->review($branch, $user, (int) $this->awardId, $approve, $this->reviewReason);
        $this->reset('awardId', 'reviewReason');
        session()->flash('status', $approve ? 'Award approved.' : 'Award rejected.');
    }

    public function voidAward(): void
    {
        [$user, $branch] = $this->context('hr.bonuses.approve');
        $this->validate(['awardId' => ['required', 'integer', 'min:1']]);
        app(HrBonuses::class)->void($branch, $user, (int) $this->awardId, $this->reviewReason);
        $this->reset('awardId', 'reviewReason');
        session()->flash('status', 'Award voided.');
    }

    public function with(): array
    {
        [, $branch] = $this->context();
        $usage = DB::table('hr_payroll_lines as line')->join('hr_payroll_periods as period', 'period.id', '=', 'line.period_id')
            ->where('period.branch_id', $branch->id)->whereIn('period.status', ['submitted', 'approved', 'paid'])
            ->whereNotNull('line.bonus_award_id')->select('line.bonus_award_id')->distinct();
        return [
            'employees' => DB::table('employees')->where('branch_id', $branch->id)->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get(),
            'awards' => DB::table('hr_bonus_awards as award')->join('employees', function ($join): void {
                $join->on('employees.id', '=', 'award.employee_id')->on('employees.branch_id', '=', 'award.branch_id');
            })->leftJoinSub($usage, 'usage', 'usage.bonus_award_id', '=', 'award.id')
                ->leftJoin('hr_bonus_award_events as requested', function ($join): void {
                    $join->on('requested.award_id', '=', 'award.id')->where('requested.event', '=', 'requested');
                })->where('award.branch_id', $branch->id)->orderByDesc('award.id')->limit(100)
                ->get(['award.*', 'employees.first_name', 'employees.last_name', 'usage.bonus_award_id as used_award', 'requested.reason as override_reason']),
        ];
    }

    private function context(?string $ability = null): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.employees.view') && $user->can('hr.payroll.view') && $user->can('hr.bonuses.view') && ($ability === null || $user->can($ability)), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <div><h2 class="text-2xl font-semibold text-ink">Bonuses and 13th-month pay</h2><p class="text-sm text-muted">Awards require review before inclusion in payroll. Confirm eligibility and legal rules independently.</p></div>
    @if (session('status')) <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm text-ink">{{ session('status') }}</div> @endif
    @foreach (['award', 'overrideReason', 'reason', 'year'] as $field) @error($field) <p class="text-sm text-danger">{{ $message }}</p> @enderror @endforeach
    <section class="phase1-card flex flex-col gap-4">
        <h3 class="text-lg font-semibold">Estimate 13th-month pay</h3>
        <p class="text-sm text-muted">Estimate = approved basic pay recorded in fully contained payroll periods for this year ÷ 12. It can be incomplete: review eligibility, prior records, adjustments, exclusions and unpaid or cross-year periods.</p>
        <div class="grid gap-4 sm:grid-cols-2"><div class="flex flex-col gap-2"><label for="bonus-employee">Employee</label><select id="bonus-employee" class="phase1-input" wire:model.live="employeeId"><option value="">Select employee</option>@foreach ($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->first_name }} {{ $employee->last_name }} ({{ $employee->employee_number }})</option>@endforeach</select>@error('employeeId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><div class="flex flex-col gap-2"><label for="bonus-year">Year</label><input id="bonus-year" class="phase1-input" type="number" wire:model.live="year"></div></div>
        <button type="button" class="phase1-button phase1-button-secondary w-fit" wire:click="calculate" wire:loading.attr="disabled">Calculate estimate</button>
        @if ($estimate !== null)
            <p class="text-sm">Recorded basic: {{ MoneyAmount::fromMinorUnits($estimate['basic']) }} · Existing pending/approved awards: {{ MoneyAmount::fromMinorUnits($estimate['awarded']) }}</p>
            @if ($estimate['estimate'] === null) <p class="text-sm text-danger">A payroll period crosses the year boundary. Calculate the award manually and explain the override.</p> @else <p class="text-sm">Estimate: {{ MoneyAmount::fromMinorUnits($estimate['estimate']) }} · Remaining estimate: {{ MoneyAmount::fromMinorUnits($estimate['remaining']) }}</p> @endif
        @endif
        @can('hr.bonuses.manage')
            <form wire:submit="requestAward" class="grid gap-4 border-t border-border pt-4 sm:grid-cols-2"><h3 class="font-semibold sm:col-span-2">Request award</h3><div class="flex flex-col gap-2"><label for="bonus-category">Category</label><select id="bonus-category" class="phase1-input" wire:model="category"><option value="thirteenth">13th-month pay</option><option value="summer">Summer bonus</option><option value="other">Other bonus</option></select>@error('category') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><div class="flex flex-col gap-2"><label for="bonus-amount">Amount</label><input id="bonus-amount" class="phase1-input" type="number" step="0.01" min="0.01" wire:model="amount" required>@error('amount') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><div class="flex flex-col gap-2"><label for="bonus-reason">Reason</label><input id="bonus-reason" class="phase1-input" wire:model="reason" required></div><div class="flex flex-col gap-2"><label for="bonus-override">Explanation if estimate is exceeded or unavailable</label><input id="bonus-override" class="phase1-input" wire:model="overrideReason"></div><button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled">Submit award</button></form>
        @endcan
    </section>
    <section class="phase1-card flex flex-col gap-3"><h3 class="text-lg font-semibold">Recent awards</h3>
        @forelse ($awards as $award)<div wire:key="award-{{ $award->id }}" class="rounded-xl border border-border p-3"><p>#{{ $award->id }} · {{ $award->first_name }} {{ $award->last_name }} · {{ ucfirst($award->category) }} {{ $award->year }} · {{ MoneyAmount::fromMinorUnits($award->amount) }} · {{ ucfirst($award->status) }} @if ($award->used_award) · Attached to submitted or finalized payroll @endif</p><p class="text-sm text-muted">{{ $award->reason }} @if ($award->estimate !== null) · Estimate at request {{ MoneyAmount::fromMinorUnits($award->estimate) }} @endif @if ($award->override_reason) · Override: {{ $award->override_reason }} @endif</p></div>@empty <p class="text-sm text-muted">No awards yet.</p> @endforelse
    </section>
    @can('hr.bonuses.approve')
        <section class="phase1-card grid gap-4 sm:grid-cols-2"><h3 class="text-lg font-semibold sm:col-span-2">Review award</h3><div class="flex flex-col gap-2"><label for="bonus-review">Award</label><select id="bonus-review" class="phase1-input" wire:model="awardId"><option value="">Select award</option>@foreach ($awards->whereIn('status', ['pending', 'approved']) as $award)<option value="{{ $award->id }}">#{{ $award->id }} · {{ $award->first_name }} {{ $award->last_name }} · {{ MoneyAmount::fromMinorUnits($award->amount) }} · {{ $award->status }}</option>@endforeach</select>@error('awardId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><div class="flex flex-col gap-2"><label for="bonus-review-reason">Reason for rejection or void</label><input id="bonus-review-reason" class="phase1-input" wire:model="reviewReason">@error('reason') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><div class="flex flex-wrap gap-3 sm:col-span-2"><button type="button" class="phase1-button phase1-button-primary" wire:click="review(true)" wire:loading.attr="disabled">Approve</button><button type="button" class="phase1-button phase1-button-secondary" wire:click="review(false)" wire:loading.attr="disabled">Reject</button><button type="button" class="phase1-button phase1-button-secondary" wire:click="voidAward" wire:loading.attr="disabled">Void award</button></div></section>
    @endcan
</div>
