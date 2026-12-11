<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\HrPayroll;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Payroll')] class extends Component
{
    public string $start = '';
    public string $end = '';

    public function createPeriod(): void
    {
        [$user, $branch] = $this->context();
        $id = app(HrPayroll::class)->createPeriod($branch, $user, $this->start, $this->end);
        $this->redirect(route('hr.payroll.period', $id));
    }

    public function with(): array
    {
        [, $branch] = $this->context();
        return ['periods' => DB::table('hr_payroll_periods')->where('branch_id', $branch->id)
            ->orderByDesc('starts_on')->orderByDesc('id')->limit(100)->get()];
    }

    private function context(): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.payroll.view'), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <div><h2 class="text-2xl font-semibold tracking-tight text-ink">Payroll periods</h2><p class="text-sm text-muted">Enter reviewed earnings and deductions manually. Statutory amounts are not calculated automatically.</p></div>
    @can('hr.payroll.manage')
        <form wire:submit="createPeriod" class="phase1-card grid gap-4 sm:grid-cols-3">
            <div class="flex flex-col gap-2"><label for="payroll-start">From</label><input id="payroll-start" class="phase1-input" type="date" wire:model="start" required>@error('start') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <div class="flex flex-col gap-2"><label for="payroll-end">To</label><input id="payroll-end" class="phase1-input" type="date" wire:model="end" required>@error('end') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <button type="submit" class="phase1-button phase1-button-primary self-end" wire:loading.attr="disabled">Create period</button>
        </form>
    @endcan
    <section class="phase1-card flex flex-col gap-3">
        <h3 class="text-lg font-semibold text-ink">Recent periods</h3>
        @forelse ($periods as $period)
            <a wire:key="period-{{ $period->id }}" class="rounded-xl border border-border bg-app p-4 text-ink" href="{{ route('hr.payroll.period', $period->id) }}">{{ $period->starts_on }} – {{ $period->ends_on }} · {{ ucfirst($period->status) }}</a>
        @empty
            <p class="text-sm text-muted">No payroll periods yet.</p>
        @endforelse
    </section>
</div>
