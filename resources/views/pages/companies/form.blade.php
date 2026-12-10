<?php

use App\Enums\CompanyType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Services\MoneyAmount;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Company profile')] class extends Component
{
    public ?int $companyId = null;

    public string $name = '';

    public string $type = 'corporate';

    public string $taxId = '';

    public string $contactName = '';

    public string $email = '';

    public string $phone = '';

    public string $creditLimit = '0.00';

    public string $currency = 'PHP';

    public function mount(?Company $company = null): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $this->currency = $branch->currency;

        if ($company === null) {
            return;
        }

        $company = $branch->organization->companies()->whereKey($company->getKey())->firstOrFail();
        $this->companyId = $company->id;
        $this->name = $company->name;
        $this->type = $company->type->value;
        $this->taxId = $company->tax_id ?? '';
        $this->contactName = $company->contact_name ?? '';
        $this->email = $company->email ?? '';
        $this->phone = $company->phone ?? '';
        $this->creditLimit = MoneyAmount::fromMinorUnits($company->credit_limit);
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(CompanyType::class)],
            'taxId' => ['nullable', 'string', 'max:100'],
            'contactName' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'creditLimit' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
        ]);

        $attributes = [
            'name' => $validated['name'],
            'type' => $validated['type'],
            'tax_id' => $validated['taxId'] ?: null,
            'contact_name' => $validated['contactName'] ?: null,
            'email' => $validated['email'] ?: null,
            'phone' => $validated['phone'] ?: null,
            'credit_limit' => MoneyAmount::toMinorUnits($validated['creditLimit']),
        ];

        if ($this->companyId === null) {
            $branch->organization->companies()->create($attributes);
            session()->flash('status', 'Company added.');
        } else {
            $company = $branch->organization->companies()->whereKey($this->companyId)->firstOrFail();
            $company->update($attributes);
            session()->flash('status', 'Company updated.');
        }

        $this->redirect(route('companies'));
    }

    private function authorizedUser(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('companies.manage'), 403);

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

<div class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 3 · COMPANIES</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $companyId === null ? 'Add company' : 'Edit company' }}</h2>
        <p class="text-sm leading-6 text-muted">Company records are shared across branches in this organization.</p>
    </section>

    <form class="phase1-card flex flex-col gap-5" wire:submit="save">
        <div class="grid gap-4 sm:grid-cols-2">
            <div class="flex flex-col gap-2 sm:col-span-2">
                <label for="company-name" class="text-sm font-medium text-ink">Company name</label>
                <input id="company-name" class="phase1-input" type="text" wire:model="name" required>
                @error('name') <p class="text-sm text-danger">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label for="company-type" class="text-sm font-medium text-ink">Account type</label>
                <select id="company-type" class="phase1-input" wire:model="type" required>
                    <option value="corporate">Corporate</option>
                    <option value="agent">Travel agent</option>
                </select>
                @error('type') <p class="text-sm text-danger">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label for="company-tax-id" class="text-sm font-medium text-ink">Tax ID</label>
                <input id="company-tax-id" class="phase1-input" type="text" wire:model="taxId">
            </div>
            <div class="flex flex-col gap-2">
                <label for="company-contact" class="text-sm font-medium text-ink">Contact name</label>
                <input id="company-contact" class="phase1-input" type="text" wire:model="contactName">
            </div>
            <div class="flex flex-col gap-2">
                <label for="company-email" class="text-sm font-medium text-ink">Email</label>
                <input id="company-email" class="phase1-input" type="email" wire:model="email" autocomplete="email">
                @error('email') <p class="text-sm text-danger">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label for="company-phone" class="text-sm font-medium text-ink">Phone</label>
                <input id="company-phone" class="phase1-input" type="tel" wire:model="phone" autocomplete="tel">
            </div>
            <div class="flex flex-col gap-2">
                <label for="company-credit-limit" class="text-sm font-medium text-ink">Credit limit ({{ $currency }})</label>
                <input id="company-credit-limit" class="phase1-input" type="number" min="0" step="0.01" wire:model="creditLimit" required>
                @error('creditLimit') <p class="text-sm text-danger">{{ $message }}</p> @enderror
            </div>
        </div>
        <div class="flex flex-wrap justify-end gap-3 border-t border-border pt-4">
            <a class="phase1-button phase1-button-secondary" href="{{ route('companies') }}">Cancel</a>
            <button class="phase1-button phase1-button-primary" type="submit">Save company</button>
        </div>
    </form>
</div>
