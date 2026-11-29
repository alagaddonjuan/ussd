<div class="space-y-6">
    @if ($showAdminMetrics && isset($summary['admin_upstream_cost']))
        <div class="rounded-2xl border border-primary/25 bg-primary/5 p-4 flex flex-wrap items-center justify-between gap-4 text-xs">
            <div class="flex flex-wrap items-center gap-6">
                <div>
                    <span class="text-n100 block">Admin Only — Africa's Talking Cost</span>
                    <strong class="text-sm text-[#F59E0B]">₦{{ number_format($summary['admin_upstream_cost'], 2) }}</strong>
                </div>
                <div>
                    <span class="text-n100 block">Admin Only — Client Billed</span>
                    <strong class="text-sm text-primary">₦{{ number_format($summary['total_cost'], 2) }}</strong>
                </div>
                <div>
                    <span class="text-n100 block">Admin Only — Net Margin</span>
                    <strong class="text-sm text-[#10B981]">₦{{ number_format($summary['admin_net_margin'], 2) }}</strong>
                </div>
            </div>
            <span class="text-[11px] text-n100">Upstream cost &amp; margin never appear in client dashboards or downloaded Excel invoices.</span>
        </div>
    @endif

    <!-- Dashboard Summary KPI Cards (Modeled on August_UssdSessions_Report.xlsx) -->
    <div class="grid grid-cols-12 gap-4">
        <div class="box col-span-12 sm:col-span-6 xl:col-span-2 border border-n30 border-t-2 border-t-[#0878F8]">
            <span class="text-xs font-medium text-n100 block mb-1">Total Sessions</span>
            <h4 class="h4">{{ number_format($summary['total_sessions']) }}</h4>
            <p class="text-[11px] text-n100 mt-1">{{ $period['label'] }}</p>
        </div>

        <div class="box col-span-12 sm:col-span-6 xl:col-span-2 border border-n30 border-t-2 border-t-[#22C7F8]">
            <span class="text-xs font-medium text-n100 block mb-1">Unique Users</span>
            <h4 class="h4">{{ number_format($summary['unique_users']) }}</h4>
            <p class="text-[11px] text-n100 mt-1">Distinct MSISDNs</p>
        </div>

        <div class="box col-span-12 sm:col-span-6 xl:col-span-3 border border-n30 border-t-2 border-t-[#0B3A75]">
            <span class="text-xs font-medium text-n100 block mb-1">Total Adjusted Cost</span>
            <h4 class="h4 text-primary">NGN {{ number_format($summary['total_cost'], 2) }}</h4>
            <p class="text-[11px] text-n100 mt-1">
                AT-Verified: {{ number_format($summary['reconciled_sessions']) }} ({{ '₦'.number_format($summary['reconciled_cost'], 2) }}) &bull; Avg: ₦{{ number_format($summary['avg_cost_per_session'], 2) }}
            </p>
        </div>

        <div class="box col-span-12 sm:col-span-6 xl:col-span-2 border border-n30 border-t-2 border-t-[#10B981]">
            <span class="text-xs font-medium text-n100 block mb-1">Success Rate</span>
            <h4 class="h4 text-[#10B981]">{{ number_format($summary['success_rate'], 1) }}%</h4>
            <p class="text-[11px] text-n100 mt-1">
                {{ number_format($summary['success_count']) }} OK &bull; {{ number_format($summary['incomplete_count'] + $summary['failed_count']) }} dropped
            </p>
        </div>

        <div class="box col-span-12 sm:col-span-12 xl:col-span-3 border border-n30 border-t-2 border-t-[#6D5EF7]">
            <span class="text-xs font-medium text-n100 block mb-1">Remaining Wallet Balance</span>
            <h4 class="h4 {{ $summary['remaining_balance'] < 0 ? 'text-error' : 'text-[#10B981]' }}">
                ₦{{ number_format($summary['remaining_balance'], 2) }}
            </h4>
            <p class="text-[11px] text-n100 mt-1">
                Period Top-Ups ({{ $summary['period_top_up_count'] ?? 0 }}): ₦{{ number_format($summary['period_top_ups'], 2) }}
                @if (!empty($summary['last_top_up']))
                    <br>Last Top-Up: ₦{{ number_format($summary['last_top_up']['amount'], 2) }} ({{ $summary['last_top_up']['date'] }})
                @endif
            </p>
        </div>
    </div>

    @if (($summary['period_top_up_count'] ?? 0) > 1 && !empty($summary['period_top_up_items']))
        <div class="rounded-2xl border border-n30 bg-n0 px-4 py-3 text-xs">
            <div class="font-semibold mb-1.5 text-primary">Credited Top-Ups Included in Period (₦{{ number_format($summary['period_top_ups'], 2) }})</div>
            <div class="flex flex-wrap gap-x-5 gap-y-1 text-[11px] text-n100">
                @foreach ($summary['period_top_up_items'] as $creditItem)
                    <span>
                        <strong>₦{{ number_format($creditItem['credited_amount'], 2) }}</strong>
                        ({{ $creditItem['date'] }} &bull; {{ strtoupper($creditItem['gateway']) }}@if ($creditItem['reference'] !== '') &bull; {{ $creditItem['reference'] }}@endif)
                    </span>
                @endforeach
            </div>
        </div>
    @endif

    @if (($summary['period_maintenance'] ?? 0) > 0 || ($summary['period_sms_spend'] ?? 0) > 0 || ($summary['period_airtime_spend'] ?? 0) > 0 || ($summary['outside_period_ussd_sessions'] ?? 0) > 0)
        <div class="rounded-2xl border border-n30 bg-n0 px-4 py-3 flex flex-wrap items-center justify-between gap-3 text-xs">
            <div class="flex flex-wrap items-center gap-x-5 gap-y-1">
                <span><strong>USSD (Period):</strong> ₦{{ number_format($summary['total_cost'], 2) }}</span>
                @if (($summary['period_maintenance'] ?? 0) > 0)
                    <span><strong>Maintenance Fee:</strong> ₦{{ number_format($summary['period_maintenance'], 2) }}</span>
                @endif
                @if (($summary['period_sms_spend'] ?? 0) + ($summary['period_airtime_spend'] ?? 0) > 0)
                    <span><strong>SMS / Airtime:</strong> ₦{{ number_format($summary['period_sms_spend'] + $summary['period_airtime_spend'], 2) }}</span>
                @endif
                <span><strong>Total Period Deductions:</strong> <strong class="text-primary">₦{{ number_format($summary['total_period_deductions'], 2) }}</strong></span>
                @if (!($period['is_all'] ?? false) && ($summary['outside_period_ussd_sessions'] ?? 0) > 0)
                    <span class="text-[#F59E0B] font-medium">
                        + {{ number_format($summary['outside_period_ussd_sessions']) }} outside-period session(s) (₦{{ number_format($summary['outside_period_ussd_cost'], 2) }}) also reflected in Wallet Balance
                    </span>
                @endif
            </div>
            @if (!($period['is_all'] ?? false) && ($summary['outside_period_ussd_sessions'] ?? 0) > 0 && !empty($fullStatementUrl))
                <a href="{{ $fullStatementUrl }}" class="btn-outline py-1 px-3 text-[11px] whitespace-nowrap">
                    <i class="las la-history"></i> View All Dates (₦{{ number_format($summary['all_time_ussd_cost'], 2) }})
                </a>
            @endif
        </div>
    @endif

    <div class="grid grid-cols-12 gap-6">
        <!-- Top 5 Most Active Phone Numbers -->
        <div class="box col-span-12 lg:col-span-5 border border-n30">
            <div class="bb-dashed pb-3 mb-4 flex items-center justify-between">
                <h5 class="h5">Top 5 Most Active Phone Numbers</h5>
                <span class="text-[11px] text-n100">{{ $summary['service_code'] }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-xs">
                    <thead>
                        <tr class="bg-secondary/5">
                            <th class="px-3 py-2 text-start">Phone Number</th>
                            <th class="px-3 py-2 text-end">Sessions</th>
                            <th class="px-3 py-2 text-end">Total Spend</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($summary['top_numbers'] as $num)
                            <tr class="even:bg-secondary/5">
                                <td class="px-3 py-2 font-mono font-medium">{{ $num['phone_number'] }}</td>
                                <td class="px-3 py-2 text-end font-semibold">{{ number_format($num['session_count']) }}</td>
                                <td class="px-3 py-2 text-end font-semibold text-primary">₦{{ number_format($num['total_spend'], 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-3 py-6 text-center text-n100">No session activity recorded in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if (! empty($summary['carrier_breakdown']))
                <h6 class="h6 mt-6 mb-2">Network / Carrier Distribution</h6>
                <div class="space-y-1.5 text-xs">
                    @foreach ($summary['carrier_breakdown'] as $car)
                        <div class="flex items-center justify-between rounded-xl bg-primary/5 px-3 py-2">
                            <span class="font-medium">{{ $car['carrier'] }}</span>
                            <span>
                                <strong>{{ number_format($car['sessions']) }}</strong> sessions &bull;
                                <strong class="text-primary">₦{{ number_format($car['spend'], 2) }}</strong>
                            </span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <!-- Daily Usage Breakdown -->
        <div class="box col-span-12 lg:col-span-7 border border-n30">
            <div class="bb-dashed pb-3 mb-4 flex items-center justify-between">
                <h5 class="h5">Daily Traffic &amp; Spend Summary</h5>
                <a href="{{ $downloadUrl }}" class="btn-primary py-1.5 px-3 text-xs">
                    <i class="las la-file-excel"></i> Download Excel (.xlsx)
                </a>
            </div>
            <div class="overflow-x-auto max-h-[360px] overflow-y-auto">
                <table class="w-full text-xs">
                    <thead>
                        <tr class="bg-secondary/5">
                            <th class="px-3 py-2 text-start">Date</th>
                            <th class="px-3 py-2 text-end">Sessions</th>
                            <th class="px-3 py-2 text-end">Unique Users</th>
                            <th class="px-3 py-2 text-end">Completed</th>
                            <th class="px-3 py-2 text-end">Cost (NGN)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($summary['daily_breakdown'] as $day)
                            <tr class="even:bg-secondary/5">
                                <td class="px-3 py-2 font-medium">{{ $day['date'] }}</td>
                                <td class="px-3 py-2 text-end">{{ number_format($day['sessions']) }}</td>
                                <td class="px-3 py-2 text-end">{{ number_format($day['unique_users']) }}</td>
                                <td class="px-3 py-2 text-end">{{ number_format($day['success']) }}</td>
                                <td class="px-3 py-2 text-end font-semibold text-primary">₦{{ number_format($day['spend'], 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-3 py-6 text-center text-n100">No daily usage records in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    @if (! empty($summary['hop_funnel']) || ! empty($summary['top_paths']))
        <div class="grid grid-cols-12 gap-6">
            <div class="box col-span-12 lg:col-span-5 border border-n30">
                <div class="bb-dashed pb-3 mb-4 flex items-center justify-between">
                    <h5 class="h5">USSD Session Depth Funnel</h5>
                    <span class="text-[11px] text-n100">Completion vs drop-offs</span>
                </div>
                <div class="space-y-3">
                    @forelse ($summary['hop_funnel'] ?? [] as $step)
                        <div class="rounded-xl border border-n30 bg-primary/5 px-3.5 py-2.5 text-xs">
                            <div class="flex items-center justify-between font-semibold mb-1">
                                <span>{{ $step['label'] }}</span>
                                <span class="text-primary">{{ number_format($step['sessions']) }} sessions ({{ number_format($step['completion_rate'], 1) }}% OK)</span>
                            </div>
                            <div class="flex items-center justify-between text-[11px] text-n100">
                                <span class="text-[#10B981]">Completed: {{ number_format($step['completed']) }}</span>
                                <span class="{{ $step['dropped'] > 0 ? 'text-error' : '' }}">Incomplete / Failed: {{ number_format($step['dropped']) }}</span>
                            </div>
                        </div>
                    @empty
                        <p class="text-xs text-n100">No session hop depth data for this period.</p>
                    @endforelse
                </div>
            </div>

            <div class="box col-span-12 lg:col-span-7 border border-n30">
                <div class="bb-dashed pb-3 mb-4 flex items-center justify-between">
                    <h5 class="h5">Top USSD Menu Paths &amp; Drop-Off Rates</h5>
                    <span class="text-[11px] text-n100">By dialed option string</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead>
                            <tr class="bg-secondary/5">
                                <th class="px-3 py-2 text-start">Menu Path</th>
                                <th class="px-3 py-2 text-end">Sessions</th>
                                <th class="px-3 py-2 text-end">Dropped</th>
                                <th class="px-3 py-2 text-end">Success %</th>
                                <th class="px-3 py-2 text-end">Spend (NGN)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($summary['top_paths'] ?? [] as $p)
                                <tr class="even:bg-secondary/5">
                                    <td class="px-3 py-2 font-mono font-medium">{{ \Illuminate\Support\Str::limit($p['path'], 28) }}</td>
                                    <td class="px-3 py-2 text-end">{{ number_format($p['sessions']) }}</td>
                                    <td class="px-3 py-2 text-end {{ $p['dropped'] > 0 ? 'text-error font-semibold' : 'text-n100' }}">{{ number_format($p['dropped']) }}</td>
                                    <td class="px-3 py-2 text-end font-semibold text-[#10B981]">{{ number_format($p['completion_rate'], 1) }}%</td>
                                    <td class="px-3 py-2 text-end font-semibold text-primary">₦{{ number_format($p['spend'], 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-3 py-6 text-center text-n100">No menu paths recorded in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif

    <!-- Sample Session Data Preview -->
    <div class="box border border-n30">
        <div class="bb-dashed pb-3 mb-4 flex flex-wrap items-center justify-between gap-2">
            <div>
                <h5 class="h5">Session Data Preview (Latest 25 of {{ number_format($summary['total_sessions']) }})</h5>
                <p class="text-[11px] text-n100">The downloadable Excel workbook contains <strong>Dashboard Summary</strong> + all {{ number_format($summary['total_sessions']) }} rows in <strong>Session Data</strong>.</p>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full whitespace-nowrap text-xs">
                <thead>
                    <tr class="bg-secondary/5">
                        <th class="px-3 py-2 text-start">Date</th>
                        <th class="px-3 py-2 text-start">SessionId</th>
                        <th class="px-3 py-2 text-start">Code</th>
                        <th class="px-3 py-2 text-start">Phone</th>
                        <th class="px-3 py-2 text-start">Hops</th>
                        <th class="px-3 py-2 text-start">Duration</th>
                        <th class="px-3 py-2 text-start">Cost</th>
                        <th class="px-3 py-2 text-start">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($summary['sample_sessions'] as $s)
                        <tr class="even:bg-secondary/5">
                            <td class="px-3 py-2 text-n100">{{ optional($s->effectiveTimestamp())->format('F j, Y g:i A') ?? '—' }}</td>
                            <td class="px-3 py-2 font-mono">{{ \Illuminate\Support\Str::limit($s->session_id, 28) }}</td>
                            <td class="px-3 py-2 font-mono">{{ $s->service_code }}</td>
                            <td class="px-3 py-2">{{ $s->phone_number }}</td>
                            <td class="px-3 py-2">{{ $s->hops ?? 1 }}</td>
                            <td class="px-3 py-2">{{ $s->duration_ms !== null ? round($s->duration_ms / 1000).'s' : '—' }}</td>
                            <td class="px-3 py-2 font-semibold">NGN {{ number_format($s->effectiveBilled(), 2) }}</td>
                            <td class="px-3 py-2">{{ $s->status ?: 'Success' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="px-3 py-6 text-center text-n100">No USSD sessions found for this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
