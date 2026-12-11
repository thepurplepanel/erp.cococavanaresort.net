<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\HrReports;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('HR reports')] class extends Component
{
    public string $type = '';
    public string $from = '';
    public string $to = '';
    #[Locked]
    public array $applied = [];

    public function mount(): void
    {
        [$user, $branch] = $this->context();
        $today = now($branch->timezone);
        $this->from = $today->copy()->startOfMonth()->toDateString();
        $this->to = $today->toDateString();
        $this->type = array_key_first(app(HrReports::class)->available($user)) ?? '';
    }

    public function apply(): void
    {
        [$user, $branch] = $this->context();
        $filters = app(HrReports::class)->validate(['type' => $this->type, 'from' => $this->from, 'to' => $this->to]);
        app(HrReports::class)->report($branch, $user, $filters);
        $this->applied = $filters;
    }

    public function with(): array
    {
        [$user, $branch] = $this->context();
        return [
            'types' => app(HrReports::class)->available($user),
            'branch' => $branch,
            'report' => $this->applied === [] ? null : app(HrReports::class)->report($branch, $user, $this->applied),
        ];
    }

    private function context(): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.reports.view'), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <div><h2 class="text-2xl font-semibold text-ink">HR reports</h2><p class="text-sm text-muted">Reports and exports contain confidential employee information.</p></div>
    @if (count($types) === 0)
        <p class="phase1-card text-sm text-muted">No report types are available with your current permissions.</p>
    @else
        <form wire:submit="apply" class="phase1-card grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div class="flex flex-col gap-2"><label for="hr-report-type">Report</label><select class="phase1-input" id="hr-report-type" wire:model="type">@foreach ($types as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>@error('type') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <div class="flex flex-col gap-2"><label for="hr-report-from">From</label><input id="hr-report-from" class="phase1-input" type="date" wire:model="from" required>@error('from') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <div class="flex flex-col gap-2"><label for="hr-report-to">To</label><input id="hr-report-to" class="phase1-input" type="date" wire:model="to" required>@error('to') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <button type="submit" class="phase1-button phase1-button-primary self-end" wire:loading.attr="disabled">Apply</button>
        </form>
    @endif
    @if ($report !== null)
        <section class="phase1-card flex flex-col gap-4">
            <div class="flex flex-wrap items-start justify-between gap-3"><div><h3 class="text-lg font-semibold">{{ $report['title'] }}</h3><p class="text-sm text-muted">{{ $report['note'] }}</p><p class="text-sm text-muted">Preview shows up to 100 rows; print and CSV include all matching rows. Currency: {{ $branch->currency }}.</p></div><div class="flex gap-2"><a class="phase1-button phase1-button-secondary" href="{{ route('hr.reports.print', $applied) }}">Print</a><a class="phase1-button phase1-button-secondary" href="{{ route('hr.reports.export', $applied) }}">Export CSV</a></div></div>
            <div class="overflow-x-auto"><table class="w-full text-left text-sm"><thead><tr>@foreach ($report['headers'] as $header)<th class="border-b border-border p-2">{{ $header }}</th>@endforeach</tr></thead><tbody>@forelse (array_slice($report['rows'], 0, 100) as $row)<tr wire:key="report-row-{{ $loop->index }}">@foreach ($row as $cell)<td class="border-b border-border p-2">{{ $cell }}</td>@endforeach</tr>@empty<tr><td class="p-2" colspan="{{ count($report['headers']) }}">No matching records.</td></tr>@endforelse</tbody></table></div>
        </section>
    @endif
</div>
