<?php

use App\Models\Branch;
use App\Models\CancellationPolicy;
use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public ?int $policyId = null;

    public string $policyName = '';

    public int $freeCancelDays = 1;

    public string $penaltyType = 'none';

    public int $penaltyValue = 0;

    public int $noShowPenalty = 0;

    public function mount(?CancellationPolicy $cancellationPolicy = null): void
    {
        $user = $this->authorizedUser();

        if ($cancellationPolicy === null) {
            return;
        }

        $policy = $this->currentBranch($user)->cancellationPolicies()
            ->whereKey($cancellationPolicy->getKey())
            ->firstOrFail();
        $this->policyId = $policy->id;
        $this->policyName = $policy->name;
        $this->freeCancelDays = $policy->free_cancel_days;
        $this->penaltyType = $policy->penalty_type;
        $this->penaltyValue = $policy->penalty_value;
        $this->noShowPenalty = $policy->no_show_penalty;
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $policy = $this->policyId === null
            ? null
            : $branch->cancellationPolicies()->whereKey($this->policyId)->firstOrFail();

        $validated = $this->validate([
            'policyName' => ['required', 'string', 'max:255'],
            'freeCancelDays' => ['required', 'integer', 'min:0', 'max:65535'],
            'penaltyType' => ['required', Rule::in(['none', 'nights', 'percent', 'fixed'])],
            'penaltyValue' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'noShowPenalty' => ['required', 'integer', 'min:0', 'max:999999999999'],
        ]);

        if ($validated['penaltyType'] === 'percent' && $validated['penaltyValue'] > 100) {
            $this->addError('penaltyValue', 'Percentage penalties cannot exceed 100.');

            return;
        }

        $attributes = [
            'name' => $validated['policyName'],
            'free_cancel_days' => $validated['freeCancelDays'],
            'penalty_type' => $validated['penaltyType'],
            'penalty_value' => $validated['penaltyValue'],
            'no_show_penalty' => $validated['noShowPenalty'],
        ];

        if ($policy === null) {
            $branch->cancellationPolicies()->create($attributes);
        } else {
            $policy->update($attributes);
        }

        session()->flash('status', $policy === null ? 'Cancellation policy created.' : 'Cancellation policy updated.');
        $this->redirect(route('rates.cancellation-policies'));
    }

    private function authorizedUser(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rates.manage'), 403);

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

<div class="mx-auto flex w-full max-w-3xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $policyId ? 'Edit cancellation policy' : 'Add cancellation policy' }}</h2>
        <p class="text-sm leading-6 text-muted">Define the cancellation window and penalties used by rate plans.</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="flex flex-col gap-2 sm:col-span-2">
                <label class="phase1-label" for="policy-name">Policy name</label>
                <input id="policy-name" class="phase1-input" type="text" wire:model="policyName" required>
                @error('policyName') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="free-cancel-days">Free cancellation days</label>
                <input id="free-cancel-days" class="phase1-input" type="number" min="0" wire:model="freeCancelDays" required>
                @error('freeCancelDays') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="penalty-type">Penalty type</label>
                <select id="penalty-type" class="phase1-input" wire:model="penaltyType">
                    <option value="none">None</option>
                    <option value="nights">Number of nights</option>
                    <option value="percent">Percent</option>
                    <option value="fixed">Fixed minor units</option>
                </select>
                @error('penaltyType') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="penalty-value">Penalty value</label>
                <input id="penalty-value" class="phase1-input" type="number" min="0" wire:model="penaltyValue" required>
                @error('penaltyValue') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="no-show-penalty">No-show penalty (minor units)</label>
                <input id="no-show-penalty" class="phase1-input" type="number" min="0" wire:model="noShowPenalty" required>
                @error('noShowPenalty') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $policyId ? 'Save policy' : 'Add policy' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('rates.cancellation-policies') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>
