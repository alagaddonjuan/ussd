@extends('layout.main')
@section('title', 'API Keys — ' . config('app.name'))

@section('content')
<div class="main-inner">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 lg:mb-8">
        <div>
            <h2 class="h2">API Keys &amp; IP Whitelist</h2>
            <p class="text-sm text-n100 mt-1">Manage API credentials and allowed server IPs for your account.</p>
        </div>
    </div>

    <div class="grid grid-cols-12 gap-6">
        <div class="box col-span-12 lg:col-span-4 border border-n30">
            <h4 class="h4 bb-dashed pb-4 mb-4">Create New API Key</h4>
            <form method="POST" action="{{ route('keys.store') }}" class="space-y-4">
                @csrf
                <div>
                    <label for="key_name" class="block font-medium mb-2">Key Name</label>
                    <input type="text" name="key_name" id="key_name" required
                        class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm"
                        placeholder="Production Server" />
                </div>
                <div>
                    <label for="whitelisted_ips" class="block font-medium mb-2">Whitelisted IPs (comma-separated, optional)</label>
                    <input type="text" name="whitelisted_ips" id="whitelisted_ips"
                        class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm"
                        placeholder="192.168.1.10, 102.89.10.2" />
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="scopes" class="block font-medium mb-2 text-xs">Permitted Scope</label>
                        <select name="scopes" id="scopes" class="w-full rounded-3xl border border-n30 bg-primary/5 px-3 py-2.5 text-sm">
                            <option value="all">All (SMS + Airtime)</option>
                            <option value="sms">SMS Only</option>
                            <option value="airtime">Airtime Only</option>
                            <option value="sms,airtime">SMS &amp; Airtime</option>
                        </select>
                    </div>
                    <div>
                        <label for="rate_limit_per_min" class="block font-medium mb-2 text-xs">Rate Limit / min</label>
                        <input type="number" name="rate_limit_per_min" id="rate_limit_per_min" min="1" max="10000" value="60"
                            class="w-full rounded-3xl border border-n30 bg-primary/5 px-3 py-2.5 text-sm" />
                    </div>
                </div>
                <button type="submit" class="btn-primary w-full justify-center">Generate Key</button>
            </form>
        </div>

        <div class="box col-span-12 lg:col-span-8 border border-n30">
            <h4 class="h4 bb-dashed pb-4 mb-4">Active API Keys</h4>
            <div class="space-y-4">
                @forelse ($apiKeys as $key)
                    <div class="rounded-xl border border-n30 bg-primary/5 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="font-semibold">{{ $key->key_name }}</p>
                                    <span class="rounded-full bg-primary/10 px-2.5 py-0.5 text-[11px] font-medium text-primary uppercase">{{ $key->scopes ?: 'all' }}</span>
                                    <span class="rounded-full bg-secondary/10 px-2.5 py-0.5 text-[11px] font-medium text-n100">{{ $key->rate_limit_per_min ?? 60 }} req/min</span>
                                </div>
                                <code class="text-xs text-primary break-all">{{ $key->api_key }}</code>
                                <p class="text-[11px] text-n100 mt-1">
                                    Last used:
                                    @if ($key->last_used_at)
                                        {{ $key->last_used_at->diffForHumans() }}@if ($key->last_used_ip) from {{ $key->last_used_ip }}@endif
                                    @else
                                        Never
                                    @endif
                                </p>
                            </div>
                            <form method="POST" action="{{ route('keys.destroy', $key) }}"
                                data-confirm="Revoke API key &ldquo;{{ $key->key_name }}&rdquo;? Any integration using this key will stop working immediately."
                                data-confirm-title="Revoke API Key"
                                data-confirm-label="Revoke Key">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn-error py-1.5 px-4 text-xs">Revoke</button>
                            </form>
                        </div>
                        <form method="POST" action="{{ route('keys.update', $key) }}" class="flex flex-wrap items-center gap-2">
                            @csrf
                            @method('PUT')
                            <input type="text" name="whitelisted_ips" value="{{ $key->whitelisted_ips }}"
                                class="flex-1 min-w-[160px] rounded-3xl border border-n30 bg-n0 px-4 py-2 text-xs"
                                placeholder="Allowed IPs (e.g., 127.0.0.1)" />
                            <select name="scopes" aria-label="Scope for {{ $key->key_name }}"
                                class="rounded-3xl border border-n30 bg-n0 px-3 py-2 text-xs">
                                @php $currentScope = $key->scopes ?: 'all'; @endphp
                                <option value="all" @selected($currentScope === 'all')>Scope: All</option>
                                <option value="sms" @selected($currentScope === 'sms')>Scope: SMS</option>
                                <option value="airtime" @selected($currentScope === 'airtime')>Scope: Airtime</option>
                                <option value="sms,airtime" @selected($currentScope === 'sms,airtime')>Scope: SMS+Airtime</option>
                            </select>
                            <input type="number" name="rate_limit_per_min" min="1" max="10000" value="{{ $key->rate_limit_per_min ?? 60 }}"
                                aria-label="Rate limit for {{ $key->key_name }}"
                                class="w-24 rounded-3xl border border-n30 bg-n0 px-3 py-2 text-xs" title="Requests per minute" />
                            <button type="submit" class="btn-outline py-1.5 px-4 text-xs">Save Settings</button>
                        </form>
                    </div>
                @empty
                    <p class="text-sm text-n100 py-4">No API keys generated yet.</p>
                @endforelse
            </div>
        </div>
    </div>

    <!-- Developer Quickstart & Code Snippets -->
    <div class="box border border-n30 mt-6">
        <div class="bb-dashed mb-4 pb-4 flex flex-wrap items-center justify-between gap-3">
            <div>
                <h4 class="h4">Developer Integration Snippets</h4>
                <p class="text-xs text-n100 mt-1">Connect your application backend or external USSD endpoint to {{ config('app.name') }}.</p>
            </div>
            <div class="flex flex-wrap gap-2" id="api-doc-tabs">
                <button type="button" data-tab="curl" class="btn-primary py-1.5 px-3 text-xs doc-tab-btn">cURL</button>
                <button type="button" data-tab="php" class="btn-outline py-1.5 px-3 text-xs doc-tab-btn">PHP</button>
                <button type="button" data-tab="node" class="btn-outline py-1.5 px-3 text-xs doc-tab-btn">Node.js</button>
                <button type="button" data-tab="python" class="btn-outline py-1.5 px-3 text-xs doc-tab-btn">Python</button>
            </div>
        </div>

        <pre id="doc-code-curl" class="doc-pane rounded-2xl bg-[#0B3A75] text-slate-100 p-4 text-xs font-mono overflow-x-auto"># 1. USSD Callback Test
