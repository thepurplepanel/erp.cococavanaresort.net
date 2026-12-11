@extends('layouts.document')

@section('title', $title)
@section('back-url', route('reports'))
@section('back-label', 'Back to reports')

@section('document')
    <style>
        .report-print-table { table-layout: fixed; width: 100%; }
        .report-print-table th, .report-print-table td { overflow-wrap: anywhere; }
        @media print {
            @page { size: letter landscape; }
            .report-print-table { font-size: 7pt; }
            .report-print-scroll { overflow: visible; }
        }
    </style>
    <h1 class="text-2xl font-semibold">{{ $title }}</h1>
    <p class="mt-2 text-sm">{{ $branch->name }} · {{ $branch->timezone }} · {{ $filters['from'] }} to {{ $filters['to'] }}</p>
    @if ($filters['type'] === 'reservations')
        <p class="mt-2 text-sm">Filters:
            Status {{ ($filters['status'] ?? '') ?: 'all' }}; source {{ ($filters['source'] ?? '') ?: 'all' }};
            room type {{ ! empty($filters['room_type']) ? '#'.$filters['room_type'] : 'all' }};
            company {{ ! empty($filters['company']) ? '#'.$filters['company'] : 'all' }};
            promotion {{ ! empty($filters['promotion']) ? '#'.$filters['promotion'] : 'all' }}.
        </p>
    @endif
    <p class="mt-2 text-sm">Page {{ $page }} of {{ $lastPage }}. Values reflect the current ledger and statuses; this is not a historical as-of statement.</p>
    @if ($filters['type'] === 'summary')
        <p class="mt-2 text-sm">Estimated ADR and RevPAR use only captured same-day audit-time snapshots and current posted overnight room revenue excluding taxes and service in {{ $branch->currency }}. These are not confirmed full-night figures; late charges and missing snapshots affect them.</p>
    @elseif ($filters['type'] === 'occupancy')
        <p class="mt-2 text-sm">Same-day audit-time snapshots only; missing and backdated audits do not have snapshots. Day stays are excluded.</p>
    @elseif ($filters['type'] === 'audits')
        <p class="mt-2 text-sm">Current ledger totals for {{ $branch->currency }} only. Dates without an audit are included in the missing count.</p>
    @elseif ($filters['type'] === 'balances')
        <p class="mt-2 text-sm">Nonzero current balances of non-void folios, regardless of selected dates. Negative balances are credits.</p>
    @elseif ($filters['type'] === 'forecast')
        <p class="mt-2 text-sm">Today onward: overnight availability uses current room settings and AM/PM blocks, including day-stay conflicts. Booking counts may include rooms now unavailable. This is not a historical forecast.</p>
    @elseif ($filters['type'] === 'reservations')
        <p class="mt-2 text-sm">Booked date in branch timezone; status and amounts are current. Historical booking currency was not stored separately.</p>
    @endif
    @foreach ($summaries as $summary) <p class="mt-2 text-sm font-semibold">{{ $summary }}</p> @endforeach
    <div class="report-print-scroll mt-4 overflow-x-auto">
        <table class="report-print-table document-table text-left text-sm">
            <thead><tr>@foreach ($headers as $header) <th class="border-b border-border p-2">{{ $header }}</th> @endforeach</tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>@foreach ($row as $cell) <td class="border-b border-border p-2">{{ $cell }}</td> @endforeach</tr>
                @empty
                    <tr><td class="p-2" colspan="{{ count($headers) }}">No matching records.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
