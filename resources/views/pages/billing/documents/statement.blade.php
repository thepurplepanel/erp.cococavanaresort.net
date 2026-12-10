@extends('layouts.document')

@section('title', 'Folio statement')
@section('back-url', route('billing.folios.show', $folio->getKey()))
@section('back-label', 'Back to folio')

@section('document')
    @php
        $guest = $folio->guest ?? $folio->reservation?->guest;
        $company = $folio->company;
    @endphp

    <div class="mb-7 flex flex-wrap items-start justify-between gap-4">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">FOLIO STATEMENT</p>
            <h1 class="text-3xl font-semibold tracking-tight text-ink">{{ $folio->folio_no }}</h1>
            <p class="text-sm text-muted">{{ $folio->status->value }} folio · {{ now($branch->timezone)->format('j M Y') }}</p>
        </div>
        <div class="text-right text-sm">
            <p class="text-muted">Account</p>
            <p class="font-semibold text-ink">{{ $company?->name ?? ($guest ? $guest->first_name.' '.$guest->last_name : 'Guest account') }}</p>
            @if ($folio->reservation)
                <p class="mt-1 text-muted">Reservation {{ $folio->reservation->code }}</p>
            @endif
        </div>
    </div>

    <section class="mb-7">
        <h2 class="mb-3 text-lg font-semibold text-ink">Charges</h2>
        <div class="overflow-hidden rounded-xl border border-border">
            <table class="document-table text-sm">
                <thead>
                    <tr>
                        <th>Description</th>
                        <th>Date</th>
                        <th class="text-right">Base</th>
                        <th class="text-right">Tax</th>
                        <th class="text-right">Service</th>
                        <th class="text-right">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($items as $item)
                        <tr>
                            <td class="font-medium text-ink">{{ $item->description }}</td>
                            <td class="whitespace-nowrap text-muted">{{ $item->posted_on->format('j M Y') }}</td>
                            <td class="whitespace-nowrap text-right text-ink">{{ $folio->currency }} {{ number_format($item->amount / 100, 2) }}</td>
                            <td class="whitespace-nowrap text-right text-muted">{{ $folio->currency }} {{ number_format($item->tax_amount / 100, 2) }}</td>
                            <td class="whitespace-nowrap text-right text-muted">{{ $folio->currency }} {{ number_format($item->service_amount / 100, 2) }}</td>
                            <td class="whitespace-nowrap text-right font-semibold text-ink">{{ $folio->currency }} {{ number_format(($item->amount + $item->tax_amount + $item->service_amount) / 100, 2) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td class="py-8 text-center text-muted" colspan="6">No active charges are posted to this folio.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="mb-7">
        <h2 class="mb-3 text-lg font-semibold text-ink">Payments and refunds</h2>
        <div class="overflow-hidden rounded-xl border border-border">
            <table class="document-table text-sm">
                <thead>
                    <tr>
                        <th>Type</th>
                        <th>Date</th>
                        <th>Method / reference</th>
                        <th class="text-right">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($payments as $payment)
                        <tr>
                            <td class="font-medium capitalize text-ink">{{ $payment->type->value }}</td>
                            <td class="whitespace-nowrap text-muted">{{ ($payment->paid_at ?? $payment->created_at)->timezone($branch->timezone)->format('j M Y, g:i A') }}</td>
                            <td class="text-ink">
                                {{ $payment->paymentMethod?->name ?? 'Payment method' }}
                                @if ($payment->reference)
                                    <span class="block text-xs text-muted">{{ $payment->reference }}</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap text-right font-medium text-ink">{{ $folio->currency }} {{ number_format($payment->amount / 100, 2) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td class="py-8 text-center text-muted" colspan="4">No completed transactions are recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="document-keep-together ml-auto flex w-full max-w-sm flex-col gap-3 rounded-2xl border border-border p-5">
        <div class="flex justify-between gap-4 text-sm">
            <span class="text-muted">Charges</span>
            <span class="font-medium text-ink">{{ $folio->currency }} {{ number_format($chargeTotal / 100, 2) }}</span>
        </div>
        <div class="flex justify-between gap-4 text-sm">
            <span class="text-muted">Payments / deposits</span>
            <span class="font-medium text-ink">- {{ $folio->currency }} {{ number_format($receivedAmount / 100, 2) }}</span>
        </div>
        <div class="flex justify-between gap-4 text-sm">
            <span class="text-muted">Refunds</span>
            <span class="font-medium text-ink">{{ $folio->currency }} {{ number_format($refundedAmount / 100, 2) }}</span>
        </div>
        <div class="document-total flex justify-between gap-4 rounded-xl px-4 py-3">
            <span class="font-semibold text-ink">{{ $balanceDue < 0 ? 'Credit balance' : 'Balance due' }}</span>
            <span class="font-bold text-ink">{{ $folio->currency }} {{ number_format(abs($balanceDue) / 100, 2) }}</span>
        </div>
    </section>
@endsection
