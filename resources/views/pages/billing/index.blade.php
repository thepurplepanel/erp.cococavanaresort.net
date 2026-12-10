<?php

use App\Enums\FolioStatus;
use App\Models\Branch;
use App\Models\Folio;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Billing')] class extends Component
{
    public string $search = '';

    public string $statusFilter = '';

    /**
     * @var array<int, array{
     *     id: int,
     *     folio_no: string,
     *     reservation: ?string,
     *     guest: ?string,
     *     company: ?string,
     *     status: string,
     *     currency: string,
     *     balance: int,
     *     invoice_no: ?string
     * }>
     */
    public array $folios = [];

    public function mount(): void
    {
        $this->loadFolios();
    }

    public function updatedSearch(): void
    {
        $this->loadFolios();
    }

    public function updatedStatusFilter(): void
    {
        $this->loadFolios();
    }

    private function loadFolios(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('billing.view'), 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        $search = trim($this->search);
        $status = FolioStatus::tryFrom($this->statusFilter);

        $this->folios = $branch->folios()
            ->with([
                'reservation:id,guest_id,code',
                'reservation.guest:id,first_name,last_name',
                'guest:id,first_name,last_name',
                'company:id,name',
                'invoices:id,folio_id,invoice_no,status,total',
            ])
            ->withSum(['items as item_amount_total' => fn ($query) => $query->whereNull('voided_at')], 'amount')
            ->withSum(['items as item_tax_total' => fn ($query) => $query->whereNull('voided_at')], 'tax_amount')
            ->withSum(['items as item_service_total' => fn ($query) => $query->whereNull('voided_at')], 'service_amount')
            ->withSum([
                'payments as payment_total' => fn ($query) => $query
                    ->where('status', 'completed')
                    ->whereIn('type', ['payment', 'deposit']),
            ], 'amount')
            ->withSum([
                'payments as refund_total' => fn ($query) => $query
                    ->where('status', 'completed')
                    ->where('type', 'refund'),
            ], 'amount')
            ->when($status !== null, fn ($query) => $query->where('status', $status->value))
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('folio_no', 'like', "%{$search}%")
                        ->orWhereHas('reservation', function ($query) use ($search): void {
                            $query->where('code', 'like', "%{$search}%");
                        })
                        ->orWhereHas('guest', function ($query) use ($search): void {
                            $query->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%");
                        });
                });
            })
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (Folio $folio): array => [
                'id' => $folio->id,
                'folio_no' => $folio->folio_no,
                'reservation' => $folio->reservation?->code,
                'guest' => $folio->guest === null
                    ? null
                    : trim($folio->guest->first_name.' '.$folio->guest->last_name),
                'company' => $folio->company?->name,
                'status' => $folio->status->value,
                'currency' => $folio->currency,
                'balance' => (int) $folio->item_amount_total
                    + (int) $folio->item_tax_total
                    + (int) $folio->item_service_total
                    - (int) $folio->payment_total
                    + (int) $folio->refund_total,
                'invoice_no' => $folio->invoices->first()?->invoice_no,
            ])
            ->all();
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 4 · BILLING</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Folios and invoices</h2>
            <p class="text-sm leading-6 text-muted">Review branch folios, balances, payments, and checkout invoices.</p>
        </div>
        @can('billing.manage')
            <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('billing.payment-methods') }}">Payment methods</a>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="folios-list-title">
        <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <h3 id="folios-list-title" class="text-lg font-semibold text-ink">Branch folios</h3>
                <p class="text-sm text-muted">The first 100 matching folios are shown. Balances are displayed in each folio’s branch currency.</p>
            </div>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="sr-only" for="folio-search">Search folios</label>
                <input id="folio-search" class="phase1-input" type="search" wire:model.live.debounce.250ms="search" placeholder="Search folio, reservation, or guest">
                <label class="sr-only" for="folio-status">Filter by status</label>
                <select id="folio-status" class="phase1-input" wire:model.live="statusFilter">
                    <option value="">All statuses</option>
                    @foreach (FolioStatus::cases() as $status)
                        <option value="{{ $status->value }}">{{ ucfirst($status->value) }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="flex flex-col gap-3">
            @forelse ($folios as $folio)
                <article wire:key="folio-{{ $folio['id'] }}" class="flex flex-col gap-4 rounded-xl border border-border bg-app p-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex min-w-0 flex-col gap-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h4 class="font-mono font-semibold text-ink">{{ $folio['folio_no'] }}</h4>
                            <span class="rounded-full bg-brand-soft px-2.5 py-1 text-xs font-medium capitalize text-brand">{{ $folio['status'] }}</span>
                        </div>
                        <p class="text-sm font-medium text-ink">{{ $folio['guest'] ?? 'Guest folio' }}{{ $folio['company'] ? ' · '.$folio['company'] : '' }}</p>
                        <p class="text-sm text-muted">
                            {{ $folio['reservation'] ? 'Reservation '.$folio['reservation'].' · ' : '' }}
                            Balance {{ $folio['currency'] }} {{ number_format($folio['balance'] / 100, 2) }}
                            @if ($folio['invoice_no'])
                                · Invoice {{ $folio['invoice_no'] }}
                            @endif
                        </p>
                    </div>
                    <a class="phase1-button phase1-button-secondary w-fit shrink-0" href="{{ route('billing.folios.show', $folio['id']) }}">View folio</a>
                </article>
            @empty
                <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                    <p class="font-medium text-ink">No folios found</p>
                    <p class="mt-1 text-sm text-muted">A folio is opened automatically when a reservation is confirmed.</p>
                </div>
            @endforelse
        </div>
    </section>
</div>
