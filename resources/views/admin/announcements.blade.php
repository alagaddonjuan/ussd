@extends('layout.main')
@section('title', 'Admin Direct SMS & Broadcast — ' . config('app.name'))

@section('content')
<div class="main-inner">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 lg:mb-8">
        <div>
            <h2 class="h2">Admin Direct SMS &amp; Broadcast</h2>
            <p class="text-sm text-n100 mt-1">
                Send SMS directly from the Admin account at wholesale base cost
                (<strong>₦{{ number_format($adminSmsRate, 2) }} / 160 chars</strong>, 0% markup &mdash; customers pay
                <strong>₦{{ number_format($customerDefaultSmsRate, 2) }}</strong> by default) or broadcast email updates to {{ $activeCount }} active client(s).
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2 text-xs">
            <span class="rounded-full bg-primary/10 px-3 py-1.5 font-semibold text-primary">
                Admin Wallet: ₦{{ number_format((float) $admin->token_balance, 2) }}
            </span>
            <a href="{{ route('admin.logs', ['tab' => 'sms']) }}" class="btn-outline py-1.5 px-3 text-xs">
                <i class="las la-sms"></i> View All SMS Logs &amp; DLR
            </a>
        </div>
    </div>

    @if (! $atLive)
        <div class="mb-6 rounded-2xl border border-[#F59E0B]/40 bg-[#F59E0B]/10 px-5 py-3 text-xs text-[#B45309] dark:text-[#FBBF24] flex items-center gap-2.5">
            <i class="las la-info-circle text-lg shrink-0"></i>
            <span>Africa's Talking is currently in <strong>dry-run / sandbox mode</strong>. Live dispatches will be simulated locally until production <code>AT_USERNAME</code>, <code>AT_API_KEY</code>, and <code>AT_DRY_RUN=false</code> are enabled.</span>
        </div>
    @endif

    <div class="grid grid-cols-12 gap-6 mb-6">
        <!-- Admin Direct SMS (₦5.80 Base Cost) -->
        <div class="box col-span-12 lg:col-span-7 border border-n30">
            <div class="flex flex-wrap items-center justify-between gap-2 bb-dashed pb-4 mb-4">
                <h4 class="h4">Admin Direct SMS Dispatch</h4>
                <span class="rounded-full bg-[#10B981]/15 px-3 py-1 text-xs font-semibold text-[#10B981]">
                    Base Rate: ₦{{ number_format($adminSmsRate, 2) }} / page (Tx &amp; Promo)
                </span>
            </div>

            <form method="POST" action="{{ \Illuminate\Support\Facades\Route::has('admin.sms.direct') ? route('admin.sms.direct') : url('/admin/sms/direct') }}" enctype="multipart/form-data" class="space-y-4">
                @csrf
                <div>
                    <label for="admin_sms_type" class="block font-medium mb-2">Sender Category</label>
                    <select name="sms_type" id="admin_sms_type" class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm">
                        <option value="transactional" @selected(old('sms_type', 'transactional') === 'transactional')>
                            Transactional / Alerts — Sender: {{ $txSender }} (₦{{ number_format($adminSmsRate, 2) }}/page)
                        </option>
                        <option value="promotional" @selected(old('sms_type') === 'promotional')>
                            Promotional / Outreach — Sender: {{ $promoSender }} (₦{{ number_format($adminSmsRate, 2) }}/page · 8 AM–8 PM Window)
                        </option>
                    </select>
                </div>

                <div>
                    <label for="admin_to" class="block font-medium mb-2">Recipient Phone Number(s)</label>
                    <input type="text" name="to" id="admin_to" value="{{ old('to') }}"
                        class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm"
                        placeholder="08012345678, +2347034616262 (auto-formatted to +234)" />
                </div>

                <div>
                    <label for="admin_recipients_csv" class="block text-xs font-medium text-n100 mb-1.5">Optional CSV / TXT Recipient List</label>
                    <input type="file" name="recipients_csv" id="admin_recipients_csv" accept=".csv,.txt"
                        class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs" />
                </div>

                <div>
                    <div class="flex items-center justify-between mb-2">
                        <label for="admin_message" class="block font-medium">Message</label>
                        <span id="admin-sms-counter" class="text-xs text-n100">0 chars &bull; 1 page (₦{{ number_format($adminSmsRate, 2) }}/recipient)</span>
                    </div>
                    <textarea name="message" id="admin_message" rows="4" required
                        class="w-full rounded-2xl border border-n30 bg-primary/5 px-4 py-3 text-sm"
                        placeholder="Write your direct SMS content...">{{ old('message') }}</textarea>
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

                    <div id="admin-sms-schedule-fields" class="{{ $isScheduledMode ? '' : 'hidden' }} grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                        <div>
                            <label for="admin_scheduled_at" class="block text-xs font-medium mb-1">Send Date &amp; Time</label>
                            <input type="datetime-local" name="scheduled_at" id="admin_scheduled_at"
                                min="{{ $minLagosTime }}"
                                value="{{ old('scheduled_at', $defaultScheduleLagos) }}"
                                class="w-full rounded-2xl border border-n30 bg-n0 px-3 py-2 text-xs" />
                        </div>
                        <div>
                            <label for="admin_timezone" class="block text-xs font-medium mb-1">Timezone</label>
                            <select name="timezone" id="admin_timezone" class="w-full rounded-2xl border border-n30 bg-n0 px-3 py-2 text-xs">
                                @foreach (['Africa/Lagos' => 'Africa/Lagos (WAT, UTC+1)', 'UTC' => 'UTC', 'Europe/London' => 'Europe/London', 'America/New_York' => 'America/New_York'] as $tzVal => $tzLabel)
                                    <option value="{{ $tzVal }}" @selected(old('timezone', 'Africa/Lagos') === $tzVal)>{{ $tzLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <span class="text-xs text-n100">
                        DLR webhook: <code class="font-mono text-primary">{{ url('/sms/delivery-reports') }}</code>
                    </span>
                    <button type="submit" id="admin-sms-submit-btn" class="btn-primary px-6">
                        <i class="las la-paper-plane"></i>
                        <span>{{ $isScheduledMode ? 'Schedule Admin SMS' : 'Send Direct SMS' }}</span>
                    </button>
                </div>
            </form>
        </div>

        <!-- Platform Email Broadcast -->
        <div class="box col-span-12 lg:col-span-5 border border-n30">
            <h4 class="h4 bb-dashed pb-4 mb-4">Platform Email Broadcast</h4>
            <p class="text-xs text-n100 mb-4">Send an email announcement to all {{ $activeCount }} active client(s).</p>
            <form method="POST" action="{{ route('admin.announcements.send') }}" class="space-y-4">
                @csrf
                <div>
                    <label for="subject" class="block font-medium mb-2">Email Subject</label>
                    <input type="text" name="subject" id="subject" required
                        class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm"
                        placeholder="Scheduled Maintenance / Platform Update" />
                </div>
                <div>
                    <label for="message" class="block font-medium mb-2">Announcement Message</label>
                    <textarea name="message" id="message" rows="8" required
                        class="w-full rounded-2xl border border-n30 bg-primary/5 px-4 py-3 text-sm"
                        placeholder="Write your announcement here..."></textarea>
                </div>
                <button type="submit" class="btn-secondary w-full justify-center">
                    <i class="las la-bullhorn"></i>
                    <span>Send Email Announcement</span>
                </button>
            </form>
        </div>
    </div>

    <div class="box border border-n30">
        <div class="flex flex-wrap items-center justify-between gap-2 bb-dashed pb-4 mb-4">
            <h4 class="h4">Recent Admin Direct SMS Logs</h4>
            <span class="text-xs text-n100">Carrier DLR rejections (<code>Rejected</code> / <code>Failed</code>) update here automatically once Africa's Talking Delivery Reports callback is configured.</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full whitespace-nowrap text-sm">
                <thead>
                    <tr class="bg-secondary/5">
                        <th class="px-4 py-3 text-start">Sender / To</th>
                        <th class="px-4 py-3 text-start">Message</th>
                        <th class="px-4 py-3 text-start">Charged / AT</th>
                        <th class="px-4 py-3 text-start">Status &amp; Feedback</th>
                        <th class="px-4 py-3 text-start">Time</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentDirectSms as $log)
                        @php
                            $st = strtolower((string) $log->status);
                            $badge = match (true) {
                                in_array($st, ['success', 'sent', 'delivered'], true) => 'bg-[#10B981]/15 text-[#10B981]',
                                in_array($st, ['queued', 'processed', 'buffered', 'simulated'], true) => 'bg-primary/10 text-primary',
                                default => 'bg-error/15 text-error',
                            };
                        @endphp
                        <tr class="even:bg-secondary/5">
                            <td class="px-4 py-2.5">
                                <div class="font-medium">{{ $log->phone_number }}</div>
                                <div class="text-[11px] text-primary font-semibold">{{ $log->sender_id ?: $txSender }} &bull; {{ ucfirst($log->sms_type ?: 'transactional') }}</div>
                            </td>
                            <td class="px-4 py-2.5" title="{{ $log->message }}">{{ \Illuminate\Support\Str::limit($log->message, 42) }}</td>
                            <td class="px-4 py-2.5 text-xs">
                                <div class="font-semibold">₦{{ number_format((float) $log->cost, 2) }}</div>
                                <div class="text-n100">AT: ₦{{ number_format((float) ($log->upstream_cost ?? 0), 2) }}</div>
                            </td>
                            <td class="px-4 py-2.5">
                                <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $badge }}">{{ $log->status }}</span>
                                @if ($log->failure_reason)
                                    <div class="text-[11px] text-error max-w-[260px] whitespace-normal mt-0.5">{{ $log->failure_reason }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-xs text-n100">{{ optional($log->created_at)->format('M d, H:i') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-6 text-center text-n100">No direct admin SMS sent yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@push('page-js')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const rate = @json((float) $adminSmsRate);
    const msgInput = document.getElementById('admin_message');
    const counter = document.getElementById('admin-sms-counter');

    if (msgInput && counter) {
        const updateCounter = () => {
            const len = msgInput.value.length;
            const pages = Math.max(1, Math.ceil(len / 160));
            const cost = (pages * rate).toFixed(2);
            counter.textContent = `${len} chars · ${pages} page${pages > 1 ? 's' : ''} (₦${cost}/recipient)`;
        };
        msgInput.addEventListener('input', updateCounter);
        updateCounter();
    }

    const modeRadios = document.querySelectorAll('input[name="send_mode"]');
    const schedFields = document.getElementById('admin-sms-schedule-fields');
    const submitBtn = document.getElementById('admin-sms-submit-btn');

    modeRadios.forEach((radio) => {
        radio.addEventListener('change', function () {
            const isSched = this.value === 'scheduled' && this.checked;
            if (schedFields) {
                schedFields.classList.toggle('hidden', !isSched);
            }
            if (submitBtn) {
                submitBtn.querySelector('span').textContent = isSched ? 'Schedule Admin SMS' : 'Send Direct SMS';
            }
        });
    });
});
</script>
@endpush
