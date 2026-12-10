<?php

use App\Models\Activity;
use App\Models\Branch;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public string $branchName = '';

    /**
     * @var array<int, array{
     *     id: int,
     *     actor: string,
     *     event: string,
     *     subject: string,
     *     description: string,
     *     datetime: string,
     *     timestamp: string
     * }>
     */
    public array $activities = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('activity-log.view'), 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        $this->branchName = $branch->name;
        $this->activities = Activity::query()
            ->where('branch_id', $branch->id)
            ->with('causer')
            ->latest('created_at')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (Activity $activity): array => [
                'id' => $activity->id,
                'actor' => $activity->causer?->name ?? 'System',
                'event' => ucfirst(str_replace('_', ' ', $activity->event ?? 'activity')),
                'subject' => class_basename($activity->subject_type ?? 'Workspace'),
                'description' => $activity->description,
                'datetime' => $activity->created_at?->toIso8601String() ?? '',
                'timestamp' => $activity->created_at?->diffForHumans() ?? '',
            ])
            ->all();
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · GOVERNANCE</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">Activity log</h2>
        <p class="text-sm leading-6 text-muted">Recent audited changes for {{ $branchName }}. Activity from other branches is not included.</p>
    </section>

    <section class="phase1-card flex flex-col gap-5" aria-labelledby="audit-events-title">
        <div class="flex items-start justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="audit-events-title" class="text-lg font-semibold text-ink">Branch audit history</h3>
                <p class="text-sm text-muted">Showing the latest {{ count($activities) }} events.</p>
            </div>
            <span class="rounded-full bg-brand-soft px-3 py-1 text-xs font-medium text-brand">Branch scoped</span>
        </div>

        @if ($activities !== [])
            <ol class="flex flex-col divide-y divide-border">
                @foreach ($activities as $activity)
                    <li wire:key="audit-{{ $activity['id'] }}" class="flex items-start gap-4 py-4 first:pt-0 last:pb-0">
                        <span class="mt-0.5 grid size-9 shrink-0 place-items-center rounded-full bg-brand-soft text-brand">
                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M12 8v4l2.5 2.5"></path>
                                <circle cx="12" cy="12" r="9"></circle>
                            </svg>
                        </span>
                        <div class="flex min-w-0 flex-1 flex-col gap-2 sm:flex-row sm:items-start sm:justify-between sm:gap-6">
                            <div class="flex min-w-0 flex-col gap-1">
                                <p class="text-sm font-semibold text-ink">{{ $activity['actor'] }} <span class="font-normal text-muted">{{ strtolower($activity['event']) }}</span> {{ $activity['subject'] }}</p>
                                <p class="text-sm text-muted">{{ $activity['description'] }}</p>
                            </div>
                            <time datetime="{{ $activity['datetime'] }}" class="shrink-0 text-xs text-muted">{{ $activity['timestamp'] }}</time>
                        </div>
                    </li>
                @endforeach
            </ol>
        @else
            <div class="rounded-xl border border-dashed border-border bg-app px-5 py-10 text-center">
                <p class="font-semibold text-ink">No audit events yet</p>
                <p class="mt-1 text-sm text-muted">Changes to this branch's organization settings, membership, and preferences will be recorded here.</p>
            </div>
        @endif
    </section>
</div>
