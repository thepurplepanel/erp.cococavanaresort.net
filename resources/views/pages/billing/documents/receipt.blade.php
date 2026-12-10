@extends('layouts.document')

@section('title', $payment->type->value === 'refund' ? 'Refund receipt' : 'Payment receipt')
@section('back-url', route('billing.folios.show', $payment->folio->getKey()))
@section('back-label', 'Back to folio')

@section('document')
    @php
        $folio = $payment->folio;
        $guest = $folio->guest ?? $folio->reservation?->guest;
        $company = $folio->company;
        $isRefund = $payment->type->value === 'refund';
    @endphp

    <div class="mb-8 flex flex-wrap items-start justify-between gap-4">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">{{ $isRefund ? 'REFUND ACKNOWLEDGEMENT' : 'PAYMENT ACKNOWLEDGEMENT' }}</p>
            <h1 class="text-3xl font-semibold tracking-tight text-ink">{{ $isRefund ? 'Refund receipt' : 'Payment receipt' }}</h1>
            <p class="font-mono text-sm text-muted">Transaction #{{ $payment->getKey() }}</p>
        </div>
        <p class="rounded-full bg-brand-soft px-3 py-1.5 text-sm font-semibold capitalize text-brand">{{ $payment->type->value }}</p>
    </div>

    <section class="document-keep-together mb-7 rounded-2xl border border-border p-5">
        <h2 class="mb-4 text-lg font-semibold text-ink">{{ $isRefund ? 'Refunded to' : 'Received from' }}</h2>
        <p class="text-xl font-semibold text-ink">
            {{ $company?->name ?? ($guest ? $guest->first_name.' '.$guest->last_name : 'Guest account') }}
        </p>
        @if ($guest && $company)
            <p class="mt-1 text-sm text-muted">{{ $guest->first_name }} {{ $guest->last_name }}</p>
        @endif
        <div class="mt-5 grid gap-4 border-t border-border pt-4 sm:grid-cols-2">
            <div>
                <p class="text-xs font-semibold tracking-wide text-muted">DATE</p>
                <p class="mt-1 text-sm font-medium text-ink">{{ ($payment->paid_at ?? $payment->created_at)->timezone($branch->timezone)->format('j M Y, g:i A') }}</p>
            </div>
            <div>
                <p class="text-xs font-semibold tracking-wide text-muted">METHOD</p>
                <p class="mt-1 text-sm font-medium text-ink">{{ $payment->paymentMethod?->name ?? 'Payment method' }}</p>
            </div>
            @if ($payment->reference)
                <div>
                    <p class="text-xs font-semibold tracking-wide text-muted">REFERENCE</p>
                    <p class="mt-1 text-sm font-medium text-ink">{{ $payment->reference }}</p>
                </div>
            @endif
            @if ($folio->reservation)
                <div>
                    <p class="text-xs font-semibold tracking-wide text-muted">RESERVATION</p>
                    <p class="mt-1 text-sm font-medium text-ink">{{ $folio->reservation->code }}</p>
                </div>
            @endif
        </div>
    </section>

    <section class="document-total document-keep-together flex items-center justify-between gap-4 rounded-2xl px-5 py-5">
        <div>
            <p class="text-sm font-medium text-muted">{{ $isRefund ? 'Refund amount' : 'Amount received' }}</p>
            <p class="mt-1 text-xs text-muted">Folio {{ $folio->folio_no }}</p>
        </div>
        <p class="text-2xl font-bold text-ink">{{ $folio->currency }} {{ number_format($payment->amount / 100, 2) }}</p>
    </section>
@endsection
