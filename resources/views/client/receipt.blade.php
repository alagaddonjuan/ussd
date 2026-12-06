@extends('layout.main')
@section('title', 'Transaction Receipt ' . $transaction->reference)

@section('content')
<div class="main-inner">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 print:hidden">
        <div>
            <h2 class="h2">Official Payment &amp; Billing Receipt</h2>
            <p class="text-sm text-n100 mt-1">Reference: <code>{{ $transaction->reference }}</code></p>
        </div>
        <div class="flex gap-3">
            @if (strtolower((string) $transaction->status) !== 'success' && strtolower((string) $transaction->gateway) === 'rexpay')
                <a href="{{ route('billing.rexpay.callback', ['reference' => $transaction->reference]) }}" class="btn-secondary">
                    <i class="las la-sync"></i> Re-verify with RexPay
                </a>
            @elseif (strtolower((string) $transaction->status) !== 'success' && strtolower((string) $transaction->gateway) === 'paystack')
                <a href="{{ route('billing.verify', ['reference' => $transaction->reference]) }}" class="btn-secondary">
                    <i class="las la-sync"></i> Re-verify with Paystack
                </a>
            @endif
            <button type="button" onclick="window.print()" class="btn-primary">
                <i class="las la-print"></i> Print / Save PDF
            </button>
            <a href="{{ route('billing.index') }}" class="btn-outline">Back to Billing</a>
        </div>
    </div>

    <div class="box max-w-3xl border border-n30 p-8 space-y-6">
        <div class="flex flex-wrap items-start justify-between gap-4 border-b border-[#D1D5DB] pb-6">
            <div>
                <img src="{{ asset('assets/images/q4-logo.png') }}" alt="Q4 International" class="h-10 w-auto object-contain mb-3" />
                <p class="text-xs text-n100">Q4I Limited (Q4 International)</p>
                <p class="text-xs text-n100">No 10A Dolo Oyekan Street, Lekki Phase 1, Lagos</p>
                <p class="text-xs text-n100">support@q4iltd.com &bull; ussd.q4iltd.com</p>
            </div>
            <div class="text-end">
                @php
                    $txStatusLower = strtolower((string) $transaction->status);
                    $statusBadgeClass = $txStatusLower === 'success'
                        ? 'bg-[#10B981]/15 text-[#10B981]'
                        : ($txStatusLower === 'failed' ? 'bg-error/15 text-error' : 'bg-[#F59E0B]/15 text-[#B45309]');
                @endphp
                <span class="rounded-full px-3.5 py-1 text-xs font-bold uppercase {{ $statusBadgeClass }}">
                    {{ ucfirst($transaction->status) }}
                </span>
                <p class="text-sm font-bold text-[#0B3A75] dark:text-white mt-3">Invoice / Receipt #{{ $transaction->id }}</p>
                <p class="text-xs text-n100">Date: {{ optional($transaction->created_at)->format('F d, Y H:i') }}</p>
                @if ($transaction->perfex_invoice_id)
                    <p class="text-xs text-[#0878F8] mt-1 font-semibold">Perfex CRM Invoice: #{{ $transaction->perfex_invoice_id }}</p>
                @endif
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-6 text-sm">
            <div>
                <p class="text-xs font-bold uppercase tracking-wider text-n100 mb-1">Billed To</p>
                <p class="font-bold text-[#0B3A75] dark:text-white">{{ $client->name }}</p>
                <p class="text-xs text-n100">{{ $client->email }}</p>
                <p class="text-xs text-n100 mt-1">Shortcode: {{ $client->ussd_code ?: 'Unassigned' }}</p>
            </div>
            <div class="sm:text-end">
                <p class="text-xs font-bold uppercase tracking-wider text-n100 mb-1">Reference &amp; Channel</p>
                <p class="font-mono text-xs">{{ $transaction->reference }}</p>
                <p class="text-xs text-n100 mt-1 uppercase">Type: {{ $transaction->type }} &bull; Channel: {{ $transaction->gateway }}</p>
            </div>
        </div>

        <div class="overflow-x-auto border border-n30 rounded-2xl">
            <table class="w-full text-sm">
                <thead>
                    <tr class="bg-secondary/5">
                        <th class="px-4 py-3 text-start">Description</th>
                        <th class="px-4 py-3 text-end">Amount (NGN)</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td class="px-4 py-4">
                            <p class="font-semibold">{{ $transaction->notes ?: ($transaction->type === 'credit' ? 'Wallet Top-Up' : 'Platform Billing Charge') }}</p>
                            <p class="text-xs text-n100">Processed via {{ strtoupper((string) $transaction->gateway) }}</p>
                        </td>
                        <td class="px-4 py-4 text-end font-bold text-base">
                            ₦{{ number_format((float) $transaction->amount, 2) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="flex items-center justify-between pt-2 text-xs text-n100">
            <span>Generated by {{ config('app.name') }}</span>
            <span>Need billing assistance? Contact support@q4iltd.com</span>
        </div>
    </div>
</div>
@endsection
