@extends('layouts.document')

@section('title', 'Quotation')
@section('back-url', route('reservations.quotations'))
@section('back-label', 'Back to quotations')

@section('document')
    <h1 class="text-3xl font-semibold text-ink">Quotation for {{ $quotation->guest_name }}</h1>
    <p class="mt-2 text-sm text-muted">{{ $quotation->check_in->format('j M Y') }} to {{ $quotation->check_out->format('j M Y') }}</p>
    <p class="mt-2 text-sm text-muted">Quotation #{{ $quotation->id }} - {{ $quotation->created_at->format('j M Y') }}</p>
    @foreach ($quotation->options as $label => $option)
        <section class="document-keep-together mt-5 rounded-xl border border-border p-5">
            <h2 class="text-lg font-semibold">Option {{ $label }}</h2>
            @foreach ($option['rooms'] as $room)
                <div class="mt-4">
                    <p class="font-semibold">{{ $room['name'] }} - {{ $room['rate_plan'] }}</p>
                    <p class="text-sm">{{ $room['adults'] }} adults, {{ $room['children'] }} children, {{ $room['infants'] }} infants</p>
                    @if ($room['extra_amount'] > 0)
                        <p class="text-sm">Extra guest charges included before discounts: {{ $quotation->currency }} {{ \App\Services\MoneyAmount::fromMinorUnits($room['extra_amount']) }}</p>
                    @endif
                    @foreach ($room['dates'] as $date)
                        <p class="text-sm">{{ $date['date'] }}:
                            @if (($date['original'] ?? $date['amount']) > $date['amount'])
                                <s>{{ $quotation->currency }} {{ \App\Services\MoneyAmount::fromMinorUnits($date['original']) }}</s>
                            @endif
                            {{ $quotation->currency }} {{ \App\Services\MoneyAmount::fromMinorUnits($date['amount']) }}
                        </p>
                    @endforeach
                    <p class="text-sm">Room total: {{ $quotation->currency }} {{ \App\Services\MoneyAmount::fromMinorUnits($room['total']) }}</p>
                </div>
            @endforeach
            @if ($option['discount'] > 0)
                <p class="mt-3 text-sm">Discount included: {{ $quotation->currency }} {{ \App\Services\MoneyAmount::fromMinorUnits($option['discount']) }}</p>
            @endif
            <p class="mt-3 font-semibold">Total: {{ $quotation->currency }} {{ \App\Services\MoneyAmount::fromMinorUnits($option['total']) }}</p>
            <p>Suggested deposit: {{ $quotation->currency }} {{ \App\Services\MoneyAmount::fromMinorUnits($option['deposit']) }}</p>
        </section>
    @endforeach
    <p class="mt-5 text-sm text-muted">Room charges only. Other charges are not included. This quotation does not reserve a room. Availability and rates are subject to confirmation.</p>
@endsection
