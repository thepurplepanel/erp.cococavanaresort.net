@extends('layouts.document')

@section('title', $title)
@section('back-url', route('accounting.statements'))
@section('back-label', 'Back to financial statements')

@section('document')
    <h1 class="text-2xl font-semibold">{{ $title }}</h1>
    <p class="mt-2 text-sm">{{ $branch->name }} · {{ $branch->currency }} · {{ $filters['from'] }} to {{ $filters['to'] }}</p>
    @if (in_array($filters['type'], ['trial', 'balance'], true))
        <p class="mt-2 text-sm">Balances are cumulative through {{ $filters['to'] }}.</p>
    @endif
    @if ($filters['type'] === 'ledger')
        <p class="mt-2 text-sm">Ledger page {{ $page }}{{ $report['has_more'] ? ' (more pages available)' : '' }}. CSV includes all pages.</p>
    @endif
    @foreach ($report['notes'] as $note) <p class="mt-2 text-sm font-semibold">{{ $note }}</p> @endforeach
    <div class="mt-4 overflow-x-auto">
        <table class="document-table w-full text-left text-sm">
            <thead><tr>@foreach ($report['headers'] as $header) <th class="border-b border-border p-2">{{ $header }}</th> @endforeach</tr></thead>
            <tbody>
                @forelse ($report['rows'] as $row)
                    <tr>@foreach ($row as $cell) <td class="border-b border-border p-2">{{ $cell }}</td> @endforeach</tr>
                @empty
                    <tr><td class="p-2" colspan="{{ count($report['headers']) }}">No matching records.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
