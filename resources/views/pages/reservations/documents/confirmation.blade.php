@extends('layouts.document')

@section('title', 'Booking confirmation')
@section('back-url', route('reservations'))
@section('back-label', 'Back to reservations')

@section('document')
    <div class="mb-7 flex flex-wrap items-start justify-between gap-4">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">RESERVATION CONFIRMATION</p>
            <h1 class="text-3xl font-semibold tracking-tight text-ink">{{ $reservation->guest->first_name }} {{ $reservation->guest->last_name }}</h1>
            <p class="font-mono text-lg font-semibold tracking-[0.08em] text-ink">{{ $reservation->code }}</p>
        </div>
        <span class="rounded-full bg-brand-soft px-3 py-1.5 text-sm font-semibold capitalize text-brand">
            {{ str_replace('_', ' ', $reservation->status->value) }}
        </span>
    </div>

    <section class="document-keep-together mb-7 rounded-2xl border border-border p-5">
        <h2 class="mb-4 text-lg font-semibold text-ink">Stay details</h2>
        <div class="grid gap-5 sm:grid-cols-2">
            <div class="flex flex-col gap-1">
                <p class="text-xs font-semibold tracking-wide text-muted">CHECK IN</p>
                <p class="text-lg font-semibold text-ink">{{ $reservation->check_in->format('j M Y') }}</p>
            </div>
            <div class="flex flex-col gap-1">
                <p class="text-xs font-semibold tracking-wide text-muted">CHECK OUT</p>
                <p class="text-lg font-semibold text-ink">{{ $reservation->check_out->format('j M Y') }}</p>
            </div>
            <div class="flex flex-col gap-1">
                <p class="text-xs font-semibold tracking-wide text-muted">GUESTS</p>
                <p class="font-medium text-ink">
                    {{ $reservation->adults }} {{ \Illuminate\Support\Str::plural('adult', $reservation->adults) }}
                    @if ($reservation->children > 0)
                        · {{ $reservation->children }} {{ \Illuminate\Support\Str::plural('child', $reservation->children) }}
                    @endif
                </p>
            </div>
            <div class="flex flex-col gap-1">
                <p class="text-xs font-semibold tracking-wide text-muted">BOOKED THROUGH</p>
                <p class="font-medium capitalize text-ink">{{ str_replace('_', ' ', $reservation->source->value) }}</p>
            </div>
        </div>
        @if ($reservation->guest->email || $reservation->guest->phone)
            <div class="mt-5 border-t border-border pt-4">
                <p class="mb-2 text-xs font-semibold tracking-wide text-muted">GUEST CONTACT</p>
                <div class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-ink">
                    @if ($reservation->guest->email)
                        <span>{{ $reservation->guest->email }}</span>
                    @endif
                    @if ($reservation->guest->phone)
                        <span>{{ $reservation->guest->phone }}</span>
                    @endif
                </div>
            </div>
        @endif
    </section>

    <section class="mb-7">
        <h2 class="mb-3 text-lg font-semibold text-ink">Accommodation</h2>
        <div class="overflow-hidden rounded-xl border border-border">
            <table class="document-table text-sm">
                <thead>
                    <tr>
                        <th>Room</th>
                        <th>Dates</th>
                        <th>Guests</th>
                        <th class="text-right">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($reservation->rooms as $reservationRoom)
                        <tr>
                            <td>
                                <p class="font-semibold text-ink">{{ $reservationRoom->room?->number ?: $reservationRoom->room?->name ?: 'Room' }}</p>
                                @if ($reservationRoom->ratePlan)
                                    <p class="mt-1 text-xs text-muted">{{ $reservationRoom->ratePlan->name }}</p>
                                @endif
                            </td>
                            <td class="whitespace-nowrap text-ink">
                                {{ $reservationRoom->check_in->format('j M Y') }}<br>
                                <span class="text-xs text-muted">to {{ $reservationRoom->check_out->format('j M Y') }}</span>
                            </td>
                            <td class="text-ink">
                                {{ $reservationRoom->adults }} adults
                                @if ($reservationRoom->children > 0)
                                    <br>{{ $reservationRoom->children }} children
                                @endif
                            </td>
                            <td class="whitespace-nowrap text-right font-medium text-ink">
                                {{ $branch->currency }} {{ number_format($reservationRoom->total_amount / 100, 2) }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($reservation->company)
            <p class="mt-3 text-sm text-muted">Company: <span class="font-medium text-ink">{{ $reservation->company->name }}</span></p>
        @endif
    </section>

    <section class="document-keep-together rounded-2xl border border-border p-5">
        <h2 class="mb-4 text-lg font-semibold text-ink">Payment summary</h2>
        <dl class="flex flex-col gap-3 text-sm">
            <div class="flex justify-between gap-4">
                <dt class="text-muted">Reservation total</dt>
                <dd class="font-medium text-ink">{{ $branch->currency }} {{ number_format($reservation->total_amount / 100, 2) }}</dd>
            </div>
            @if ($reservation->discount_amount > 0)
                <div class="flex justify-between gap-4">
                    <dt class="text-muted">Discount applied (included in total)</dt>
                    <dd class="font-medium text-ink">- {{ $branch->currency }} {{ number_format($reservation->discount_amount / 100, 2) }}</dd>
                </div>
            @endif
            @if ($reservation->deposit_required > 0)
                <div class="flex justify-between gap-4">
                    <dt class="text-muted">Required deposit</dt>
                    <dd class="font-medium text-ink">{{ $branch->currency }} {{ number_format($reservation->deposit_required / 100, 2) }}</dd>
                </div>
            @endif
            <div class="flex justify-between gap-4">
                <dt class="text-muted">Paid to date</dt>
                <dd class="font-medium text-ink">{{ $branch->currency }} {{ number_format($paidAmount / 100, 2) }}</dd>
            </div>
            <div class="document-total flex justify-between gap-4 rounded-xl px-4 py-3">
                <dt class="font-semibold text-ink">{{ $balanceDue < 0 ? 'Credit balance' : 'Balance due' }}</dt>
                <dd class="font-bold text-ink">{{ $branch->currency }} {{ number_format(abs($balanceDue) / 100, 2) }}</dd>
            </div>
        </dl>
        <p class="mt-4 text-xs leading-5 text-muted">
            Please contact the branch using the details above if you need to update your reservation or payment arrangements.
        </p>
    </section>
@endsection
