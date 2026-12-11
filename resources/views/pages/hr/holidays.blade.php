<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Holidays')] class extends Component
{
    public string $holidayDate = '';
    public string $name = '';
    public string $kind = 'regular';
    public string $holidayId = '';
    public string $reason = '';

    public function addHoliday(): void
    {
        [$user, $branch] = $this->context('hr.attendance.manage');
        $data = $this->validate([
            'holidayDate' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', Rule::in(['regular', 'special_nonworking', 'special_working', 'local'])],
        ]);
        DB::transaction(function () use ($user, $branch, $data): void {
            Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
            if (DB::table('hr_holidays')->where('branch_id', $branch->id)->where('holiday_date', $data['holidayDate'])
                ->where('name', $data['name'])->whereNull('voided_at')->exists()) {
                throw ValidationException::withMessages(['name' => 'This holiday already exists on that date.']);
            }
            DB::table('hr_holidays')->insert([
                'branch_id' => $branch->id, 'holiday_date' => $data['holidayDate'], 'name' => $data['name'],
                'kind' => $data['kind'], 'recorded_by' => $user->id, 'created_at' => now(),
            ]);
        }, attempts: 3);
        $this->reset('name');
        session()->flash('status', 'Holiday recorded.');
    }

    public function voidHoliday(): void
    {
        [$user, $branch] = $this->context('hr.attendance.manage');
        $data = $this->validate(['holidayId' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:255']]);
        $count = DB::table('hr_holidays')->where('branch_id', $branch->id)->where('id', $data['holidayId'])->whereNull('voided_at')
            ->update(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => $data['reason']]);
        if ($count !== 1) {
            throw ValidationException::withMessages(['holidayId' => 'Holiday is unavailable or already voided.']);
        }
        $this->reset('holidayId', 'reason');
        session()->flash('status', 'Holiday voided; add a corrected entry if needed.');
    }

    public function with(): array
    {
        [, $branch] = $this->context();
        return ['holidays' => DB::table('hr_holidays')->where('branch_id', $branch->id)->orderByDesc('holiday_date')->orderByDesc('id')->limit(200)->get()];
    }

    private function context(?string $ability = null): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('hr.employees.view') && $user->can('hr.attendance.view') && ($ability === null || $user->can($ability)), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $user->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists(), 403);
        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <div><h2 class="text-2xl font-semibold text-ink">Holidays</h2><p class="text-sm text-muted">Enter and verify national and local holiday dates and classifications. These entries do not automatically calculate pay.</p></div>
    @if (session('status')) <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm text-ink">{{ session('status') }}</div> @endif
    @can('hr.attendance.manage')
        <form wire:submit="addHoliday" class="phase1-card grid gap-4 sm:grid-cols-2">
            <div class="flex flex-col gap-2"><label for="holiday-date">Date</label><input id="holiday-date" class="phase1-input" type="date" wire:model="holidayDate" required>@error('holidayDate') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <div class="flex flex-col gap-2"><label for="holiday-name">Name</label><input id="holiday-name" class="phase1-input" wire:model="name" required>@error('name') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <div class="flex flex-col gap-2"><label for="holiday-kind">Classification</label><select id="holiday-kind" class="phase1-input" wire:model="kind"><option value="regular">Regular holiday</option><option value="special_nonworking">Special non-working</option><option value="special_working">Special working</option><option value="local">Local — review classification</option></select>@error('kind') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div>
            <button type="submit" class="phase1-button phase1-button-primary w-fit self-end" wire:loading.attr="disabled">Add holiday</button>
        </form>
    @endcan
    <section class="phase1-card flex flex-col gap-3"><h3 class="text-lg font-semibold">Holiday calendar</h3>
        @forelse ($holidays as $holiday)<div wire:key="holiday-{{ $holiday->id }}" class="rounded-xl border border-border p-3">{{ $holiday->holiday_date }} · {{ $holiday->name }} · {{ str_replace('_', ' ', ucfirst($holiday->kind)) }} @if ($holiday->voided_at) · Voided: {{ $holiday->void_reason }} @endif</div>@empty <p class="text-sm text-muted">No holidays entered.</p> @endforelse
    </section>
    @can('hr.attendance.manage')
        <form wire:submit="voidHoliday" class="phase1-card grid gap-4 sm:grid-cols-2"><h3 class="text-lg font-semibold sm:col-span-2">Void incorrect holiday</h3><div class="flex flex-col gap-2"><label for="void-holiday">Holiday</label><select id="void-holiday" class="phase1-input" wire:model="holidayId" required><option value="">Select holiday</option>@foreach ($holidays->whereNull('voided_at') as $holiday)<option value="{{ $holiday->id }}">{{ $holiday->holiday_date }} · {{ $holiday->name }}</option>@endforeach</select>@error('holidayId') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><div class="flex flex-col gap-2"><label for="holiday-reason">Reason</label><input id="holiday-reason" class="phase1-input" wire:model="reason" required>@error('reason') <p class="text-sm text-danger">{{ $message }}</p> @enderror</div><button class="phase1-button phase1-button-secondary w-fit" type="submit" wire:loading.attr="disabled">Void holiday</button></form>
    @endcan
</div>
