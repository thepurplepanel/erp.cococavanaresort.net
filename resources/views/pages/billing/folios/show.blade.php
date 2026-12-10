<?php

use App\Enums\FolioItemType;
use App\Enums\FolioStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\ReservationStatus;
use App\Models\Branch;
use App\Models\FolioItem;
use App\Models\Payment;
use App\Models\User;
use App\Services\FolioService;
use App\Services\InvoiceService;
use App\Services\MoneyAmount;
use App\Services\PaymentService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Folio details')] class extends Component
{
    public int $folioId = 0;

    public string $paymentMethodId = '';

    public string $amount = '';

    public string $paymentType = 'payment';

    public string $reference = '';

    public string $voidReason = '';

    /**
     * @var array{
     *     id: int,
     *     folio_no: string,
     *     status: string,
     *     currency: string,
     *     guest: ?string,
     *     company: ?string,
     *     reservation: ?string,
     *     reservation_status: ?string,
     *     balance: int,
     *     reservation_balance: ?int,
     *     deposit_required: ?int
     * }
     */
    public array $folioData = [];

    /**
     * @var array<int, array{id: int, name: string, type: string}>
     */
    public array $paymentMethods = [];

    /**
     * @var array<int, array{
     *     id: int,
     *     type: string,
     *     description: string,
     *     amount: int,
     *     tax_amount: int,
     *     service_amount: int,
     *     posted_on: string,
     *     voided_at: ?string
     * }>
     */
    public array $items = [];

    /**
     * @var array<int, array{
     *     id: int,
     *     method: string,
     *     type: string,
     *     status: string,
     *     amount: int,
     *     paid_at: ?string,
     *     void_reason: ?string
     * }>
     */
    public array $payments = [];

    /**
     * @var array{id: int, invoice_no: string, total: int, status: string, issued_at: ?string}|null
     */
    public ?array $invoice = null;

    public function mount(int $folio): void
    {
        $this->folioId = $folio;
        $this->loadFolio();
    }

    public function recordPayment(): void
    {
        $user = $this->authorizedUser('billing.manage');
        $branch = $this->currentBranch($user);
        $folio = $branch->folios()->findOrFail($this->folioId);

        $validated = $this->validate([
            'paymentMethodId' => [
                'required',
                'integer',
                Rule::exists('payment_methods', 'id')
                    ->where('branch_id', $branch->getKey())
                    ->where('is_active', true),
            ],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'paymentType' => ['required', Rule::enum(PaymentType::class)],
            'reference' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            app(PaymentService::class)->record(
                $branch,
                $folio,
                (int) $validated['paymentMethodId'],
                MoneyAmount::toMinorUnits($validated['amount']),
                PaymentType::from($validated['paymentType']),
                $validated['reference'] ?: null,
                $user,
            );
        } catch (ValidationException $exception) {
            $this->addError('paymentType', collect($exception->errors())->flatten()->first());

            return;
        }

        $this->amount = '';
        $this->reference = '';
        $this->loadFolio();
        session()->flash('status', 'Payment recorded.');
    }

    public function voidPayment(int $paymentId): void
    {
        $user = $this->authorizedUser('billing.manage');
        $branch = $this->currentBranch($user);
        $payment = $branch->payments()
            ->where('folio_id', $this->folioId)
            ->findOrFail($paymentId);
        $validated = $this->validate([
            'voidReason' => ['required', 'string', 'max:255'],
        ]);

        try {
            app(PaymentService::class)->void($branch, $payment, $validated['voidReason'], $user);
        } catch (ValidationException $exception) {
            $this->addError('voidReason', collect($exception->errors())->flatten()->first());

            return;
        }

        $this->voidReason = '';
        $this->loadFolio();
        session()->flash('status', 'Payment voided with an audit reason.');
    }

    public function voidItem(int $itemId): void
    {
        $user = $this->authorizedUser('billing.manage');
        $branch = $this->currentBranch($user);
        $item = $branch->folioItems()
            ->where('folio_id', $this->folioId)
            ->findOrFail($itemId);
        $validated = $this->validate([
            'voidReason' => ['required', 'string', 'max:255'],
        ]);

        try {
            app(FolioService::class)->voidItem($branch, $item, $validated['voidReason'], $user);
        } catch (ValidationException $exception) {
            $this->addError('voidReason', collect($exception->errors())->flatten()->first());

            return;
        }

        $this->voidReason = '';
        $this->loadFolio();
        session()->flash('status', 'Folio item voided with an audit reason.');
    }

    public function reverseItem(int $itemId): void
    {
        $user = $this->authorizedUser('billing.manage');
        $branch = $this->currentBranch($user);
        $item = $branch->folioItems()
            ->where('folio_id', $this->folioId)
            ->findOrFail($itemId);

        try {
            app(FolioService::class)->reverseItem($branch, $item);
        } catch (ValidationException $exception) {
            $this->addError('voidReason', collect($exception->errors())->flatten()->first());

            return;
        }

        $this->loadFolio();
        session()->flash('status', 'Reversal posted.');
    }

    public function issueCheckoutInvoice(): void
    {
        $user = $this->authorizedUser('billing.manage');
        $branch = $this->currentBranch($user);
        $folio = $branch->folios()
            ->with('reservation')
            ->findOrFail($this->folioId);

        if ($folio->reservation?->status !== ReservationStatus::CheckedOut) {
            $this->addError('invoice', 'An invoice can only be issued after checkout.');

            return;
        }

        try {
            $folioService = app(FolioService::class);
            $preparedFolio = $folioService->prepareForCheckOut($branch, $folio->reservation);
            $closedFolio = $folioService->close($branch, $preparedFolio);
            app(InvoiceService::class)->issue($branch, $closedFolio);
        } catch (ValidationException $exception) {
            $this->addError('invoice', collect($exception->errors())->flatten()->first());

            return;
        }

        $this->loadFolio();
        session()->flash('status', 'Checkout invoice issued.');
    }

    private function loadFolio(): void
    {
        $user = $this->authorizedUser('billing.view');
        $branch = $this->currentBranch($user);
        $folio = $branch->folios()
            ->with([
                'reservation:id,guest_id,company_id,code,status,total_amount,deposit_required',
                'reservation.guest:id,first_name,last_name',
                'guest:id,first_name,last_name',
                'company:id,name',
                'items' => fn ($query) => $query->orderBy('posted_on')->orderBy('id'),
                'payments.paymentMethod:id,name,type',
                'invoices.items',
            ])
            ->findOrFail($this->folioId);

        $this->paymentMethods = $branch->paymentMethods()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'type'])
            ->map(fn ($method): array => [
                'id' => $method->id,
                'name' => $method->name,
                'type' => $method->type->value,
            ])
            ->all();

        if ($this->paymentMethodId === '' && $this->paymentMethods !== []) {
            $this->paymentMethodId = (string) $this->paymentMethods[0]['id'];
        }

        $chargeTotal = (int) $folio->items->whereNull('voided_at')->sum(
            fn (FolioItem $item): int => $item->amount + $item->tax_amount + $item->service_amount,
        );
        $paymentsReceived = (int) $folio->payments
            ->filter(fn (Payment $payment): bool => $payment->status === PaymentStatus::Completed
                && in_array($payment->type, [PaymentType::Payment, PaymentType::Deposit], true))
            ->sum('amount');
        $refunds = (int) $folio->payments
            ->filter(fn (Payment $payment): bool => $payment->status === PaymentStatus::Completed
                && $payment->type === PaymentType::Refund)
            ->sum('amount');

        $this->folioData = [
            'id' => $folio->id,
            'folio_no' => $folio->folio_no,
            'status' => $folio->status->value,
            'currency' => $folio->currency,
            'guest' => $folio->guest === null
                ? null
                : trim($folio->guest->first_name.' '.$folio->guest->last_name),
            'company' => $folio->company?->name,
            'reservation' => $folio->reservation?->code,
            'reservation_status' => $folio->reservation?->status?->value,
            'balance' => $chargeTotal - $paymentsReceived + $refunds,
            'reservation_balance' => in_array(
                $folio->reservation?->status,
                [ReservationStatus::Pending, ReservationStatus::Confirmed],
                true,
            )
                ? (int) $folio->reservation->total_amount - $paymentsReceived + $refunds
                : null,
            'deposit_required' => $folio->reservation?->deposit_required,
        ];
        $this->items = $folio->items
            ->map(fn (FolioItem $item): array => [
                'id' => $item->id,
                'type' => $item->type->value,
                'description' => $item->description,
                'amount' => $item->amount,
                'tax_amount' => $item->tax_amount,
                'service_amount' => $item->service_amount,
                'posted_on' => $item->posted_on->toDateString(),
                'voided_at' => $item->voided_at?->toDateTimeString(),
            ])
            ->all();
        $this->payments = $folio->payments
            ->sortByDesc('created_at')
            ->map(fn (Payment $payment): array => [
                'id' => $payment->id,
                'method' => $payment->paymentMethod?->name ?? 'Payment method',
                'type' => $payment->type->value,
                'status' => $payment->status->value,
                'amount' => $payment->amount,
                'paid_at' => $payment->paid_at?->toDateTimeString(),
                'void_reason' => $payment->void_reason,
            ])
            ->values()
            ->all();

        $invoice = $folio->invoices->first();
        $this->invoice = $invoice === null
            ? null
            : [
                'id' => $invoice->id,
                'invoice_no' => $invoice->invoice_no,
                'total' => $invoice->total,
                'status' => $invoice->status->value,
                'issued_at' => $invoice->issued_at?->toDateTimeString(),
            ];
    }

    private function authorizedUser(string $permission): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can($permission), 403);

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
    <section class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 4 · BILLING</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $folioData['folio_no'] }}</h2>
            <p class="text-sm leading-6 text-muted">
                {{ $folioData['guest'] ?? 'Guest folio' }}{{ $folioData['company'] ? ' · '.$folioData['company'] : '' }}
                @if ($folioData['reservation'])
                    · Reservation {{ $folioData['reservation'] }}
                @endif
            </p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('billing.folios.statement', $folioData['id']) }}">Print statement</a>
            <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('billing') }}">Back to folios</a>
        </div>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif
    @error('paymentType')
        <div role="alert" class="rounded-xl border border-danger/20 bg-danger/10 px-4 py-3 text-sm font-medium text-danger">{{ $message }}</div>
    @enderror
    @error('voidReason')
        <div role="alert" class="rounded-xl border border-danger/20 bg-danger/10 px-4 py-3 text-sm font-medium text-danger">{{ $message }}</div>
    @enderror
    @error('invoice')
        <div role="alert" class="rounded-xl border border-danger/20 bg-danger/10 px-4 py-3 text-sm font-medium text-danger">{{ $message }}</div>
    @enderror

    <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <article class="phase1-card">
            <p class="text-sm text-muted">Folio status</p>
            <p class="mt-2 text-lg font-semibold capitalize text-ink">{{ $folioData['status'] }}</p>
        </article>
        <article class="phase1-card">
            <p class="text-sm text-muted">Folio ledger balance</p>
            <p class="mt-2 text-lg font-semibold text-ink">{{ $folioData['currency'] }} {{ number_format($folioData['balance'] / 100, 2) }}</p>
            <p class="mt-1 text-xs text-muted">Posted charges less payments and refunds.</p>
        </article>
        @if ($folioData['reservation_balance'] !== null)
            <article class="phase1-card">
                <p class="text-sm text-muted">{{ $folioData['reservation_balance'] < 0 ? 'Reservation credit' : 'Reservation balance due' }}</p>
                <p class="mt-2 text-lg font-semibold text-ink">{{ $folioData['currency'] }} {{ number_format(abs($folioData['reservation_balance']) / 100, 2) }}</p>
                @if ($folioData['reservation_status'] === 'pending' && $folioData['deposit_required'] > 0)
                    <p class="mt-1 text-xs text-muted">Down payment before confirmation: {{ $folioData['currency'] }} {{ number_format($folioData['deposit_required'] / 100, 2) }}</p>
                @endif
            </article>
        @endif
        <article class="phase1-card">
            <p class="text-sm text-muted">Checkout invoice</p>
            @if ($invoice)
                <p class="mt-2 font-semibold text-ink">{{ $invoice['invoice_no'] }}</p>
                <p class="text-sm text-muted">{{ $folioData['currency'] }} {{ number_format($invoice['total'] / 100, 2) }} · {{ $invoice['status'] }}</p>
                <a class="phase1-button phase1-button-secondary mt-2" href="{{ route('billing.invoices.show', $invoice['id']) }}">Print invoice</a>
            @elseif ($folioData['reservation_status'] === 'checked_out')
                @can('billing.manage')
                    <button class="phase1-button phase1-button-secondary mt-2" type="button" wire:click="issueCheckoutInvoice">Retry checkout invoice</button>
                @else
                    <p class="mt-2 text-sm text-muted">Invoice is not available yet.</p>
                @endcan
            @else
                <p class="mt-2 text-sm text-muted">Issued automatically at checkout.</p>
            @endif
        </article>
    </section>

    @can('billing.manage')
        <section class="phase1-card flex flex-col gap-4" aria-labelledby="record-payment-title">
            <div>
                <h3 id="record-payment-title" class="text-lg font-semibold text-ink">Record payment or refund</h3>
                <p class="text-sm text-muted">Enter positive amounts in {{ $folioData['currency'] }}. Refunds cannot exceed completed payments and deposits.</p>
            </div>
            @if ($paymentMethods === [])
                <p class="text-sm text-muted">Add an active payment method before recording a payment.</p>
                <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('billing.payment-methods.create') }}">Add payment method</a>
            @else
                <form class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" wire:submit="recordPayment">
                    <label class="flex flex-col gap-2 text-sm font-medium text-ink">
                        Payment method
                        <select class="phase1-input" wire:model="paymentMethodId" required>
                            @foreach ($paymentMethods as $method)
                                <option value="{{ $method['id'] }}">{{ $method['name'] }} · {{ str_replace('_', ' ', $method['type']) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="flex flex-col gap-2 text-sm font-medium text-ink">
                        Type
                        <select class="phase1-input" wire:model="paymentType" required>
                            @foreach (PaymentType::cases() as $type)
                                <option value="{{ $type->value }}">{{ ucfirst($type->value) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="flex flex-col gap-2 text-sm font-medium text-ink">
                        Amount ({{ $folioData['currency'] }})
                        <input class="phase1-input" type="number" min="0.01" step="0.01" wire:model="amount" required>
                    </label>
                    <label class="flex flex-col gap-2 text-sm font-medium text-ink">
                        Reference (optional)
                        <input class="phase1-input" type="text" maxlength="255" wire:model="reference">
                    </label>
                    <div class="sm:col-span-2 lg:col-span-4">
                        <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled">Record transaction</button>
                    </div>
                </form>
            @endif
        </section>
    @endcan

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="folio-items-title">
        <div>
            <h3 id="folio-items-title" class="text-lg font-semibold text-ink">Folio items</h3>
            <p class="text-sm text-muted">Voided entries remain visible for audit history. Reversals post offsetting entries instead of deleting charges.</p>
        </div>
        @forelse ($items as $item)
            <article wire:key="folio-item-{{ $item['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="font-medium text-ink">{{ $item['description'] }}</p>
                        <span class="rounded-full bg-brand-soft px-2 py-1 text-xs capitalize text-brand">{{ $item['type'] }}</span>
                        @if ($item['voided_at'])
                            <span class="rounded-full bg-danger/10 px-2 py-1 text-xs text-danger">Voided</span>
                        @endif
                    </div>
                    <p class="mt-1 text-sm text-muted">
                        {{ $item['posted_on'] }} · {{ $folioData['currency'] }} {{ number_format(($item['amount'] + $item['tax_amount'] + $item['service_amount']) / 100, 2) }}
                        ({{ number_format($item['amount'] / 100, 2) }} base, {{ number_format($item['tax_amount'] / 100, 2) }} tax, {{ number_format($item['service_amount'] / 100, 2) }} service)
                    </p>
                </div>
                @can('billing.manage')
                    @if ($folioData['status'] === 'open' && ! $item['voided_at'] && $item['type'] !== FolioItemType::Reversal->value)
                        <div class="flex flex-wrap gap-2">
                            <button class="phase1-button phase1-button-secondary" type="button" wire:click="reverseItem({{ $item['id'] }})">Post reversal</button>
                            <button class="phase1-button phase1-button-secondary" type="button" wire:click="voidItem({{ $item['id'] }})">Void item</button>
                        </div>
                    @endif
                @endcan
            </article>
        @empty
            <p class="text-sm text-muted">No charges have been posted to this folio.</p>
        @endforelse
    </section>

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="folio-payments-title">
        <div>
            <h3 id="folio-payments-title" class="text-lg font-semibold text-ink">Payments</h3>
            <p class="text-sm text-muted">Completed payments and refunds affect the displayed folio balance.</p>
        </div>
        @if ($items !== [] || $payments !== [])
            <label class="flex max-w-xl flex-col gap-2 text-sm font-medium text-ink">
                Audit reason for voiding
                <input class="phase1-input" type="text" maxlength="255" wire:model="voidReason" placeholder="Required when voiding a payment or item">
            </label>
        @endif
        @forelse ($payments as $payment)
            <article wire:key="payment-{{ $payment['id'] }}" class="flex flex-col gap-3 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="font-medium capitalize text-ink">{{ $payment['type'] }} · {{ $payment['method'] }}</p>
                    <p class="text-sm text-muted">
                        {{ $payment['paid_at'] ?? 'Not paid' }} · {{ $payment['status'] }} · {{ $folioData['currency'] }} {{ number_format($payment['amount'] / 100, 2) }}
                    </p>
                    @if ($payment['void_reason'])
                        <p class="text-sm text-danger">Void reason: {{ $payment['void_reason'] }}</p>
                    @endif
                </div>
                @can('billing.manage')
                    @if ($payment['status'] === 'completed')
                        <button class="phase1-button phase1-button-secondary w-fit" type="button" wire:click="voidPayment({{ $payment['id'] }})">Void payment</button>
                    @endif
                @endcan
                @can('billing.view')
                    @if ($payment['status'] === 'completed')
                        <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('billing.payments.receipt', $payment['id']) }}">Print receipt</a>
                    @endif
                @endcan
            </article>
        @empty
            <p class="text-sm text-muted">No payments have been recorded.</p>
        @endforelse
    </section>
</div>
