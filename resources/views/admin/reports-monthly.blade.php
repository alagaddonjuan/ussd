@extends('layout.main')
@section('title', 'Admin Monthly Usage Reports — ' . config('app.name'))

@section('content')
@php
    $downloadParams = array_filter([
        'client_id' => $selectedClient?->id,
        'month' => $period['is_custom'] ? null : $period['month'],
        'date_from' => $period['is_custom'] ? $period['start']->format('Y-m-d') : null,
        'date_to' => $period['is_custom'] ? $period['end']->format('Y-m-d') : null,
    ]);
    $downloadUrl = route('admin.reports.monthly.download', $downloadParams);
@endphp
<div class="main-inner">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 lg:mb-8">
        <div>
            <h2 class="h2">Client Monthly Usage Reports</h2>
            <p class="text-sm text-n100 mt-1">
                Generate &amp; download client-ready Excel reports (<code>Dashboard Summary</code> + <code>Session Data</code>) to attach directly to Perfex CRM invoices.
            </p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($selectedClient)
                <a href="{{ $downloadUrl }}" class="btn-primary py-2 px-4 text-xs">
                    <i class="las la-file-excel text-base"></i> Download Client Excel (.xlsx)
                </a>
                <form method="POST" action="{{ route('admin.reports.monthly.email') }}"
                    data-confirm="Email the {{ $period['label'] }} Excel (.xlsx) usage statement to {{ $selectedClient->name }} ({{ $selectedClient->email }})?"
                    data-confirm-title="Email Client Usage Report"
                    data-confirm-label="Send Report Email"
                    data-confirm-tone="primary">
                    @csrf
                    <input type="hidden" name="client_id" value="{{ $selectedClient->id }}" />
                    @if ($period['is_custom'])
                        <input type="hidden" name="date_from" value="{{ $period['start']->format('Y-m-d') }}" />
                        <input type="hidden" name="date_to" value="{{ $period['end']->format('Y-m-d') }}" />
                    @else
                        <input type="hidden" name="month" value="{{ $period['month'] }}" />
                    @endif
                    <button type="submit" class="btn-secondary py-2 px-4 text-xs">
                        <i class="las la-paper-plane text-base"></i> Email Client (.xlsx)
                    </button>
                </form>
            @endif
            <form method="POST" action="{{ route('admin.reports.monthly.generate') }}"
                data-confirm="Generate and save monthly Excel (.xlsx) usage reports for all active clients for {{ $period['label'] }}?"
                data-confirm-title="Generate All Monthly Reports"
                data-confirm-label="Generate Archive"
                data-confirm-tone="primary">
                @csrf
                <input type="hidden" name="month" value="{{ ($period['is_all'] ?? false) ? now()->format('Y-m') : $period['month'] }}" />
                <button type="submit" class="btn-outline py-2 px-4 text-xs">
                    <i class="las la-cogs"></i> Archive All Clients ({{ ($period['is_all'] ?? false) ? now()->format('Y-m') : $period['month'] }})
                </button>
            </form>
        </div>
    </div>

    <div class="box border border-n30 mb-6">
        <form method="GET" action="{{ route('admin.reports.monthly') }}" class="grid grid-cols-12 gap-3 items-end">
            <div class="col-span-12 md:col-span-4">
                <label for="client_id" class="block text-xs font-medium mb-1">Client Account</label>
                <select name="client_id" id="client_id" class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs">
                    @foreach ($clients as $c)
                        <option value="{{ $c->id }}" @selected($selectedClient && (int) $selectedClient->id === (int) $c->id)>
                            {{ $c->name }} {{ $c->ussd_code ? "({$c->ussd_code})" : '' }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-span-12 md:col-span-3">
                <label for="month" class="block text-xs font-medium mb-1">Billing Month</label>
                <select name="month" id="month" class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs">
                    @foreach ($months as $m)
                        <option value="{{ $m['value'] }}" @selected(!$period['is_custom'] && $period['month'] === $m['value'])>{{ $m['label'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-span-6 md:col-span-2">
                <label for="date_from" class="block text-xs font-medium mb-1">From Date (Optional)</label>
                <input type="date" name="date_from" id="date_from" value="{{ $period['is_custom'] ? $period['start']->format('Y-m-d') : '' }}"
                    class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs" />
            </div>
            <div class="col-span-6 md:col-span-2">
                <label for="date_to" class="block text-xs font-medium mb-1">To Date</label>
                <input type="date" name="date_to" id="date_to" value="{{ $period['is_custom'] ? $period['end']->format('Y-m-d') : '' }}"
                    class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs" />
            </div>
            <div class="col-span-12 md:col-span-1">
                <button type="submit" class="btn-secondary w-full justify-center py-2 px-3 text-xs">View</button>
            </div>
        </form>
    </div>

    @if ($summary && $selectedClient)
        @include('partials._monthly-report-summary', [
            'summary' => $summary,
            'period' => $period,
            'downloadUrl' => $downloadUrl,
            'fullStatementUrl' => route('admin.reports.monthly', ['client_id' => $selectedClient->id, 'month' => 'all']),
            'showAdminMetrics' => true,
        ])
    @else
        <div class="box border border-n30 py-10 text-center text-n100">No non-admin client accounts found.</div>
    @endif
</div>
@endsection
