@extends('layout.main')
@section('title', 'Billing & Wallet — ' . config('app.name'))

@section('content')
<div class="main-inner">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 lg:mb-8">
        <div>
            <h2 class="h2">Billing &amp; Wallet</h2>
            <p class="text-sm text-n100 mt-1">Current Wallet Balance: <span class="font-semibold text-primary">₦{{ number_format((float) $client->token_balance, 2) }}</span></p>
        </div>
        <div class="flex flex-wrap gap-3">
            <a href="{{ route('settings.profile') }}" class="btn-outline py-2 px-4 text-xs">
                <i class="las la-bell"></i> Low Balance Alert: ₦{{ number_format((float) ($client->low_balance_threshold ?? 5000), 2) }}
            </a>
            <a href="{{ route('export.ussd') }}" class="btn-secondary py-2 px-4 text-xs">
                <i class="las la-file-csv"></i> Statement CSV
            </a>
        </div>
    </div>

    <div class="grid grid-cols-12 gap-4 mb-6">
        <div class="box col-span-12 md:col-span-6 border border-n30 flex items-center justify-between">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-n100">Monthly Channel Maintenance</p>
                <h5 class="h5 mt-1">₦{{ number_format((float) ($client->monthly_maintenance_fee ?? 159500), 2) }} / month</h5>
                <p class="text-xs text-n100 mt-1">
                    Last Billed: {{ $client->last_maintenance_billed_at ? $client->last_maintenance_billed_at->format('M d, Y') : 'Pending 1st of month cycle' }}
                </p>
            </div>
            <span class="rounded-full px-3 py-1 text-xs font-bold {{ $client->maintenance_enabled ? 'bg-[#10B981]/15 text-[#10B981]' : 'bg-n30/40 text-n100' }}">
                {{ $client->maintenance_enabled ? 'Active' : 'Waived' }}
            </span>
        </div>

        <div class="box col-span-12 md:col-span-6 border border-n30 flex items-center justify-between">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-n100">KYC Verification Status</p>
                <h5 class="h5 mt-1">{{ ucfirst($client->kyc_status ?? 'unverified') }}</h5>
                <p class="text-xs text-n100 mt-1">
                    @if ($client->kyc_document_path)
                        Document uploaded ({{ basename($client->kyc_document_path) }})
                    @else
                        Upload CAC / Request Letter / Valid ID directly in settings
                    @endif
                </p>
            </div>
            <a href="{{ route('settings.profile') }}#kyc" class="btn-outline py-1.5 px-4 text-xs">Upload KYC Docs</a>
        </div>
    </div>

    <div class="grid grid-cols-12 gap-6">
        <div class="box col-span-12 lg:col-span-4 border border-n30">
            <h4 class="h4 bb-dashed pb-4 mb-4">Wallet Funding &amp; CRM Invoices</h4>
            @php
                $hasRex = (bool) ($rexpayReady ?? false);
                $hasPay = (bool) ($paystackReady ?? false);
                $defaultGateway = $hasRex ? 'rexpay' : ($hasPay ? 'paystack' : 'rexpay');
                $defaultAction = $defaultGateway === 'rexpay' ? route('billing.rexpay') : route('billing.paystack');
            @endphp
            @if (! $hasRex && ! $hasPay)
                <div class="mb-4 rounded-xl bg-primary/10 p-3.5 text-xs text-[#0B3A75] dark:text-[#22C7F8] space-y-1.5">
                    <p class="font-bold">Direct Q4 Payment Gateway Integration Pending</p>
                    <p>Online self-checkout is paused while Q4I finalizes direct payment integration. Recurring invoices are managed via <strong>crm.q4iltd.com</strong>, or contact <strong>support@q4iltd.com</strong> for instant wallet credits.</p>
                </div>
            @elseif ($hasRex)
                <div class="mb-4 rounded-xl bg-[#10B981]/10 border border-[#10B981]/30 p-3 text-xs text-[#065F46] dark:text-[#34D399] flex items-center gap-2">
                    <i class="las la-shield-alt text-base"></i>
                    <span>Instant card, transfer &amp; USSD top-ups secured by <strong>RexPay</strong>.</span>
                </div>
            @endif
            <form id="wallet-fund-form" method="POST" action="{{ $defaultAction }}" class="space-y-4">
                @csrf
                @if ($hasRex && $hasPay)
                    <div>
                        <label for="gateway_selector" class="block font-medium mb-2 text-xs">Payment Gateway</label>
                        <select id="gateway_selector" class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-2.5 text-sm">
                            <option value="{{ route('billing.rexpay') }}" selected>RexPay (Card / Transfer / USSD)</option>
                            <option value="{{ route('billing.paystack') }}">Paystack</option>
                        </select>
                    </div>
                @elseif ($hasRex || $hasPay)
                    <div class="flex items-center justify-between rounded-2xl border border-n30 bg-primary/5 px-3.5 py-2 text-xs">
                        <span class="text-n100">Active Gateway</span>
                        <span class="font-semibold text-primary uppercase">{{ $defaultGateway }}</span>
                    </div>
                @endif
                <div>
                    <label for="amount" class="block font-medium mb-2">Amount (NGN)</label>
                    <input type="number" name="amount" id="amount" min="100" step="100" value="{{ old('amount', 5000) }}" required
                        class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm" />
                </div>
                <button type="submit" id="wallet-fund-submit" class="btn-primary w-full justify-center">
                    <i class="las la-credit-card"></i>
                    <span>Fund Wallet {{ $hasRex ? 'via RexPay' : ($hasPay ? 'via Paystack' : '') }}</span>
                </button>
                <div id="rexpay-inline-error" class="hidden rounded-2xl bg-error/10 border border-error/30 p-3 text-xs text-error"></div>
            </form>

            @if (session('pending_rexpay_reference'))
                <div class="mt-4 rounded-2xl border border-[#F59E0B]/40 bg-[#F59E0B]/10 p-3 text-xs space-y-2">
                    <p class="font-semibold text-[#B45309]">Pending RexPay Reference: <code>{{ session('pending_rexpay_reference') }}</code></p>
                    <div class="flex flex-wrap gap-2">
                        <a href="{{ route('billing.rexpay.callback', ['reference' => session('pending_rexpay_reference')]) }}"
                            class="btn-outline py-1 px-3 text-xs">
                            <i class="las la-sync"></i> Verify Payment Now
                        </a>
                    </div>
                </div>
            @endif
        </div>

        <div class="box col-span-12 lg:col-span-8 border border-n30">
            <h4 class="h4 bb-dashed pb-4 mb-4">Transaction History</h4>
            <div class="overflow-x-auto">
                <table class="w-full whitespace-nowrap text-sm">
                    <thead>
                        <tr class="bg-secondary/5">
                            <th class="px-4 py-3 text-start">Reference</th>
                            <th class="px-4 py-3 text-start">Type</th>
                            <th class="px-4 py-3 text-start">Gateway</th>
                            <th class="px-4 py-3 text-start">Amount</th>
                            <th class="px-4 py-3 text-start">Status</th>
                            <th class="px-4 py-3 text-start">Date</th>
                            <th class="px-4 py-3 text-start">Receipt</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($transactions as $tx)
                            <tr class="even:bg-secondary/5">
                                <td class="px-4 py-2.5 font-medium">{{ $tx->reference }}</td>
                                <td class="px-4 py-2.5 uppercase text-xs">{{ $tx->type }}</td>
                                <td class="px-4 py-2.5 uppercase text-xs">{{ $tx->gateway }}</td>
                                <td class="px-4 py-2.5">₦{{ number_format((float) $tx->amount, 2) }}</td>
                                <td class="px-4 py-2.5">
                                    @php $ok = strtolower((string) $tx->status) === 'success'; @endphp
                                    <span class="rounded-full px-3 py-1 text-xs {{ $ok ? 'bg-primary/10 text-primary' : 'bg-warning/10 text-warning' }}">
                                        {{ ucfirst($tx->status) }}
                                    </span>
                                </td>
                                <td class="px-4 py-2.5 text-xs text-n100">{{ optional($tx->created_at)->format('Y-m-d H:i') }}</td>
                                <td class="px-4 py-2.5 flex flex-wrap items-center gap-2">
                                    <a href="{{ route('billing.receipt', $tx) }}" class="text-xs font-semibold text-[#0878F8] hover:underline">
                                        <i class="las la-file-invoice"></i> View / PDF
                                    </a>
                                    @if (strtolower((string) $tx->status) !== 'success' && strtolower((string) $tx->gateway) === 'rexpay')
                                        <a href="{{ route('billing.rexpay.callback', ['reference' => $tx->reference]) }}" class="text-xs font-semibold text-[#10B981] hover:underline">
                                            <i class="las la-sync"></i> {{ strtolower((string) $tx->status) === 'pending' ? 'Verify' : 'Re-verify' }}
                                        </a>
                                    @elseif (strtolower((string) $tx->status) !== 'success' && strtolower((string) $tx->gateway) === 'paystack')
                                        <a href="{{ route('billing.verify', ['reference' => $tx->reference]) }}" class="text-xs font-semibold text-[#10B981] hover:underline">
                                            <i class="las la-sync"></i> {{ strtolower((string) $tx->status) === 'pending' ? 'Verify' : 'Re-verify' }}
                                        </a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-6 text-center text-n100">No transactions yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-4">
                {{ $transactions->links() }}
            </div>
        </div>
    </div>

    @if (! empty($ledger))
        <div class="box border border-n30 mt-6">
            <div class="bb-dashed pb-4 mb-4 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h4 class="h4">Unified Wallet Ledger (Credits, Maintenance &amp; Daily Traffic)</h4>
                    <p class="text-xs text-n100 mt-1">
                        Credits: <strong class="text-[#10B981]">₦{{ number_format((float) $ledger['total_credits'], 2) }}</strong>
                        &bull;
                        Debits / Usage: <strong class="text-error">₦{{ number_format((float) $ledger['total_debits'], 2) }}</strong>
                        &bull;
                        Closing Balance: <strong class="text-primary">₦{{ number_format((float) $ledger['closing_balance'], 2) }}</strong>
                    </p>
                </div>
                <a href="{{ route('billing.ledger.export') }}" class="btn-outline py-1.5 px-4 text-xs">
                    <i class="las la-file-csv"></i> Export Ledger CSV
                </a>
            </div>
            <div class="overflow-x-auto max-h-[380px] overflow-y-auto">
                <table class="w-full whitespace-nowrap text-xs sm:text-sm">
                    <thead>
                        <tr class="bg-secondary/5">
                            <th class="px-4 py-2.5 text-start">Date</th>
                            <th class="px-4 py-2.5 text-start">Category</th>
                            <th class="px-4 py-2.5 text-start">Reference</th>
                            <th class="px-4 py-2.5 text-start">Details</th>
                            <th class="px-4 py-2.5 text-end">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($ledger['entries'] as $entry)
                            <tr class="even:bg-secondary/5">
                                <td class="px-4 py-2 text-xs text-n100">{{ $entry['date_label'] }}</td>
                                <td class="px-4 py-2 font-medium">{{ $entry['category'] }}</td>
                                <td class="px-4 py-2 font-mono text-xs">{{ $entry['reference'] }}</td>
                                <td class="px-4 py-2 text-xs">{{ $entry['description'] }}</td>
                                <td class="px-4 py-2 text-end font-semibold {{ $entry['direction'] === 'credit' ? 'text-[#10B981]' : 'text-error' }}">
                                    {{ $entry['direction'] === 'credit' ? '+' : '-' }}₦{{ number_format((float) $entry['amount'], 2) }}
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-6 text-center text-n100">No ledger movements recorded yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <!-- RexPay Auto-Polling Payment Overlay -->
    <div id="rexpay-polling-modal" class="hidden fixed inset-0 z-[90] flex items-center justify-center bg-black/55 backdrop-blur-[2px] p-4" role="dialog" aria-modal="true" aria-labelledby="rexpay-modal-title">
        <div class="box w-full max-w-md border border-n30 bg-n0 p-6 shadow-2xl space-y-4">
            <div class="flex items-start justify-between gap-3 bb-dashed pb-3">
                <div class="flex items-center gap-3">
                    <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-primary/15 text-primary">
                        <i class="las la-sync la-spin text-xl" id="rexpay-modal-spinner"></i>
                    </span>
                    <div>
                        <h5 id="rexpay-modal-title" class="h5">Awaiting RexPay Payment</h5>
                        <p class="text-[11px] text-n100">Ref: <code id="rexpay-modal-ref">—</code></p>
                    </div>
                </div>
                <button type="button" id="rexpay-modal-close" class="text-n100 hover:text-error" aria-label="Close payment watcher">
                    <i class="las la-times text-xl"></i>
                </button>
            </div>

            <p id="rexpay-modal-status" class="text-xs sm:text-sm text-n200 dark:text-slate-200 leading-relaxed">
                Complete your card or bank transfer in the newly opened RexPay tab. Even if RexPay stays on its receipt page, this window automatically detects confirmation and credits your wallet.
            </p>

            <div class="flex flex-wrap items-center justify-between gap-2 pt-2">
                <a id="rexpay-reopen-link" href="#" target="_blank" rel="noopener" class="btn-outline py-2 px-3 text-xs">
                    <i class="las la-external-link-alt"></i> Open Checkout Tab
                </a>
                <div class="flex items-center gap-2">
                    <a id="rexpay-verify-link" href="#" class="btn-primary py-2 px-4 text-xs">
                        <i class="las la-check-circle"></i> Verify Now
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('page-js')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const selector = document.getElementById('gateway_selector');
    const form = document.getElementById('wallet-fund-form');
    const rexpayInitUrl = @json(route('billing.rexpay'));
    const rexpayStatusBase = @json(route('billing.rexpay.status'));
    const rexpayCallbackBase = @json(route('billing.rexpay.callback'));
    const submitBtn = document.getElementById('wallet-fund-submit');
    const errorBox = document.getElementById('rexpay-inline-error');

    const modal = document.getElementById('rexpay-polling-modal');
    const modalRef = document.getElementById('rexpay-modal-ref');
    const modalStatus = document.getElementById('rexpay-modal-status');
    const modalSpinner = document.getElementById('rexpay-modal-spinner');
    const reopenLink = document.getElementById('rexpay-reopen-link');
    const verifyLink = document.getElementById('rexpay-verify-link');
    const closeBtn = document.getElementById('rexpay-modal-close');

    let pollTimer = null;
    let checkoutTab = null;

    if (selector && form) {
        selector.addEventListener('change', () => {
            form.setAttribute('action', selector.value);
            if (submitBtn) {
                const span = submitBtn.querySelector('span');
                if (span) {
                    span.textContent = selector.value === rexpayInitUrl ? 'Fund Wallet via RexPay' : 'Fund Wallet via Paystack';
                }
            }
        });
    }

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    closeBtn?.addEventListener('click', () => {
        stopPolling();
        modal?.classList.add('hidden');
    });

    if (!form) return;

    form.addEventListener('submit', async (e) => {
        if (form.getAttribute('action') !== rexpayInitUrl) {
            return; // Normal POST for Paystack
        }

        e.preventDefault();
        errorBox?.classList.add('hidden');
        if (submitBtn) submitBtn.disabled = true;

        // Open tab synchronously during user interaction to avoid browser popup blockers
        checkoutTab = window.open('about:blank', '_blank');

        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
                || form.querySelector('input[name="_token"]')?.value
                || '';

            const res = await fetch(rexpayInitUrl, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                credentials: 'same-origin',
                body: new FormData(form),
            });

            const data = await res.json();
            if (!res.ok || !data.ok || !data.redirect) {
                throw new Error(data.message || 'Unable to start RexPay checkout.');
            }

            if (checkoutTab && !checkoutTab.closed) {
                checkoutTab.location.href = data.redirect;
            } else {
                // Popup blocked fallback: redirect cleanly in same tab
                window.location.href = data.redirect;
                return;
            }

            if (modalRef) modalRef.textContent = data.reference;
            if (reopenLink) reopenLink.href = data.redirect;
            if (verifyLink) verifyLink.href = `${rexpayCallbackBase}?reference=${encodeURIComponent(data.reference)}`;
            if (modalStatus) {
                modalStatus.textContent = 'Complete your card or bank transfer in the newly opened RexPay tab. Even if RexPay stays on its receipt page, this window automatically detects confirmation and credits your wallet.';
                modalStatus.classList.remove('text-[#10B981]', 'font-semibold');
            }
            modalSpinner?.classList.add('la-spin');
            modal?.classList.remove('hidden');

            stopPolling();
            const runPoll = async () => {
                try {
                    const sRes = await fetch(`${rexpayStatusBase}?reference=${encodeURIComponent(data.reference)}`, {
                        headers: { 'Accept': 'application/json' },
                        credentials: 'same-origin',
                    });
                    const sData = await sRes.json();
                    if (sData.ok && sData.status === 'success') {
                        stopPolling();
                        try {
                            if (checkoutTab && !checkoutTab.closed) checkoutTab.close();
                        } catch (_) {}
                        modalSpinner?.classList.remove('la-spin');
                        if (modalStatus) {
                            modalStatus.textContent = sData.message || 'Payment confirmed! Updating your wallet...';
                            modalStatus.classList.add('text-[#10B981]', 'font-semibold');
                        }
                        window.location.href = sData.redirect || window.location.href;
                    } else if (sData.status === 'partial' || sData.status === 'failed') {
                        stopPolling();
                        window.location.href = `${rexpayCallbackBase}?reference=${encodeURIComponent(data.reference)}`;
                    }
                } catch (_) {
                    // Transient network hiccup during polling; retry on next tick
                }
            };
            pollTimer = setInterval(runPoll, 6000);
        } catch (err) {
            try {
                if (checkoutTab && !checkoutTab.closed) checkoutTab.close();
            } catch (_) {}
            if (errorBox) {
                errorBox.textContent = err?.message || 'RexPay initialization failed.';
                errorBox.classList.remove('hidden');
            }
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    });
});
</script>
@endpush
