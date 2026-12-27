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

    @if (! empty($recentRejectedSms) && $recentRejectedSms->isNotEmpty())
        <div class="mb-6 rounded-2xl border border-error/40 bg-error/10 px-5 py-4 text-xs text-error space-y-2">
            <div class="flex items-center gap-2 font-semibold text-sm">
                <i class="las la-exclamation-triangle text-lg shrink-0"></i>
                <span>{{ $recentRejectedSms->count() }} SMS delivery failure(s) / carrier rejection(s) in the last 24 hours</span>
            </div>
            <ul class="space-y-1 pl-6 list-disc text-n200 dark:text-slate-200">
                @foreach ($recentRejectedSms as $rej)
                    <li>
                        <strong>{{ $rej->phone_number }}</strong> ({{ $rej->sender_id ?: $txSender }} &bull; {{ $rej->status }})
                        &mdash; {{ $rej->failure_reason ?: 'Carrier rejected delivery (check DND status or promotional 8 AM–8 PM window)' }}
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="grid grid-cols-12 gap-6 mb-6">
        <!-- Send SMS (Single, Multi-Number & CSV Bulk Upload) -->
        <div class="box col-span-12 lg:col-span-6 border border-n30">
            <div class="flex flex-wrap items-center justify-between gap-2 bb-dashed pb-4 mb-4">
                <h4 class="h4">Send Bulk SMS <span class="text-sm font-normal text-n100">(₦{{ number_format($smsRate, 2) }} / 160 chars)</span></h4>
                @if ($client->isAdmin())
                    <span class="rounded-full bg-[#10B981]/15 px-2.5 py-0.5 text-[11px] font-semibold text-[#10B981]">
                        Admin Base Rate
                    </span>
                @endif
            </div>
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

                @php
                    $isScheduledMode = old('send_mode', 'now') === 'scheduled';
                    $defaultScheduleLagos = now()->setTimezone('Africa/Lagos')->addMinutes(30)->format('Y-m-d\TH:i');
                    $minLagosTime = now()->setTimezone('Africa/Lagos')->format('Y-m-d\TH:i');
                @endphp
                <div class="rounded-2xl border border-n30 bg-primary/5 p-3.5 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-xs font-semibold uppercase tracking-wider text-n200">Delivery Timing</span>
                        <div class="flex items-center gap-3 text-xs font-medium">
                            <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                <input type="radio" name="send_mode" value="now" @checked(! $isScheduledMode) />
                                <span>Send Immediately</span>
                            </label>
                            <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                <input type="radio" name="send_mode" value="scheduled" @checked($isScheduledMode) />
                                <span>Schedule for Later</span>
                            </label>
                        </div>
                    </div>

                    <div id="sms-schedule-fields" class="{{ $isScheduledMode ? '' : 'hidden' }} grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                        <div>
                            <label for="scheduled_at" class="block text-xs font-medium mb-1">Send Date &amp; Time</label>
                            <input type="datetime-local" name="scheduled_at" id="scheduled_at"
                                min="{{ $minLagosTime }}"
                                value="{{ old('scheduled_at', $defaultScheduleLagos) }}"
                                class="w-full rounded-2xl border border-n30 bg-n0 px-3 py-2 text-xs" />
                        </div>
                        <div>
                            <label for="timezone" class="block text-xs font-medium mb-1">Timezone</label>
                            <select name="timezone" id="timezone" class="w-full rounded-2xl border border-n30 bg-n0 px-3 py-2 text-xs">
                                <option value="Africa/Lagos" @selected(old('timezone', 'Africa/Lagos') === 'Africa/Lagos')>Africa/Lagos (WAT, UTC+1)</option>
                                <option value="UTC" @selected(old('timezone') === 'UTC')>UTC</option>
                                <option value="Europe/London" @selected(old('timezone') === 'Europe/London')>Europe/London</option>
                                <option value="America/New_York" @selected(old('timezone') === 'America/New_York')>America/New_York</option>
                            </select>
                        </div>
                        <p class="sm:col-span-2 text-[11px] text-n100">
                            Wallet amount is reserved when scheduled and automatically refunded in full if cancelled before send time.
                        </p>
                    </div>
                </div>

                <button type="submit" id="sms-submit-btn" class="btn-primary">
                    <i class="las la-paper-plane"></i>
                    <span id="sms-submit-label">{{ $isScheduledMode ? 'Schedule SMS' : 'Send SMS Now' }}</span>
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

    @if (isset($scheduledSms) && $scheduledSms->isNotEmpty())
        <div class="box border border-n30 mb-6">
            <div class="bb-dashed pb-4 mb-4 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h4 class="h4">Scheduled SMS Queue</h4>
                    <p class="text-xs text-n100 mt-0.5">Timed SMS dispatches run automatically every minute.</p>
                </div>
                <span class="rounded-full bg-primary/10 px-3 py-1 text-xs font-semibold text-primary">
                    {{ $scheduledSms->where('status', 'Scheduled')->count() }} Pending
                </span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full whitespace-nowrap text-sm">
                    <thead>
                        <tr class="bg-secondary/5">
                            <th class="px-4 py-3 text-start">Sender / Recipients</th>
                            <th class="px-4 py-3 text-start">Message</th>
                            <th class="px-4 py-3 text-start">Scheduled For</th>
                            <th class="px-4 py-3 text-start">Reserved</th>
                            <th class="px-4 py-3 text-start">Status</th>
                            <th class="px-4 py-3 text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($scheduledSms as $job)
                            @php
                                $tz = $job->timezone ?: 'Africa/Lagos';
                                $jst = strtolower((string) $job->status);
                                $jClass = match ($jst) {
                                    'sent' => 'bg-[#10B981]/15 text-[#10B981]',
                                    'scheduled', 'processing' => 'bg-primary/15 text-primary',
                                    'partial' => 'bg-[#F59E0B]/15 text-[#B45309]',
                                    'cancelled' => 'bg-n30 text-n200',
                                    default => 'bg-error/15 text-error',
                                };
                            @endphp
                            <tr class="even:bg-secondary/5">
                                <td class="px-4 py-2.5">
                                    <div class="font-semibold text-xs text-primary">{{ $job->sender_id }} &bull; {{ ucfirst($job->sms_type) }}</div>
                                    <div class="text-xs text-n100">{{ $job->recipient_count }} recipient(s)</div>
                                </td>
                                <td class="px-4 py-2.5" title="{{ $job->message }}">{{ \Illuminate\Support\Str::limit($job->message, 38) }}</td>
                                <td class="px-4 py-2.5 text-xs">
                                    <div class="font-medium">{{ optional($job->scheduled_at)->copy()->setTimezone($tz)->format('M d, Y g:i A') }}</div>
                                    <div class="text-[11px] text-n100">{{ $tz }}</div>
                                </td>
                                <td class="px-4 py-2.5 font-semibold">₦{{ number_format((float) $job->reserved_cost, 2) }}</td>
                                <td class="px-4 py-2.5">
                                    <span class="rounded-full px-3 py-1 text-xs font-semibold {{ $jClass }}">{{ $job->status }}</span>
                                    @if (in_array($jst, ['sent', 'partial', 'failed'], true))
                                        <div class="text-[11px] text-n100 mt-0.5">{{ $job->sent_count }} sent / {{ $job->failed_count }} failed</div>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-end">
                                    @if ($job->status === 'Scheduled')
                                        <form method="POST" action="{{ route('services.sms.scheduled.cancel', $job) }}"
                                            data-confirm="Cancel this scheduled SMS and refund ₦{{ number_format((float) $job->reserved_cost, 2) }} back to your wallet?"
                                            data-confirm-title="Cancel Scheduled SMS"
                                            data-confirm-label="Cancel & Refund">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn-error py-1 px-3 text-xs">Cancel &amp; Refund</button>
                                        </form>
                                    @else
                                        <span class="text-xs text-n100">{{ optional($job->dispatched_at)->format('M d, H:i') ?: '—' }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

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

    const schedFields = document.getElementById('sms-schedule-fields');
    const submitLabel = document.getElementById('sms-submit-label');
    const modeRadios = document.querySelectorAll('input[name="send_mode"]');
    modeRadios.forEach((radio) => {
        radio.addEventListener('change', () => {
            const isSched = document.querySelector('input[name="send_mode"]:checked')?.value === 'scheduled';
            if (schedFields) schedFields.classList.toggle('hidden', !isSched);
            if (submitLabel) submitLabel.textContent = isSched ? 'Schedule SMS' : 'Send SMS Now';
        });
    });
});
</script>
@endpush
