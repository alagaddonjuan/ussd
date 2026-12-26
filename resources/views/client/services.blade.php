@extends('layout.main')
@section('title', 'SMS & Airtime Services — ' . config('app.name'))

@section('content')
@php
    $txSender = $transactionalSender ?? ($client->sender_id ?: 'QFOURI');
    $promoSender = $promotionalSender ?? 'QFOURIPROMO';
@endphp
<div class="main-inner">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 lg:mb-8">
        <div>
            <h2 class="h2">SMS &amp; Airtime Services</h2>
            <p class="text-sm text-n100 mt-1">Dispatch SMS messages and vend airtime directly from your token wallet (Balance: ₦{{ number_format((float) $client->token_balance, 2) }})</p>
        </div>
        <div class="flex gap-3">
            <a href="{{ route('export.sms') }}" class="btn-outline"><i class="las la-download"></i> Export SMS CSV</a>
            <a href="{{ route('export.airtime') }}" class="btn-outline"><i class="las la-download"></i> Export Airtime CSV</a>
        </div>
    </div>

    @if (isset($atLive) && ! $atLive)
        <div class="mb-6 rounded-2xl border border-[#F59E0B]/40 bg-[#F59E0B]/10 px-5 py-3 text-xs text-[#B45309] dark:text-[#FBBF24] flex items-center gap-2.5">
            <i class="las la-info-circle text-lg shrink-0"></i>
            <span>Messaging gateway is currently running in <strong>sandbox mode</strong> (simulated local logs). Contact support once live carrier dispatch credentials are enabled.</span>
        </div>
    @endif

    <div class="grid grid-cols-12 gap-6 mb-6">
        <!-- Send SMS (Single, Multi-Number & CSV Bulk Upload) -->
        <div class="box col-span-12 lg:col-span-6 border border-n30">
            <h4 class="h4 bb-dashed pb-4 mb-4">Send Bulk SMS <span class="text-sm font-normal text-n100">(₦{{ number_format($smsRate, 2) }} / 160 chars)</span></h4>
            <form method="POST" action="{{ route('services.sms.send') }}" enctype="multipart/form-data" class="space-y-4">
                @csrf
                <div>
                    <label for="sms_type" class="block font-medium mb-2">Message Category &amp; Sender ID</label>
                    <select name="sms_type" id="sms_type" class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm">
                        <option value="transactional" @selected(old('sms_type', 'transactional') === 'transactional')>
                            Transactional / OTP — Sender: {{ $txSender }} (24/7 Alerts &amp; Codes)
                        </option>
                        <option value="promotional" @selected(old('sms_type') === 'promotional')>
                            Promotional / Marketing — Sender: {{ $promoSender }} (8 AM – 8 PM Window)
                        </option>
                    </select>
                </div>
                <div>
                    <label for="to" class="block font-medium mb-2">Recipient Phone Number(s)</label>
                    <input type="text" name="to" id="to" value="{{ old('to') }}"
                        class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm"
                        placeholder="08012345678, +2349157362494 (auto-formatted to +234)" />
                </div>
                <div>
                    <label for="recipients_csv" class="block text-xs font-medium text-n100 mb-1.5">Optional CSV / TXT Recipient List (one number per line or comma-separated)</label>
                    <input type="file" name="recipients_csv" id="recipients_csv" accept=".csv,.txt"
                        class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs" />
                </div>
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <label for="message" class="block font-medium">Message</label>
                        <span id="sms-char-counter" class="text-xs text-n100">0 chars &bull; 1 page (₦{{ number_format($smsRate, 2) }}/recipient)</span>
                    </div>
                    <textarea name="message" id="message" rows="4" required
                        class="w-full rounded-2xl border border-n30 bg-primary/5 px-4 py-3 text-sm"
                        placeholder="Enter your SMS content...">{{ old('message') }}</textarea>
                </div>
                <button type="submit" class="btn-primary">
                    <i class="las la-paper-plane"></i>
                    <span>Send SMS</span>
                </button>
            </form>
        </div>

        <!-- Send Airtime -->
        <div class="box col-span-12 lg:col-span-6 border border-n30" id="airtime">
            <h4 class="h4 bb-dashed pb-4 mb-4">Send Airtime</h4>
            <form method="POST" action="{{ route('services.airtime.send') }}" class="space-y-4">
                @csrf
                <div>
                    <label for="phone_number" class="block font-medium mb-2">Recipient Phone Number</label>
                    <input type="text" name="phone_number" id="phone_number" value="{{ old('phone_number') }}" required
                        class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm"
                        placeholder="+2348012345678 or 08012345678" />
                </div>
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label for="network" class="block font-medium mb-2">Network</label>
                        <select name="network" id="network" class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm">
                            <option value="MTN">MTN</option>
                            <option value="Airtel">Airtel</option>
                            <option value="GLO">GLO</option>
                            <option value="9mobile">9mobile</option>
                        </select>
                    </div>
                    <div>
                        <label for="amount" class="block font-medium mb-2">Amount (NGN)</label>
                        <input type="number" name="amount" id="amount" min="50" max="50000" step="1" value="{{ old('amount', 100) }}" required
                            class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm" />
                    </div>
                </div>
                <button type="submit" class="btn-secondary">
                    <i class="las la-mobile-alt"></i>
                    <span>Vend Airtime</span>
                </button>
            </form>
        </div>
    </div>

    <div class="grid grid-cols-12 gap-6">
        <div class="box col-span-12 lg:col-span-6 border border-n30">
            <h4 class="h4 bb-dashed pb-4 mb-4">Recent SMS Logs</h4>
            <div class="overflow-x-auto">
                <table class="w-full whitespace-nowrap text-sm">
                    <thead>
                        <tr class="bg-secondary/5">
                            <th class="px-4 py-3 text-start">Sender / To</th>
                            <th class="px-4 py-3 text-start">Message</th>
                            <th class="px-4 py-3 text-start">Cost</th>
                            <th class="px-4 py-3 text-start">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($smsLogs as $log)
                            @php
                                $st = strtolower((string) $log->status);
                                $stClass = match (true) {
                                    in_array($st, ['success', 'sent'], true) => 'bg-[#10B981]/15 text-[#10B981]',
                                    in_array($st, ['queued', 'processed', 'buffered', 'simulated'], true) => 'bg-primary/10 text-primary',
                                    default => 'bg-error/15 text-error',
                                };
                            @endphp
                            <tr class="even:bg-secondary/5">
                                <td class="px-4 py-2.5">
                                    <div class="font-medium">{{ $log->phone_number }}</div>
                                    <div class="text-[11px] text-n100">
                                        <span class="font-semibold text-primary">{{ $log->sender_id ?: $txSender }}</span>
                                        @if ($log->sms_type)
                                            &bull; {{ ucfirst($log->sms_type) }}
                                        @endif
                                    </div>
                                </td>
                                <td class="px-4 py-2.5" title="{{ $log->message }}">{{ \Illuminate\Support\Str::limit($log->message, 30) }}</td>
                                <td class="px-4 py-2.5">₦{{ number_format((float) $log->cost, 2) }}</td>
                                <td class="px-4 py-2.5">
                                    <span class="rounded-full px-3 py-1 text-xs font-medium {{ $stClass }}">{{ $log->status }}</span>
                                    @if ($log->failure_reason)
                                        <div class="text-[11px] text-error max-w-[160px] truncate mt-0.5" title="{{ $log->failure_reason }}">{{ $log->failure_reason }}</div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-4 py-6 text-center text-n100">No SMS logs yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="box col-span-12 lg:col-span-6 border border-n30">
            <h4 class="h4 bb-dashed pb-4 mb-4">Recent Airtime Logs</h4>
            <div class="overflow-x-auto">
                <table class="w-full whitespace-nowrap text-sm">
                    <thead>
                        <tr class="bg-secondary/5">
                            <th class="px-4 py-3 text-start">Phone</th>
                            <th class="px-4 py-3 text-start">Network</th>
                            <th class="px-4 py-3 text-start">Amount</th>
                            <th class="px-4 py-3 text-start">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($airtimeLogs as $log)
                            <tr class="even:bg-secondary/5">
                                <td class="px-4 py-2.5 font-medium">{{ $log->phone_number }}</td>
                                <td class="px-4 py-2.5">{{ $log->network }}</td>
                                <td class="px-4 py-2.5">₦{{ number_format((float) $log->amount, 2) }}</td>
                                <td class="px-4 py-2.5"><span class="rounded-full bg-primary/10 px-3 py-1 text-xs text-primary">{{ $log->status }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-4 py-6 text-center text-n100">No airtime logs yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection

@push('page-js')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const msgInput = document.getElementById('message');
    const counter = document.getElementById('sms-char-counter');
    const rate = @json((float) $smsRate);
    if (!msgInput || !counter) return;

    const update = () => {
        const len = msgInput.value.length;
        const pages = Math.max(1, Math.ceil(len / 160));
        const est = (pages * rate).toFixed(2);
        counter.textContent = `${len} chars · ${pages} page${pages > 1 ? 's' : ''} (₦${est}/recipient)`;
    };
    msgInput.addEventListener('input', update);
    update();
});
</script>
@endpush
