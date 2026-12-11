<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\AccountingOperations;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Accounting account')] class extends Component
{
    #[Locked]
    public ?int $accountId = null;
    #[Locked]
    public string $existingCode = '';
    public string $code = '';
    public string $name = '';
    public string $type = 'expense';
    public string $financialKind = '';

    public function boot(): void
    {
        $this->context();
    }

    public function mount(?int $account = null): void
    {
        if ($account === null) {
            return;
        }

        [, $branch] = $this->context();
        $record = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $account)->first();
        abort_if($record === null, 404);
        $this->accountId = (int) $record->id;
        $this->existingCode = $record->code;
        $this->name = $record->name;
    }

    public function save(): void
    {
        [$user, $branch] = $this->context();
        $operations = app(AccountingOperations::class);

        if ($this->accountId === null) {
            $operations->createAccount($branch, $user, trim($this->code), trim($this->name), $this->type, $this->financialKind ?: null);
            session()->flash('status', 'Account created.');
        } else {
            abort_unless(DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $this->accountId)->exists(), 404);
            $operations->renameAccount($branch, $user, $this->accountId, trim($this->name));
            session()->flash('status', 'Account renamed.');
        }

        $this->redirect(route('accounting'));
    }

    public function updatedType(): void
    {
        $this->reset('financialKind');
    }

    /** @return array{User, Branch} */
    private function context(): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('accounting.view') && $user->can('accounting.manage'), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $branch->is_active && $user->branches()->whereKey($branch->id)->exists(), 403);

        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-3xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $accountId === null ? 'Add account' : 'Edit account' }}</h2>
        <p class="text-sm text-muted">{{ $accountId === null ? 'Create an account for this branch.' : 'Only the account name can be changed; its code and classification remain unchanged.' }}</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="grid gap-4 sm:grid-cols-2">
            @if ($accountId === null)
                <label class="flex flex-col gap-2 text-sm font-medium text-ink">
                    Code
                    <input class="phase1-input" wire:model="code" required maxlength="32">
                    @error('code') <span class="text-danger">{{ $message }}</span> @enderror
                </label>
            @else
                <p class="text-sm text-ink">Code: {{ $existingCode }}</p>
            @endif
            <label class="flex flex-col gap-2 text-sm font-medium text-ink">
                Account name
                <input class="phase1-input" wire:model="name" required maxlength="255">
                @error('name') <span class="text-danger">{{ $message }}</span> @enderror
            </label>
            @if ($accountId === null)
                <label class="flex flex-col gap-2 text-sm font-medium text-ink">
                    Type
                    <select class="phase1-input" wire:model.live="type"><option value="asset">Asset</option><option value="liability">Liability</option><option value="equity">Equity</option><option value="income">Income</option><option value="expense">Expense</option></select>
                    @error('type') <span class="text-danger">{{ $message }}</span> @enderror
                </label>
                @if ($type === 'asset')
                    <label class="flex flex-col gap-2 text-sm font-medium text-ink">
                        Financial kind
                        <select class="phase1-input" wire:model="financialKind"><option value="">Not a financial account</option><option value="cash">Cash</option><option value="bank">Bank</option><option value="wallet">Wallet</option><option value="clearing">Card / gateway clearing</option></select>
                        @error('financialKind') <span class="text-danger">{{ $message }}</span> @enderror
                    </label>
                @endif
            @endif
            @error('account') <p role="alert" class="text-sm text-danger sm:col-span-2">{{ $message }}</p> @enderror
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">{{ $accountId === null ? 'Add account' : 'Save account' }}</button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('accounting') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>