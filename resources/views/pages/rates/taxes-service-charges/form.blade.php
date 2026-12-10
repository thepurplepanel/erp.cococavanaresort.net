<?php

use App\Models\Branch;
use App\Models\TaxRule;
use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public ?int $taxRuleId = null;

    public string $taxName = '';

    public string $taxKind = 'tax';

    public int $taxRateBps = 1200;

    public string $taxAppliesTo = 'room';

    public bool $taxIsInclusive = false;

    public bool $taxIsActive = true;

    public function mount(?TaxRule $taxRule = null): void
    {
        $user = $this->authorizedUser();

        if ($taxRule === null) {
            return;
        }

        $taxRule = $this->currentBranch($user)->taxRules()->whereKey($taxRule->getKey())->firstOrFail();
        $this->taxRuleId = $taxRule->id;
        $this->taxName = $taxRule->name;
        $this->taxKind = $taxRule->kind;
        $this->taxRateBps = $taxRule->rate_bps;
        $this->taxAppliesTo = $taxRule->applies_to;
        $this->taxIsInclusive = $taxRule->is_inclusive;
        $this->taxIsActive = $taxRule->is_active;
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $taxRule = $this->taxRuleId === null
            ? null
            : $branch->taxRules()->whereKey($this->taxRuleId)->firstOrFail();
        $nameRule = Rule::unique('tax_rules', 'name')->where('branch_id', $branch->id);

        if ($taxRule !== null) {
            $nameRule->ignore($taxRule->id);
        }

        $validated = $this->validate([
            'taxName' => ['required', 'string', 'max:255', $nameRule],
            'taxKind' => ['required', Rule::in(['tax', 'service'])],
            'taxRateBps' => ['required', 'integer', 'min:0', 'max:10000'],
            'taxAppliesTo' => ['required', Rule::in(['room', 'outlet', 'all'])],
            'taxIsInclusive' => ['required', 'boolean'],
            'taxIsActive' => ['required', 'boolean'],
        ]);
        $attributes = [
            'name' => $validated['taxName'],
            'kind' => $validated['taxKind'],
            'rate_bps' => $validated['taxRateBps'],
            'applies_to' => $validated['taxAppliesTo'],
            'is_inclusive' => $validated['taxIsInclusive'],
            'is_active' => $validated['taxIsActive'],
        ];

        if ($taxRule === null) {
            $branch->taxRules()->create($attributes);
        } else {
            $taxRule->update($attributes);
        }

        session()->flash('status', $taxRule === null ? 'Tax or service rule created.' : 'Tax or service rule updated.');
        $this->redirect(route('rates.taxes-service-charges'));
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
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $taxRuleId ? 'Edit tax or service charge' : 'Add tax or service charge' }}</h2>
        <p class="text-sm leading-6 text-muted">Rates use basis points: 1200 equals 12.00%.</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="flex flex-col gap-2 sm:col-span-2">
                <label class="phase1-label" for="tax-name">Rule name</label>
                <input id="tax-name" class="phase1-input" type="text" wire:model="taxName" required>
                @error('taxName') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="tax-kind">Kind</label>
                <select id="tax-kind" class="phase1-input" wire:model="taxKind">
                    <option value="tax">Tax</option>
                    <option value="service">Service charge</option>
                </select>
                @error('taxKind') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="tax-rate-bps">Rate (basis points)</label>
                <input id="tax-rate-bps" class="phase1-input" type="number" min="0" max="10000" wire:model="taxRateBps" required>
                @error('taxRateBps') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2 sm:col-span-2">
                <label class="phase1-label" for="tax-applies-to">Applies to</label>
                <select id="tax-applies-to" class="phase1-input" wire:model="taxAppliesTo">
                    <option value="room">Rooms</option>
                    <option value="outlet">Outlets</option>
                    <option value="all">All</option>
                </select>
                @error('taxAppliesTo') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <label class="flex items-center gap-2 text-sm text-ink sm:col-span-2">
                <input type="checkbox" wire:model="taxIsInclusive">
                Tax is inclusive
            </label>
            <label class="flex items-center gap-2 text-sm text-ink sm:col-span-2">
                <input type="checkbox" wire:model="taxIsActive">
                Active
            </label>
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $taxRuleId ? 'Save rule' : 'Add rule' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('rates.taxes-service-charges') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>
