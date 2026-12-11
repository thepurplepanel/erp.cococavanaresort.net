@extends('layouts.document')

@section('title', $report['title'])
@section('back-url', route('hr.reports'))
@section('back-label', 'Back to HR reports')

@section('document')
    <h1 class="text-2xl font-semibold">{{ $report['title'] }}</h1>
    <p class="mt-2 text-sm">{{ $branch->name }} · {{ $filters['from'] }} to {{ $filters['to'] }} · {{ $branch->currency }}</p>
    <p class="mt-2 text-sm">{{ $report['note'] }}</p>
    <div class="mt-4 overflow-x-auto">
        <table class="document-table w-full text-left text-sm">
            <thead><tr>@foreach ($report['headers'] as $header)<th class="border-b border-border p-2">{{ $header }}</th>@endforeach</tr></thead>
            <tbody>@forelse ($report['rows'] as $row)<tr>@foreach ($row as $cell)<td class="border-b border-border p-2">{{ $cell }}</td>@endforeach</tr>@empty<tr><td class="p-2" colspan="{{ count($report['headers']) }}">No matching records.</td></tr>@endforelse</tbody>
        </table>
    </div>
@endsection
