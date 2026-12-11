<?php

use App\Enums\ReservationStatus;
use App\Models\Branch;
use App\Models\Reservation;
use App\Models\User;
use App\Services\FolioService;
use App\Services\ReservationBookingService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Reservations')] class extends Component
{
    public string $search = '';

    public string $statusFilter = '';

    /**
     * @var array<int, array{
     *     id: int,
     *     code: string,
     *     guest: string,
     *     company: ?string,
     *     rooms: string,
     *     check_in: string,
     *     check_out: string,
     *     status: string,
     *     total_amount: int,
     *     paid_amount: int,
     *     balance_due: int,
     *     deposit_required: int,
     *     deposit_remaining: int,
     *     currency: string,
     *     folio_id: ?int
     * }>
     */
    public array $reservations = [];

    public function mount(): void
    {
        $this->loadReservations();
    }

    public function updatedSearch(): void
    {
        $this->loadReservations();
    }

    public function updatedStatusFilter(): void
    {
        $this->loadReservations();
    }

    public function updateReservationStatus(int $reservationId, string $action): void
    {
        $user = $this->authorizedUser('reservations.manage');
        $branch = $this->currentBranch($user);
        $validated = validator(
            ['action' => $action],
            ['action' => ['required', Rule::in(['confirm', 'check_in', 'check_out', 'cancel', 'no_show'])]],
        )->validate();
        $reservation = $branch->reservations()->whereKey($reservationId)->firstOrFail();
        $service = app(ReservationBookingService::class);

        try {
            match ($validated['action']) {
                'confirm' => $service->confirm($branch, $reservation),
                'check_in' => $service->checkIn($branch, $reservation),
                'check_out' => $service->checkOut($branch, $reservation),
                'cancel' => $service->cancel($branch, $reservation),
                'no_show' => $service->markNoShow($branch, $reservation),
            };
        } catch (ValidationException $exception) {
            $this->addError('action', collect($exception->errors())->flatten()->first());

            return;
        }

        $this->loadReservations();
        session()->flash('status', 'Reservation status updated.');
    }

    public function prepareReservationPayment(int $reservationId): void
    {
        $user = $this->authorizedUser('billing.manage');
        $branch = $this->currentBranch($user);
        $reservation = $branch->reservations()->findOrFail($reservationId);

        abort_unless(in_array($reservation->status, [ReservationStatus::Pending, ReservationStatus::Confirmed], true), 404);

        app(FolioService::class)->openForReservation($branch, $reservation);
        $this->loadReservations();
        session()->flash('status', 'Payment folio is ready.');
    }

    private function loadReservations(): void
    {
        $user = $this->authorizedUser('reservations.view');
        $branch = $this->currentBranch($user);
        $search = trim($this->search);

        $query = $branch->reservations()
            ->with([
                'guest:id,first_name,last_name',
                'company:id,name',
                'rooms.room:id,name,number',
                'folios' => function ($query): void {
                    $query->select('id', 'reservation_id')
                        ->withSum([
                            'payments as received_amount' => fn ($query) => $query
                                ->where('status', 'completed')
                                ->whereIn('type', ['payment', 'deposit']),
                        ], 'amount')
                        ->withSum([
                            'payments as refunded_amount' => fn ($query) => $query
                                ->where('status', 'completed')
                                ->where('type', 'refund'),
                        ], 'amount');
                },
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('code', 'like', "%{$search}%")
                        ->orWhereHas('guest', function ($query) use ($search): void {
                            $query->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%");
                        });
                });
            })
            ->when(ReservationStatus::tryFrom($this->statusFilter) !== null, function ($query): void {
                $query->where('status', $this->statusFilter);
            })
            ->latest('check_in')
            ->limit(100);

        $this->reservations = $query->get()
            ->map(function (Reservation $reservation) use ($branch): array {
                $folio = $reservation->folios->first();
                $paidAmount = (int) ($folio?->received_amount ?? 0) - (int) ($folio?->refunded_amount ?? 0);

                return [
                'id' => $reservation->id,
                'code' => $reservation->code,
                'guest' => trim($reservation->guest->first_name.' '.$reservation->guest->last_name),
                'company' => $reservation->company?->name,
                'rooms' => $reservation->rooms
                    ->map(fn ($room): string => $room->room?->number ?? $room->room?->name ?? 'Room')
                    ->implode(', '),
                'check_in' => $reservation->check_in->toDateString(),
                'check_out' => $reservation->check_out->toDateString(),
                'status' => $reservation->status->value,
                'total_amount' => $reservation->total_amount,
                'paid_amount' => $paidAmount,
                'balance_due' => $reservation->total_amount - $paidAmount,
                'deposit_required' => $reservation->deposit_required,
                'deposit_remaining' => max(0, $reservation->deposit_required - $paidAmount),
                'currency' => $branch->currency,
                'folio_id' => $folio?->id,
                ];
            })
            ->all();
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
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Reservations</h2>
            <p class="text-sm leading-6 text-muted">Manage bookings, guest stays, and front-desk status changes for this branch.</p>
        </div>
        @can('reservations.manage')
            <div class="flex flex-wrap gap-2">
                <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('reservations.quotations') }}">Quotations</a>
                <a class="phase1-button phase1-button-primary w-fit" href="{{ route('reservations.create') }}">New reservation</a>
            </div>
        @endcan
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif
    @error('action')
        <div role="alert" class="rounded-xl border border-danger/20 bg-danger/10 px-4 py-3 text-sm font-medium text-danger">{{ $message }}</div>
    @enderror

    <section class="phase1-card flex flex-col gap-4" aria-labelledby="reservation-list-title">
        <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <h3 id="reservation-list-title" class="text-lg font-semibold text-ink">Booking list</h3>
                <p class="text-sm text-muted">The first 100 matching reservations are shown.</p>
            </div>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="sr-only" for="reservation-search">Search reservations</label>
                <input id="reservation-search" class="phase1-input" type="search" wire:model.live.debounce.250ms="search" placeholder="Search code or guest">
                <label class="sr-only" for="reservation-status">Filter by status</label>
                <select id="reservation-status" class="phase1-input" wire:model.live="statusFilter">
                    <option value="">All statuses</option>
                    @foreach (ReservationStatus::cases() as $status)
                        <option value="{{ $status->value }}">{{ str_replace('_', ' ', ucfirst($status->value)) }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="flex flex-col gap-3">
            @forelse ($reservations as $reservation)
                <article wire:key="reservation-{{ $reservation['id'] }}" class="flex items-start gap-3 rounded-xl border border-border bg-app p-4">
                    <div class="flex min-w-0 flex-1 flex-col gap-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h4 class="break-words font-mono font-semibold text-ink">{{ $reservation['code'] }}</h4>
                            <span class="rounded-full bg-brand-soft px-2.5 py-1 text-xs font-medium capitalize text-brand">{{ str_replace('_', ' ', $reservation['status']) }}</span>
                        </div>
                        <p class="text-sm font-medium text-ink">{{ $reservation['guest'] }}{{ $reservation['company'] ? ' · '.$reservation['company'] : '' }}</p>
                        <p class="text-sm text-muted">
                            {{ $reservation['rooms'] ?: 'No room' }}
                            · {{ $reservation['check_in'] }} to {{ $reservation['check_out'] }}
                        </p>
                        <p class="text-sm text-muted">
                            Total {{ $reservation['currency'] }} {{ number_format($reservation['total_amount'] / 100, 2) }}
                            · Received {{ $reservation['currency'] }} {{ number_format($reservation['paid_amount'] / 100, 2) }}
                            @if ($reservation['balance_due'] > 0)
                                · Balance due {{ $reservation['currency'] }} {{ number_format($reservation['balance_due'] / 100, 2) }}
                            @elseif ($reservation['balance_due'] < 0)
                                · Credit {{ $reservation['currency'] }} {{ number_format(abs($reservation['balance_due']) / 100, 2) }}
                            @else
                                · Settled
                            @endif
                        </p>
                        @if ($reservation['status'] === 'pending' && $reservation['deposit_required'] > 0)
                            <p class="text-sm font-medium text-amber-700">
                                Down payment required before confirmation: {{ $reservation['currency'] }} {{ number_format($reservation['deposit_required'] / 100, 2) }}
                                · Remaining {{ $reservation['currency'] }} {{ number_format($reservation['deposit_remaining'] / 100, 2) }}
                            </p>
                        @endif
                    </div>
                    @php
                        $hasActions = (
                            auth()->user()->can('reservations.manage')
                            && in_array($reservation['status'], ['pending', 'confirmed', 'checked_in'], true)
                        ) || (
                            auth()->user()->can('reservations.view')
                            && in_array($reservation['status'], ['confirmed', 'checked_in', 'checked_out'], true)
                        ) || (
                            auth()->user()->can('billing.manage')
                            && $reservation['folio_id'] === null
                            && in_array($reservation['status'], ['pending', 'confirmed'], true)
                        ) || (
                            auth()->user()->can('billing.view')
                            && $reservation['folio_id'] !== null
                        );
                    @endphp
                    @if ($hasActions)
                        <details
                            class="header-popover relative shrink-0"
                            x-data
                            x-on:click.outside="$el.removeAttribute('open')"
                            x-on:keydown.escape.stop="$el.removeAttribute('open'); $refs.actionTrigger.focus()"
                        >
                            <summary
                                x-ref="actionTrigger"
                                class="grid size-10 cursor-pointer place-items-center rounded-xl border border-border bg-surface text-ink transition hover:bg-app focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                                aria-label="Actions for reservation {{ $reservation['code'] }}"
                                title="Reservation actions"
                            >
                                <svg class="size-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                    <circle cx="12" cy="5" r="1.5"></circle>
                                    <circle cx="12" cy="12" r="1.5"></circle>
                                    <circle cx="12" cy="19" r="1.5"></circle>
                                </svg>
                            </summary>
                            <div
                                class="header-popover-menu absolute right-0 top-[calc(100%+0.5rem)] z-50 w-80 max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border border-border bg-surface py-1 text-ink shadow-lg"
                                x-on:click="if ($event.target.closest('a, button:not(:disabled)')) { $el.closest('details').removeAttribute('open'); $refs.actionTrigger.focus() }"
                            >
                            @can('reservations.manage')
                                @if (in_array($reservation['status'], ['pending', 'confirmed'], true))
                                    <a class="px-4 py-3 text-left text-sm hover:bg-app" href="{{ route('reservations.edit', $reservation['id']) }}">Edit</a>
                                @endif
                                @if ($reservation['status'] === 'pending')
                                    <button
                                        class="w-full px-4 py-3 text-left text-sm hover:bg-app disabled:opacity-60"
                                        type="button"
                                        wire:click="updateReservationStatus({{ $reservation['id'] }}, 'confirm')"
                                        @disabled($reservation['deposit_remaining'] > 0)
                                    >Confirm</button>
                                    <button class="w-full px-4 py-3 text-left text-sm hover:bg-app" type="button" wire:click="updateReservationStatus({{ $reservation['id'] }}, 'cancel')">Cancel</button>
                                    <button class="w-full px-4 py-3 text-left text-sm hover:bg-app" type="button" wire:click="updateReservationStatus({{ $reservation['id'] }}, 'no_show')">No-show</button>
                                @elseif ($reservation['status'] === 'confirmed')
                                    <button class="w-full px-4 py-3 text-left text-sm hover:bg-app" type="button" wire:click="updateReservationStatus({{ $reservation['id'] }}, 'check_in')">Check in</button>
                                    <button class="w-full px-4 py-3 text-left text-sm hover:bg-app" type="button" wire:click="updateReservationStatus({{ $reservation['id'] }}, 'cancel')">Cancel</button>
                                    <button class="w-full px-4 py-3 text-left text-sm hover:bg-app" type="button" wire:click="updateReservationStatus({{ $reservation['id'] }}, 'no_show')">No-show</button>
                                @elseif ($reservation['status'] === 'checked_in')
                                    <button class="w-full px-4 py-3 text-left text-sm hover:bg-app" type="button" wire:click="updateReservationStatus({{ $reservation['id'] }}, 'check_out')">Check out</button>
                                @endif
                            @endcan
                            @can('reservations.view')
                                @if (in_array($reservation['status'], ['confirmed', 'checked_in', 'checked_out'], true))
                                    <a class="px-4 py-3 text-left text-sm hover:bg-app" href="{{ route('reservations.confirmation', $reservation['id']) }}">Print confirmation</a>
                                    <a class="px-4 py-3 text-left text-sm hover:bg-app" href="{{ route('reservations.registration', $reservation['id']) }}">Print registration form</a>
                                @endif
                            @endcan
                            @can('billing.manage')
                                @if ($reservation['folio_id'] === null && in_array($reservation['status'], ['pending', 'confirmed'], true))
                                    <button
                                        class="w-full px-4 py-3 text-left text-sm hover:bg-app disabled:opacity-60"
                                        type="button"
                                        wire:click="prepareReservationPayment({{ $reservation['id'] }})"
                                        wire:loading.attr="disabled"
                                    >Prepare payment</button>
                                @endif
                            @endcan
                            @can('billing.view')
                                @if ($reservation['folio_id'] !== null)
                                    <a class="px-4 py-3 text-left text-sm hover:bg-app" href="{{ route('billing.folios.show', $reservation['folio_id']) }}">Payments / folio</a>
                                @endif
                            @endcan
                            </div>
                        </details>
                    @endif
                </article>
            @empty
                <div class="rounded-xl border border-dashed border-border px-4 py-10 text-center">
                    <p class="font-medium text-ink">No reservations found</p>
                    <p class="mt-1 text-sm text-muted">Create a reservation to begin managing availability.</p>
                </div>
            @endforelse
        </div>
    </section>
</div>