curl -X POST {{ url('/ussd') }} \
  -H "Content-Type: application/x-www-form-urlencoded" \
  -d "sessionId=SESSION_001&amp;serviceCode={{ $client->ussd_code ?: '*384*23#' }}&amp;phoneNumber=+2348000000000&amp;text="

# 2. Programmatic Bulk SMS API (optional scheduled_at + timezone; sms_type: transactional=QFOURI, promotional=QFOURIPROMO)
curl -X POST {{ url('/api/v1/sms/send') }} \
  -H "X-API-Key: {{ $apiKeys->first()?->api_key ?? 'YOUR_API_KEY' }}" \
  -H "Content-Type: application/json" \
  -d '{"to":"+2348012345678","sms_type":"transactional","message":"Your Q4 OTP is 492018","scheduled_at":"2026-12-28 08:05:00","timezone":"Africa/Lagos"}'

# 3. Programmatic Airtime API
curl -X POST {{ url('/api/v1/airtime/vend') }} \
  -H "X-API-Key: {{ $apiKeys->first()?->api_key ?? 'YOUR_API_KEY' }}" \
  -H "Content-Type: application/json" \
  -d '{"phone_number":"+2348012345678","amount":100,"network":"MTN"}'</pre>

        <pre id="doc-code-php" class="doc-pane hidden rounded-2xl bg-[#0B3A75] text-slate-100 p-4 text-xs font-mono overflow-x-auto">&lt;?php
