<?php

use App\Models\Branch;
use App\Models\Setting;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public string $branchName = '';

    /**
     * @var array<int, array{id: int, key: string, value: string}>
     */
    public array $settings = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('settings.view'), 403);

        $this->loadSettings($user);
    }

    public function deleteSetting(int $settingId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('settings.manage'), 403);

        $this->currentBranch($user)->settings()->whereKey($settingId)->firstOrFail()->delete();
        $this->loadSettings($user);
        session()->flash('status', 'Branch setting removed.');
    }

    private function loadSettings(User $user): void
    {
        $branch = $this->currentBranch($user);
        $this->branchName = $branch->name;
        $this->settings = $branch->settings()
            ->orderBy('key')
            ->get()
            ->map(fn (Setting $setting): array => [
                'id' => $setting->id,
                'key' => $setting->key,
                'value' => json_encode($setting->value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ])
            ->all();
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
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · BRANCH CONFIGURATION</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Branch settings</h2>
            <p class="text-sm leading-6 text-muted">Operational preferences for {{ $branchName }}. Each setting belongs only to the active branch.</p>
        </div>
        @can('settings.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('settings.create') }}">Add setting</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="flex flex-col gap-4" aria-labelledby="settings-list-title">
        <div class="flex items-end justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="settings-list-title" class="text-lg font-semibold text-ink">Saved settings</h3>
                <p class="text-sm text-muted">Each entry stores a structured JSON value for this branch.</p>
            </div>
            <span class="rounded-full border border-border bg-surface px-3 py-1 text-xs font-medium text-muted">{{ count($settings) }} settings</span>
        </div>

        @forelse ($settings as $setting)
            <article wire:key="setting-{{ $setting['id'] }}" class="phase1-card flex flex-col gap-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h4 class="font-mono text-sm font-semibold text-ink">{{ $setting['key'] }}</h4>
                    <div class="flex flex-wrap gap-2">
                        @can('settings.manage')
                            <a class="phase1-button phase1-button-secondary" href="{{ route('settings.edit', $setting['id']) }}">Edit value</a>
                            <button class="rounded-lg px-3 py-2 text-sm font-medium text-danger transition hover:bg-danger/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-danger" type="button" wire:click="deleteSetting({{ $setting['id'] }})" wire:confirm="Remove the {{ $setting['key'] }} setting from {{ $branchName }}?" wire:loading.attr="disabled" wire:target="deleteSetting">
                                Remove
                            </button>
                        @endcan
                    </div>
                </div>
                <pre class="overflow-x-auto rounded-xl bg-app p-4 text-xs leading-5 text-ink"><code>{{ $setting['value'] }}</code></pre>
            </article>
        @empty
            <div class="phase1-card py-10 text-center">
                <p class="font-semibold text-ink">No settings yet</p>
                <p class="mt-1 text-sm text-muted">Add branch-specific preferences as your workspace is configured.</p>
            </div>
        @endforelse
    </section>
</div>
