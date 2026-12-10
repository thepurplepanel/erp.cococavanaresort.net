<?php

use App\Enums\NightAuditStatus;
use App\Models\Branch;
use App\Models\NightAudit;
use App\Models\User;
use App\Services\NightAuditService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Night audit')] class extends Component
{
    public string $businessDate = '';

    /**
     * @var array<int, array{id: int, business_date: string, status: string, started_at: ?string, completed_at: ?string}>
     */
    public array $audits = [];

    public function mount(): void
    {
        $user = $this->authorizedUser('night-audits.view');
        $branch = $this->currentBranch($user);
        $this->businessDate = now($branch->timezone)->toDateString();
        $this->loadAudits($branch);
    }

    public function runAudit(): void
    {
        $user = $this->authorizedUser('night-audits.manage');
        $branch = $this->currentBranch($user);
        $validated = $this->validate([
            'businessDate' => ['required', 'date_format:Y-m-d'],
        ]);

        if ($validated['businessDate'] > now($branch->timezone)->toDateString()) {
            $this->addError('businessDate', 'A night audit cannot run for a future business date.');

            return;
        }

        try {
            app(NightAuditService::class)->run(
                $branch,
                CarbonImmutable::parse($validated['businessDate'], $branch->timezone),
                $user,
            );
        } catch (ValidationException $exception) {
            $this->addError('businessDate', collect($exception->errors())->flatten()->first());
            $this->loadAudits($branch);

            return;
        } catch (\Throwable $exception) {
            report($exception);
            $this->addError('businessDate', 'The night audit failed. Review the application logs before retrying.');
            $this->loadAudits($branch);

            return;
        }

        $this->loadAudits($branch);
        session()->flash('status', 'Night audit completed. Re-running a completed date will not duplicate room charges.');
    }

    private function loadAudits(Branch $branch): void
    {
        $this->audits = $branch->nightAudits()
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->limit(60)
            ->get(['id', 'business_date', 'status', 'started_at', 'completed_at'])
            ->map(fn (NightAudit $audit): array => [
                'id' => $audit->id,
                'business_date' => $audit->business_date->toDateString(),
                'status' => $audit->status->value,
                'started_at' => $audit->started_at?->toDateTimeString(),
                'completed_at' => $audit->completed_at?->toDateTimeString(),
            ])
            ->all();
    }

    private function authorizedUser(string $permission): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can($permission), 403);

        return $user;
    }

    private function currentBranch(User $user): Branch
    {
        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 4 · BILLING</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">Night audit</h2>
        <p class="text-sm leading-6 text-muted">Post occupied room-night charges for a branch business date. Day stays are excluded.</p>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    @can('night-audits.manage')
        <section class="phase1-card flex flex-col gap-4" aria-labelledby="run-night-audit-title">
            <div>
                <h3 id="run-night-audit-title" class="text-lg font-semibold text-ink">Run an audit</h3>
                <p class="text-sm text-muted">Each branch can complete an audit once per business date. Completed audits are idempotent.</p>
            </div>
            <form class="flex flex-col gap-3 sm:flex-row sm:items-end" wire:submit="runAudit">
                <label class="flex max-w-xs flex-1 flex-col gap-2 text-sm font-medium text-ink" for="night-audit-business-date">
                    Business date
                    <input id="night-audit-business-date" class="phase1-input" type="date" wire:model="businessDate" required>
                    @error('businessDate') <span class="text-danger">{{ $message }}</span> @enderror
                </label>
                <button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled" wire:target="runAudit">
                    Run night audit
                </button>
            </form>
        </section>
    @endcan

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="night-audit-history-title">
        <div>
            <h3 id="night-audit-history-title" class="text-lg font-semibold text-ink">Audit history</h3>
            <p class="text-sm text-muted">The latest 60 business dates are shown.</p>
        </div>
        @forelse ($audits as $audit)
            <article wire:key="night-audit-{{ $audit['id'] }}" class="flex flex-col gap-2 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="font-medium text-ink">{{ $audit['business_date'] }}</p>
                    <p class="text-sm text-muted">
                        Started {{ $audit['started_at'] ?? 'not recorded' }}
                        @if ($audit['completed_at'])
                            · Completed {{ $audit['completed_at'] }}
                        @endif
                    </p>
                </div>
                <span @class([
                    'w-fit rounded-full px-2.5 py-1 text-xs font-medium capitalize',
                    'bg-brand-soft text-brand' => $audit['status'] === NightAuditStatus::Completed->value,
                    'bg-danger/10 text-danger' => $audit['status'] === NightAuditStatus::Failed->value,
                    'bg-amber-500/10 text-amber-700' => $audit['status'] === NightAuditStatus::Running->value,
                ])>{{ $audit['status'] }}</span>
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No night audits have been run</p>
                <p class="mt-1 text-sm text-muted">Run an audit to post eligible room-night charges for this branch.</p>
            </div>
        @endforelse
    </section>
</div>