// External USSD Webhook Handler (set inside USSD Menu Builder API node)
header('Content-Type: text/plain');
$sessionId   = $_POST['sessionId'] ?? '';
$phoneNumber = $_POST['phoneNumber'] ?? '';
$text        = $_POST['text'] ?? '';

echo $text === ''
    ? "CON Welcome to Q4 Services\n1. Check Wallet\n2. Support"
    : "END Request completed for {$phoneNumber}.";</pre>

        <pre id="doc-code-node" class="doc-pane hidden rounded-2xl bg-[#0B3A75] text-slate-100 p-4 text-xs font-mono overflow-x-auto">app.post('/ussd/callback', (req, res) =&gt; {
  const { sessionId, serviceCode, phoneNumber, text } = req.body;
  res.type('text/plain');
  if (!text) return res.send('CON Welcome to Q4 Services\n1. Continue\n2. Support');
  return res.send(`END Processed ${text} for ${phoneNumber}`);
});</pre>

        <pre id="doc-code-python" class="doc-pane hidden rounded-2xl bg-[#0B3A75] text-slate-100 p-4 text-xs font-mono overflow-x-auto">import requests

resp = requests.post("{{ url('/ussd') }}", data={
    "sessionId": "PY_TEST_001",
    "serviceCode": "{{ $client->ussd_code ?: '*384*23#' }}",
    "phoneNumber": "+2348000000000",
    "text": "1"
}, timeout=10)
print(resp.text)</pre>
    </div>

    <div class="box border border-n30 mt-6">
        <div class="bb-dashed mb-4 pb-4 flex flex-wrap items-center justify-between gap-3">
            <div>
                <h4 class="h4">Recent API Request Logs</h4>
                <p class="text-xs text-n100 mt-1">Latest 30 programmatic API calls, IP origins, and HTTP response outcomes.</p>
            </div>
        </div>
        @php $logs = $apiRequestLogs ?? collect(); @endphp
        <div class="overflow-x-auto">
            <table class="w-full whitespace-nowrap text-sm">
                <thead>
                    <tr class="bg-secondary/5">
                        <th class="px-4 py-3 text-start">Time</th>
                        <th class="px-4 py-3 text-start">API Key</th>
                        <th class="px-4 py-3 text-start">Endpoint</th>
                        <th class="px-4 py-3 text-start">IP Address</th>
                        <th class="px-4 py-3 text-end">HTTP Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($logs as $log)
                        @php
                            $badgeClass = $log->status_code < 400
                                ? 'bg-[#10B981]/10 text-[#10B981]'
                                : ($log->status_code === 429 ? 'bg-[#F59E0B]/10 text-[#B45309]' : 'bg-error/10 text-error');
                        @endphp
                        <tr class="even:bg-secondary/5">
                            <td class="px-4 py-2.5 text-xs text-n100">{{ $log->created_at?->format('Y-m-d H:i:s') }}</td>
                            <td class="px-4 py-2.5 font-medium">{{ $log->apiKey?->key_name ?? 'Key #' . $log->api_key_id }}</td>
                            <td class="px-4 py-2.5"><code class="text-xs text-primary">{{ $log->endpoint }}</code></td>
                            <td class="px-4 py-2.5 text-xs">{{ $log->ip_address ?: '—' }}</td>
                            <td class="px-4 py-2.5 text-end">
                                <span class="rounded-full px-2.5 py-0.5 text-xs font-medium {{ $badgeClass }}">{{ $log->status_code }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-6 text-center text-n100">No programmatic API requests logged yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@push('page-js')
<script>
    document.querySelectorAll('.doc-tab-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.doc-tab-btn').forEach((b) => {
                b.classList.remove('btn-primary');
                b.classList.add('btn-outline');
            });
            btn.classList.remove('btn-outline');
            btn.classList.add('btn-primary');

            const target = btn.getAttribute('data-tab');
            document.querySelectorAll('.doc-pane').forEach((p) => p.classList.add('hidden'));
            document.getElementById('doc-code-' + target)?.classList.remove('hidden');
        });
    });
</script>
@endpush
