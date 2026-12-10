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
    public ?int $settingId = null;

    public string $branchName = '';

    public string $key = '';

    public string $value = "{}";

    public function mount(?Setting $setting = null): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('settings.view') && $user->can('settings.manage'), 403);

        $branch = $this->currentBranch($user);
        $this->branchName = $branch->name;

        if ($setting instanceof Setting) {
            $setting = $branch->settings()->whereKey($setting->id)->firstOrFail();
            $this->settingId = $setting->id;
            $this->key = $setting->key;
            $this->value = json_encode($setting->value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
    }

    public function save(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('settings.manage'), 403);

        $branch = $this->currentBranch($user);

        if ($this->settingId === null) {
            $validated = $this->validate([
                'key' => [
                    'required',
                    'string',
                    'max:255',
                    'regex:/^[a-z0-9._-]+$/',
                    Rule::unique('settings', 'key')->where('branch_id', $branch->id),
                ],
                'value' => ['required', 'json'],
            ]);
            $branch->settings()->create([
                'key' => $validated['key'],
                'value' => $this->decodeObject($validated['value']),
            ]);

            session()->flash('status', 'Branch setting created.');
        } else {
            $validated = $this->validate([
                'value' => ['required', 'json'],
            ]);
            $setting = $branch->settings()->whereKey($this->settingId)->firstOrFail();
            $setting->update(['value' => $this->decodeObject($validated['value'])]);

            session()->flash('status', 'Branch setting saved.');
        }

        $this->redirect(route('settings'));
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
    private function decodeObject(string $value): array
    {
        $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                'value' => 'Enter a JSON object or array.',
            ]);
        }

        return $decoded;
    }
};
?>

<div class="mx-auto flex w-full max-w-3xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · BRANCH CONFIGURATION</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $settingId ? 'Edit branch setting' : 'Add branch setting' }}</h2>
        <p class="text-sm leading-6 text-muted">This setting belongs only to {{ $branchName }}.</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="flex flex-col gap-4">
            @if ($settingId)
                <div class="flex flex-col gap-2">
                    <span class="phase1-label">Key</span>
                    <code class="rounded-xl bg-app px-3 py-2 text-sm text-ink">{{ $key }}</code>
                </div>
            @else
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="setting-key">Key</label>
                    <input id="setting-key" class="phase1-input" type="text" wire:model="key" placeholder="check_in.time" required>
                    <p class="text-xs text-muted">Use lowercase letters, numbers, dots, underscores, or hyphens.</p>
                    @error('key') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
            @endif
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="setting-value">JSON value</label>
                <textarea id="setting-value" class="phase1-input min-h-48 font-mono text-xs" wire:model="value" spellcheck="false" required></textarea>
                @error('value') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-wrap gap-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">Save setting</button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('settings') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>
