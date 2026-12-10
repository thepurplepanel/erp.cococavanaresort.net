<?php

use App\Enums\PaymentMethodType;
use App\Models\Branch;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Payment method')] class extends Component
{
    public ?int $paymentMethodId = null;

    public string $name = '';

    public string $type = 'cash';

    public bool $isActive = true;

    public function mount(?int $paymentMethod = null): void
    {
        $user = $this->authorizedUser();

        if ($paymentMethod === null) {
            return;
        }

        $method = $this->currentBranch($user)->paymentMethods()->findOrFail($paymentMethod);
        $this->paymentMethodId = $method->id;
        $this->name = $method->name;
        $this->type = $method->type->value;
        $this->isActive = $method->is_active;
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $paymentMethod = $this->paymentMethodId === null
            ? null
            : $branch->paymentMethods()->findOrFail($this->paymentMethodId);
        $nameRule = Rule::unique('payment_methods', 'name')->where('branch_id', $branch->getKey());

        if ($paymentMethod !== null) {
            $nameRule->ignore($paymentMethod->getKey());
        }

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255', $nameRule],
            'type' => ['required', Rule::enum(PaymentMethodType::class)],
            'isActive' => ['required', 'boolean'],
        ]);
        $attributes = [
            'name' => $validated['name'],
            'type' => $validated['type'],
            'is_active' => $validated['isActive'],
        ];

        if ($paymentMethod === null) {
            $branch->paymentMethods()->create($attributes);
        } else {
            $paymentMethod->update($attributes);
        }

        session()->flash('status', $paymentMethod === null ? 'Payment method created.' : 'Payment method updated.');
        $this->redirect(route('billing.payment-methods'));
    }

    private function authorizedUser(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('billing.manage'), 403);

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
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 4 · BILLING</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $paymentMethodId ? 'Edit payment method' : 'Add payment method' }}</h2>
        <p class="text-sm leading-6 text-muted">Methods already used by payments cannot be deleted; deactivate them instead.</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="grid gap-4 sm:grid-cols-2">
            <label class="flex flex-col gap-2 text-sm font-medium text-ink sm:col-span-2" for="payment-method-name">
                Name
                <input id="payment-method-name" class="phase1-input" type="text" maxlength="255" wire:model="name" required>
                @error('name') <span class="text-danger">{{ $message }}</span> @enderror
            </label>
            <label class="flex flex-col gap-2 text-sm font-medium text-ink" for="payment-method-type">
                Type
                <select id="payment-method-type" class="phase1-input" wire:model="type" required>
                    @foreach (PaymentMethodType::cases() as $methodType)
                        <option value="{{ $methodType->value }}">{{ str_replace('_', ' ', ucfirst($methodType->value)) }}</option>
                    @endforeach
                </select>
                @error('type') <span class="text-danger">{{ $message }}</span> @enderror
            </label>
            <label class="flex items-center gap-2 self-end text-sm text-ink">
                <input type="checkbox" wire:model="isActive">
                Active
            </label>
            @error('isActive') <p class="text-sm text-danger sm:col-span-2">{{ $message }}</p> @enderror
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $paymentMethodId ? 'Save method' : 'Add method' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('billing.payment-methods') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>
