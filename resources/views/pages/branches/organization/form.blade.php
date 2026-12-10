<?php

use App\Models\Branch;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public string $organizationName = '';

    public string $legalName = '';

    public string $taxId = '';

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('organizations.manage'), 403);

        $organization = $this->currentBranch($user)->organization;

        abort_unless($organization !== null, 404);

        $this->organizationName = $organization->name;
        $this->legalName = $organization->legal_name ?? '';
        $this->taxId = $organization->tax_id ?? '';
    }

    public function save(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('organizations.manage'), 403);

        $validated = $this->validate([
            'organizationName' => ['required', 'string', 'max:255'],
            'legalName' => ['nullable', 'string', 'max:255'],
            'taxId' => ['nullable', 'string', 'max:100'],
        ]);
        $organization = $this->currentBranch($user)->organization;

        abort_unless($organization !== null, 404);

        $organization->update([
            'name' => $validated['organizationName'],
            'legal_name' => $validated['legalName'] ?: null,
            'tax_id' => $validated['taxId'] ?: null,
        ]);

        session()->flash('status', 'Organization details saved.');
        $this->redirect(route('branches'));
    }

    private function currentBranch(User $user): Branch
    {
        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }
};
?>

<div class="mx-auto flex w-full max-w-3xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 1 · ORGANIZATION</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">Edit organization profile</h2>
        <p class="text-sm leading-6 text-muted">Update the shared identity for the branches in this resort group.</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="flex flex-col gap-4">
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="organization-name">Organization name</label>
                <input id="organization-name" class="phase1-input" type="text" wire:model="organizationName" required>
                @error('organizationName') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="legal-name">Legal name</label>
                <input id="legal-name" class="phase1-input" type="text" wire:model="legalName">
                @error('legalName') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="tax-id">Tax ID</label>
                <input id="tax-id" class="phase1-input" type="text" wire:model="taxId">
                @error('taxId') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-wrap gap-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">Save organization</button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('branches') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>
