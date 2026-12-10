@extends('layouts.document')

@section('title', 'Invoice')
@section('back-url', route('billing.folios.show', $invoice->folio->getKey()))
@section('back-label', 'Back to folio')

@section('document')
    @php
        $folio = $invoice->folio;
        $guest = $folio->guest ?? $folio->reservation?->guest;
        $company = $folio->company;
    @endphp

    <div class="mb-7 flex flex-wrap items-start justify-between gap-4">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">CHECKOUT INVOICE</p>
            <h1 class="text-3xl font-semibold tracking-tight text-ink">Invoice</h1>
            <p class="font-mono text-lg font-semibold text-ink">{{ $invoice->invoice_no }}</p>
        </div>
        <div class="text-right text-sm">
            @if ($invoice->status->value === 'void')
                <p class="inline-flex rounded-full bg-danger/10 px-3 py-1 font-semibold uppercase tracking-wide text-danger">Void</p>
            @else
                <p class="inline-flex rounded-full bg-brand-soft px-3 py-1 font-semibold uppercase tracking-wide text-brand">Issued</p>
            @endif
            <p class="mt-2 text-muted">Issued {{ $invoice->issued_at?->timezone($branch->timezone)->format('j M Y') ?? 'Not recorded' }}</p>
            <p class="mt-1 text-muted">Folio {{ $folio->folio_no }}</p>
        </div>
    </div>

    <section class="mb-7 grid gap-5 rounded-2xl border border-border p-5 sm:grid-cols-2">
        <div>
            <p class="mb-2 text-xs font-semibold tracking-wide text-muted">BILLED TO</p>
            <p class="font-semibold text-ink">{{ $company?->name ?? ($guest ? $guest->first_name.' '.$guest->last_name : 'Guest account') }}</p>
            @if ($guest && $company)
                <p class="mt-1 text-sm text-muted">{{ $guest->first_name }} {{ $guest->last_name }}</p>
            @endif
        </div>
        <div>
            <p class="mb-2 text-xs font-semibold tracking-wide text-muted">RESERVATION</p>
            <p class="font-semibold text-ink">{{ $folio->reservation?->code ?? 'Folio charges' }}</p>
            @if ($folio->reservation)
                <p class="mt-1 text-sm text-muted">
                    {{ $folio->reservation->check_in->format('j M Y') }} to {{ $folio->reservation->check_out->format('j M Y') }}
                </p>
            @endif
        </div>
    </section>

    <section class="mb-7">
        <h2 class="mb-3 text-lg font-semibold text-ink">Itemized charges</h2>
        <div class="overflow-hidden rounded-xl border border-border">
            <table class="document-table text-sm">
                <thead>
                    <tr>
                        <th>Description</th>
                        <th class="text-right">Amount</th>
                        <th class="text-right">Tax</th>
                        <th class="text-right">Service</th>
                        <th class="text-right">Line total</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($invoice->items as $item)
                        <tr>
                            <td class="font-medium text-ink">{{ $item->description }}</td>
                            <td class="whitespace-nowrap text-right text-ink">{{ $folio->currency }} {{ number_format($item->amount / 100, 2) }}</td>
                            <td class="whitespace-nowrap text-right text-muted">{{ $folio->currency }} {{ number_format($item->tax_amount / 100, 2) }}</td>
                            <td class="whitespace-nowrap text-right text-muted">{{ $folio->currency }} {{ number_format($item->service_amount / 100, 2) }}</td>
                            <td class="whitespace-nowrap text-right font-semibold text-ink">{{ $folio->currency }} {{ number_format(($item->amount + $item->tax_amount + $item->service_amount) / 100, 2) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td class="py-8 text-center text-muted" colspan="5">No invoice line items are available.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="document-keep-together ml-auto flex w-full max-w-sm flex-col gap-3 rounded-2xl border border-border p-5">
        <div class="flex justify-between gap-4 text-sm">
            <span class="text-muted">Subtotal</span>
            <span class="font-medium text-ink">{{ $folio->currency }} {{ number_format($invoice->subtotal / 100, 2) }}</span>
        </div>
        <div class="flex justify-between gap-4 text-sm">
            <span class="text-muted">Tax</span>
            <span class="font-medium text-ink">{{ $folio->currency }} {{ number_format($invoice->tax_total / 100, 2) }}</span>
        </div>
        <div class="flex justify-between gap-4 text-sm">
            <span class="text-muted">Service charges</span>
            <span class="font-medium text-ink">{{ $folio->currency }} {{ number_format($invoice->service_total / 100, 2) }}</span>
        </div>
        <div class="document-total flex justify-between gap-4 rounded-xl px-4 py-3">
            <span class="font-semibold text-ink">Invoice total</span>
            <span class="font-bold text-ink">{{ $folio->currency }} {{ number_format($invoice->total / 100, 2) }}</span>
        </div>
        <div class="flex justify-between gap-4 text-sm">
            <span class="text-muted">Paid to date</span>
            <span class="font-medium text-ink">{{ $folio->currency }} {{ number_format($paidAmount / 100, 2) }}</span>
        </div>
        <div class="flex justify-between gap-4 text-sm">
            <span class="font-semibold text-ink">{{ $balanceDue < 0 ? 'Credit balance' : 'Balance due' }}</span>
            <span class="font-semibold text-ink">{{ $folio->currency }} {{ number_format(abs($balanceDue) / 100, 2) }}</span>
        </div>
    </section>
@endsection
