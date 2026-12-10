<?php

use App\Models\Branch;
use App\Models\PaymentMethod;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Payment methods')] class extends Component
{
    /**
     * @var array<int, array{id: int, name: string, type: string, is_active: bool}>
     */
    public array $paymentMethods = [];

    public function mount(): void
    {
        $this->loadPaymentMethods();
    }

    public function toggleActive(int $paymentMethodId): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $paymentMethod = $branch->paymentMethods()->findOrFail($paymentMethodId);
        $paymentMethod->update(['is_active' => ! $paymentMethod->is_active]);

        $this->loadPaymentMethods();
        session()->flash('status', $paymentMethod->is_active ? 'Payment method activated.' : 'Payment method deactivated.');
    }

    private function loadPaymentMethods(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);

        $this->paymentMethods = $branch->paymentMethods()
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'type', 'is_active'])
            ->map(fn (PaymentMethod $paymentMethod): array => [
                'id' => $paymentMethod->id,
                'name' => $paymentMethod->name,
                'type' => $paymentMethod->type->value,
                'is_active' => $paymentMethod->is_active,
            ])
            ->all();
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

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 4 · BILLING</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Payment methods</h2>
            <p class="text-sm leading-6 text-muted">Configure the collection methods available for this branch.</p>
        </div>
        <a class="phase1-button phase1-button-primary w-fit" href="{{ route('billing.payment-methods.create') }}">Add payment method</a>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="payment-methods-title">
        <h3 id="payment-methods-title" class="text-lg font-semibold text-ink">Configured methods</h3>
        @forelse ($paymentMethods as $paymentMethod)
            <article wire:key="payment-method-{{ $paymentMethod['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="font-medium text-ink">{{ $paymentMethod['name'] }}</p>
                    <p class="text-sm capitalize text-muted">{{ str_replace('_', ' ', $paymentMethod['type']) }} · {{ $paymentMethod['is_active'] ? 'Active' : 'Inactive' }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('billing.payment-methods.edit', $paymentMethod['id']) }}">Edit</a>
                    <button class="phase1-button phase1-button-secondary w-fit" type="button" wire:click="toggleActive({{ $paymentMethod['id'] }})">
                        {{ $paymentMethod['is_active'] ? 'Deactivate' : 'Activate' }}
                    </button>
                </div>
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                <p class="font-medium text-ink">No payment methods configured</p>
                <p class="mt-1 text-sm text-muted">Add a method before recording folio payments.</p>
            </div>
        @endforelse
    </section>
</div>
