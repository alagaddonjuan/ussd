@extends('layout.main')
@section('title', 'Monthly USSD Reports — ' . config('app.name'))

@section('content')
@php
    $downloadParams = $period['is_custom']
        ? ['date_from' => $period['start']->format('Y-m-d'), 'date_to' => $period['end']->format('Y-m-d')]
        : ['month' => $period['month']];
    $downloadUrl = route('reports.monthly.download', $downloadParams);
@endphp
<div class="main-inner">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 lg:mb-8">
        <div>
            <h2 class="h2">Monthly USSD Usage Reports</h2>
            <p class="text-sm text-n100 mt-1">
                Self-service Excel traffic &amp; cost analysis (<code>Dashboard Summary</code> + <code>Session Data</code>) for <strong>{{ $client->name }}</strong>
            </p>
        </div>
        <a href="{{ $downloadUrl }}" class="btn-primary py-2 px-5 text-xs">
            <i class="las la-file-excel text-base"></i> Download {{ $period['label'] }} Excel (.xlsx)
        </a>
    </div>

    <div class="box border border-n30 mb-6">
        <form method="GET" action="{{ route('reports.monthly') }}" class="grid grid-cols-12 gap-3 items-end">
            <div class="col-span-12 md:col-span-4">
                <label for="month" class="block text-xs font-medium mb-1">Billing Month</label>
                <select name="month" id="month" class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs">
                    @foreach ($months as $m)
                        <option value="{{ $m['value'] }}" @selected(!$period['is_custom'] && $period['month'] === $m['value'])>{{ $m['label'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-span-6 md:col-span-3">
                <label for="date_from" class="block text-xs font-medium mb-1">Or Custom From Date</label>
                <input type="date" name="date_from" id="date_from" value="{{ $period['is_custom'] ? $period['start']->format('Y-m-d') : '' }}"
                    class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs" />
            </div>
            <div class="col-span-6 md:col-span-3">
                <label for="date_to" class="block text-xs font-medium mb-1">To Date</label>
                <input type="date" name="date_to" id="date_to" value="{{ $period['is_custom'] ? $period['end']->format('Y-m-d') : '' }}"
                    class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs" />
            </div>
            <div class="col-span-12 md:col-span-2 flex gap-2">
                <button type="submit" class="btn-secondary w-full justify-center py-2 px-4 text-xs">Load Report</button>
            </div>
        </form>
    </div>

    @include('partials._monthly-report-summary', [
        'summary' => $summary,
        'period' => $period,
        'downloadUrl' => $downloadUrl,
        'fullStatementUrl' => route('reports.monthly', ['month' => 'all']),
        'showAdminMetrics' => false,
    ])
</div>
@endsection
