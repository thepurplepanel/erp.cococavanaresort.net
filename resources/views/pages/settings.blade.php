<?php

use App\Models\Branch;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public string $branchName = '';

    public string $newKey = '';

    public string $newValue = "{}";

    /**
     * @var array<int, array{id: int, key: string, value: string}>
     */
    public array $settings = [];

    /**
     * @var array<int, string>
     */
    public array $settingValues = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('settings.view'), 403);

        $this->loadSettings($user);
    }

    public function createSetting(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('settings.manage'), 403);

        $branch = $this->currentBranch($user);
        $validated = $this->validate([
            'newKey' => [
                'required',
                'string',
                'max:255',
                'regex:/^[a-z0-9._-]+$/',
                Rule::unique('settings', 'key')->where('branch_id', $branch->id),
            ],
            'newValue' => ['required', 'json'],
        ]);
        $value = $this->decodeObject($validated['newValue'], 'newValue');

        $branch->settings()->create([
            'key' => $validated['newKey'],
            'value' => $value,
        ]);

        $this->reset(['newKey']);
        $this->newValue = "{}";
        $this->loadSettings($user);
        session()->flash('status', 'Branch setting created.');
    }

    public function saveSetting(int $settingId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('settings.manage'), 403);

        $validated = $this->validate([
            "settingValues.{$settingId}" => ['required', 'json'],
        ]);
        $value = $this->decodeObject($validated['settingValues'][$settingId], "settingValues.{$settingId}");
        $setting = $this->currentBranch($user)->settings()->whereKey($settingId)->firstOrFail();
        $setting->update(['value' => $value]);

        $this->loadSettings($user);
        session()->flash('status', 'Branch setting saved.');
    }

    public function deleteSetting(int $settingId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('settings.manage'), 403);

        $setting = $this->currentBranch($user)->settings()->whereKey($settingId)->firstOrFail();
        $setting->delete();

        $this->loadSettings($user);
        session()->flash('status', 'Branch setting removed.');
    }

    private function loadSettings(User $user): void
    {
        $branch = $this->currentBranch($user);
        $this->branchName = $branch->name;
        $settings = $branch->settings()->orderBy('key')->get();
        $this->settings = $settings->map(fn (Setting $setting): array => [
            'id' => $setting->id,
            'key' => $setting->key,
            'value' => json_encode($setting->value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ])->all();
        $this->settingValues = $settings->mapWithKeys(fn (Setting $setting): array => [
            $setting->id => json_encode($setting->value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ])->all();
    }

    private function currentBranch(User $user): Branch
    {
        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }

    /**
     * @return array<mixed>
     */
    private function decodeObject(string $value, string $errorKey): array
    {
        $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                $errorKey => 'Enter a JSON object or array.',
            ]);
        }

        return $decoded;
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · BRANCH CONFIGURATION</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">Branch settings</h2>
        <p class="text-sm leading-6 text-muted">Operational preferences for {{ $branchName }}. Each setting belongs only to the active branch.</p>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    @can('settings.manage')
        <section class="phase1-card flex flex-col gap-5" aria-labelledby="create-setting-title">
            <div class="flex flex-col gap-1">
                <h3 id="create-setting-title" class="text-lg font-semibold text-ink">Add a setting</h3>
                <p class="text-sm text-muted">Store structured values as JSON. Use lowercase letters, numbers, dots, underscores, or hyphens in keys.</p>
            </div>
            <form wire:submit="createSetting" class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(12rem,1fr)_2fr_auto] lg:items-end">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="setting-key">Key</label>
                    <input id="setting-key" class="phase1-input" type="text" wire:model="newKey" placeholder="check_in.time" required>
                    @error('newKey') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="setting-value">JSON value</label>
                    <textarea id="setting-value" class="phase1-input min-h-24 font-mono text-xs" wire:model="newValue" spellcheck="false" required></textarea>
                    @error('newValue') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <button class="phase1-button phase1-button-primary" type="submit">Add setting</button>
            </form>
        </section>
    @endcan

    <section class="flex flex-col gap-4" aria-labelledby="settings-list-title">
        <div class="flex items-end justify-between gap-4">
            <div class="flex flex-col gap-1">
                <h3 id="settings-list-title" class="text-lg font-semibold text-ink">Saved settings</h3>
                <p class="text-sm text-muted">Changes are recorded in the branch audit history.</p>
            </div>
            <span class="rounded-full border border-border bg-surface px-3 py-1 text-xs font-medium text-muted">{{ count($settings) }} settings</span>
        </div>

        @forelse ($settings as $setting)
            <article wire:key="setting-{{ $setting['id'] }}" class="phase1-card flex flex-col gap-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h4 class="font-mono text-sm font-semibold text-ink">{{ $setting['key'] }}</h4>
                    @can('settings.manage')
                        <button class="rounded-lg px-3 py-2 text-sm font-medium text-danger transition hover:bg-danger/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-danger" type="button" wire:click="deleteSetting({{ $setting['id'] }})" wire:confirm="Remove the {{ $setting['key'] }} setting from {{ $branchName }}?">
                            Remove
                        </button>
                    @endcan
                </div>
                @can('settings.manage')
                    <form wire:submit="saveSetting({{ $setting['id'] }})" class="flex flex-col gap-3">
                        <textarea aria-label="JSON value for {{ $setting['key'] }}" class="phase1-input min-h-28 font-mono text-xs" wire:model="settingValues.{{ $setting['id'] }}" spellcheck="false"></textarea>
                        @if ($errors->has('settingValues.'.$setting['id']))
                            <p class="phase1-error">{{ $errors->first('settingValues.'.$setting['id']) }}</p>
                        @endif
                        <button class="phase1-button phase1-button-secondary w-fit" type="submit">Save value</button>
                    </form>
                @else
                    <pre class="overflow-x-auto rounded-xl bg-app p-4 text-xs leading-5 text-ink"><code>{{ $setting['value'] }}</code></pre>
                @endcan
            </article>
        @empty
            <div class="phase1-card py-10 text-center">
                <p class="font-semibold text-ink">No settings yet</p>
                <p class="mt-1 text-sm text-muted">Add branch-specific preferences as your workspace is configured.</p>
            </div>
        @endforelse
    </section>
</div>
