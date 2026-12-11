<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Employees')] class extends Component
{
    public string $search = '';

    public function with(): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.employees.view'), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        $search = trim($this->search);
        $today = now($branch->timezone)->toDateString();

        return ['employees' => Employee::query()->where('branch_id', $branch->id)
            ->addSelect(['current_position' => DB::table('hr_employment_changes')->select('position')
                ->whereColumn('employee_id', 'employees.id')->whereColumn('branch_id', 'employees.branch_id')
                ->where('effective_on', '<=', $today)->orderByDesc('effective_on')->orderByDesc('id')->limit(1)])
            ->addSelect(['current_employment_type' => DB::table('hr_employment_changes')->select('employment_type')
                ->whereColumn('employee_id', 'employees.id')->whereColumn('branch_id', 'employees.branch_id')
                ->where('effective_on', '<=', $today)->orderByDesc('effective_on')->orderByDesc('id')->limit(1)])
            ->addSelect(['current_status' => DB::table('hr_employment_changes')->select('status')
                ->whereColumn('employee_id', 'employees.id')->whereColumn('branch_id', 'employees.branch_id')
                ->where('effective_on', '<=', $today)->orderByDesc('effective_on')->orderByDesc('id')->limit(1)])
            ->addSelect('employees.*')
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('first_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%")->orWhere('employee_number', 'like', "%{$search}%")))
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id')->limit(100)->get()];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div><h2 class="text-2xl font-semibold tracking-tight text-ink">Employees</h2><p class="text-sm text-muted">Employee records for the current branch.</p></div>
        @can('hr.employees.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('hr.employees.create') }}">Add employee</a>
        @endcan
    </section>
    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif
    <section class="phase1-card flex flex-col gap-4">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div><h3 class="text-lg font-semibold text-ink">Employee directory</h3><p class="text-sm text-muted">The first 100 matching employees are shown.</p></div>
            <label class="sr-only" for="employee-search">Search employees</label>
            <input id="employee-search" class="phase1-input w-full sm:max-w-sm" type="search" wire:model.live.debounce.250ms="search" placeholder="Search name or employee number">
        </div>
        @forelse ($employees as $employee)
            <article wire:key="employee-{{ $employee->id }}" class="flex items-start gap-3 rounded-xl border border-border bg-app p-4">
                <div class="min-w-0 flex-1"><h4 class="font-semibold text-ink">{{ $employee->first_name }} {{ $employee->last_name }}</h4><p class="text-sm text-muted">{{ $employee->employee_number }} · {{ $employee->current_position ?? $employee->position }} · {{ $employee->current_employment_type ?? $employee->employment_type }} · {{ ucfirst($employee->current_status ?? 'active') }}</p></div>
                <details
                    class="header-popover relative shrink-0"
                    x-data
                    x-on:click.outside="$el.removeAttribute('open')"
                    x-on:keydown.escape.stop="$el.removeAttribute('open'); $refs.actionTrigger.focus()"
                >
                    <summary
                        x-ref="actionTrigger"
                        class="grid size-10 cursor-pointer place-items-center rounded-xl border border-border bg-surface text-ink transition hover:bg-app focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                        aria-label="Actions for employee {{ $employee->first_name }} {{ $employee->last_name }}"
                        title="Employee actions"
                    >
                        <svg class="size-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                            <circle cx="12" cy="5" r="1.5"></circle>
                            <circle cx="12" cy="12" r="1.5"></circle>
                            <circle cx="12" cy="19" r="1.5"></circle>
                        </svg>
                    </summary>
                    <div
                        class="header-popover-menu absolute right-0 top-[calc(100%+0.5rem)] z-50 w-80 max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border border-border bg-surface py-1 text-ink shadow-lg"
                        x-on:click="if ($event.target.closest('a, button:not(:disabled)')) { $el.closest('details').removeAttribute('open'); $refs.actionTrigger.focus() }"
                    >
                        <a class="px-4 py-3 text-left text-sm hover:bg-app" href="{{ route('hr.employees.employment', $employee->id) }}">Employment history</a>
                        @can('hr.employees.sensitive.view')
                            <a class="px-4 py-3 text-left text-sm hover:bg-app" href="{{ route('hr.employees.private-details', $employee->id) }}">Private details</a>
                        @endcan
                        @can('hr.employees.manage')
                            <a class="px-4 py-3 text-left text-sm hover:bg-app" href="{{ route('hr.employees.edit', $employee->id) }}">Edit employee</a>
                        @endcan
                    </div>
                </details>
            </article>
        @empty
            <p class="text-sm text-muted">No employees found.</p>
        @endforelse
    </section>
</div>
