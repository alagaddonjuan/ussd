@extends('layout.main')
@section('title', 'Staff Commissions & HR Policy — ' . config('app.name'))

@section('content')
@php
    $exportParams = array_filter([
        'month' => $period['is_custom'] ? null : $period['month'],
        'date_from' => $period['is_custom'] ? $period['start']->format('Y-m-d') : null,
        'date_to' => $period['is_custom'] ? $period['end']->format('Y-m-d') : null,
    ]);
    $excelUrl = route('admin.commissions.export', $exportParams);
    $csvUrl = route('admin.commissions.export', array_merge($exportParams, ['format' => 'csv']));
    $hrBriefUrl = route('admin.commissions.hr-brief', $exportParams);
    $retainedPct = $platform_totals['total_gross_profit'] > 0
        ? round(($platform_totals['q4_retained_profit'] / $platform_totals['total_gross_profit']) * 100, 1)
        : 100.0;
@endphp
<div class="main-inner">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 lg:mb-8">
        <div>
            <h2 class="h2">Staff Commissions &amp; HR Documentation</h2>
            <p class="text-sm text-n100 mt-1">
                Product Manager pool &amp; Sales Representative commission ledger for <strong>{{ $period['label'] }}</strong> ({{ $quarter_label }}) &mdash; house/admin accounts excluded.
            </p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ $hrBriefUrl }}" class="btn-primary py-2 px-4 text-xs">
                <i class="las la-file-contract text-base"></i> Printable HR Policy &amp; Statement
            </a>
            <a href="{{ $excelUrl }}" class="btn-secondary py-2 px-4 text-xs">
                <i class="las la-file-excel text-base"></i> HR Excel (.xlsx)
            </a>
            <a href="{{ $csvUrl }}" class="btn-outline py-2 px-4 text-xs">
                <i class="las la-file-csv text-base"></i> CSV
            </a>
        </div>
    </div>

    <!-- Period Selector -->
    <div class="box border border-n30 mb-6">
        <form method="GET" action="{{ route('admin.commissions') }}" class="grid grid-cols-12 gap-3 items-end">
            <div class="col-span-12 md:col-span-4">
                <label for="comm_month" class="block text-xs font-medium mb-1">Payroll Month</label>
                <select name="month" id="comm_month" class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs">
                    @foreach ($months as $m)
                        <option value="{{ $m['value'] }}" @selected(!$period['is_custom'] && $period['month'] === $m['value'])>{{ $m['label'] }}</option>
                    @endforeach
                    <option value="all" @selected(!$period['is_custom'] && ($period['is_all'] ?? false))>All Recorded Dates</option>
                </select>
            </div>
            <div class="col-span-6 md:col-span-3">
                <label for="comm_date_from" class="block text-xs font-medium mb-1">From Date (Optional)</label>
                <input type="date" name="comm_date_from" id="comm_date_from" value="{{ $period['is_custom'] ? $period['start']->format('Y-m-d') : '' }}"
                    class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs" />
            </div>
            <div class="col-span-6 md:col-span-3">
                <label for="comm_date_to" class="block text-xs font-medium mb-1">To Date</label>
                <input type="date" name="comm_date_to" id="comm_date_to" value="{{ $period['is_custom'] ? $period['end']->format('Y-m-d') : '' }}"
                    class="w-full rounded-2xl border border-n30 bg-primary/5 px-3 py-2 text-xs" />
            </div>
            <div class="col-span-12 md:col-span-2">
                <button type="submit" class="btn-secondary w-full justify-center py-2 px-3 text-xs">Recalculate</button>
            </div>
        </form>
    </div>

    <!-- Platform Economics KPI Cards -->
    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4 mb-6">
        <div class="box border border-n30 flex flex-col justify-between">
            <div>
                <span class="text-xs font-semibold uppercase tracking-wider text-n100">Platform Gross Profit</span>
                <h3 class="text-2xl font-bold text-primary mt-1">₦{{ number_format($platform_totals['total_gross_profit'], 2) }}</h3>
            </div>
            <p class="text-[11px] text-n100 mt-2">
                Maint: ₦{{ number_format($platform_totals['maintenance_collected'], 2) }} &bull;
                USSD Margin: ₦{{ number_format($platform_totals['ussd_net_margin'], 2) }} &bull;
                SMS Margin: ₦{{ number_format($platform_totals['sms_net_margin'], 2) }}
            </p>
        </div>
        <div class="box border border-[#6D5EF7]/30 flex flex-col justify-between">
            <div>
                <span class="text-xs font-semibold uppercase tracking-wider text-[#6D5EF7]">Product Manager Pool</span>
                <h3 class="text-2xl font-bold text-[#6D5EF7] mt-1">₦{{ number_format($platform_totals['pm_total_commissions'], 2) }}</h3>
            </div>
            <p class="text-[11px] text-n100 mt-2">
                Total Payroll (incl. Base): ₦{{ number_format($platform_totals['pm_total_payroll'], 2) }} &bull;
                {{ $platform_totals['new_launches_count'] }} launch(es)
            </p>
        </div>
        <div class="box border border-[#0878F8]/30 flex flex-col justify-between">
            <div>
                <span class="text-xs font-semibold uppercase tracking-wider text-[#0878F8]">Sales Reps Commissions</span>
                <h3 class="text-2xl font-bold text-[#0878F8] mt-1">₦{{ number_format($platform_totals['sales_total_commissions'], 2) }}</h3>
            </div>
            <p class="text-[11px] text-n100 mt-2">
                Total Payroll (incl. Base): ₦{{ number_format($platform_totals['sales_total_payroll'], 2) }} &bull;
                {{ $sales_reps->count() }} rep(s)
            </p>
        </div>
        <div class="box border border-[#10B981]/30 flex flex-col justify-between">
            <div>
                <span class="text-xs font-semibold uppercase tracking-wider text-[#10B981]">Q4 Net Retained Profit</span>
                <h3 class="text-2xl font-bold text-[#10B981] mt-1">₦{{ number_format($platform_totals['q4_retained_profit'], 2) }}</h3>
            </div>
            <p class="text-[11px] text-n100 mt-2">
                Retaining <strong>{{ $retainedPct }}%</strong> of gross profit after all commissions
            </p>
        </div>
    </div>

    <!-- SIDE-BY-SIDE: Product Manager vs Sales Representatives -->
    <div class="grid grid-cols-1 xl:grid-cols-2 gap-6 mb-6">
        <!-- Product Manager Compensation -->
        <div class="box border border-n30 flex flex-col">
            <div class="flex flex-wrap items-center justify-between gap-2 bb-dashed pb-4 mb-4">
                <div>
                    <h4 class="h4">1. Product Manager Compensation</h4>
                    <p class="text-xs text-n100 mt-0.5">
                        Platform-wide: {{ $setting->pm_ussd_margin_pct }}% USSD Margin + {{ $setting->pm_maintenance_pct }}% Maint. + ₦{{ number_format($setting->pm_go_live_bonus, 0) }}/launch ({{ $setting->pm_sms_margin_pct }}% SMS)
                    </p>
                </div>
                <span class="rounded-full bg-[#6D5EF7]/15 px-3 py-1 text-xs font-semibold text-[#6D5EF7] shrink-0">Product Lead</span>
            </div>

            <div class="space-y-4">
                @foreach ($pm_summaries as $pm)
                    <div class="rounded-2xl border border-n30 bg-primary/5 p-4 space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h5 class="font-bold text-base">{{ $pm['name'] }}</h5>
                                <p class="text-xs text-n100">
                                    Overseeing {{ $pm['active_clients_count'] }}/{{ $pm['clients_count'] }} client(s) &bull;
                                    {{ $pm['new_launches_count'] }} new launch(es) this period
                                </p>
                            </div>
                            <div class="text-end">
                                <div class="text-lg font-extrabold text-[#6D5EF7]">₦{{ number_format($pm['total_payout'], 2) }}</div>
                                <div class="text-[11px] text-n100">Var: ₦{{ number_format($pm['total_commission'], 2) }} + Base: ₦{{ number_format($pm['base_salary'], 2) }}</div>
                            </div>
                        </div>

                        <div class="grid grid-cols-2 md:grid-cols-4 gap-2 text-xs">
                            <div class="rounded-xl bg-n0 dark:bg-bg3 p-2.5 border border-n30">
                                <div class="text-n100">USSD ({{ $setting->pm_ussd_margin_pct }}%)</div>
                                <div class="font-bold mt-0.5">₦{{ number_format($pm['ussd_commission'], 2) }}</div>
                            </div>
                            <div class="rounded-xl bg-n0 dark:bg-bg3 p-2.5 border border-n30">
                                <div class="text-n100">Maint ({{ $setting->pm_maintenance_pct }}%)</div>
                                <div class="font-bold mt-0.5">₦{{ number_format($pm['maintenance_commission'], 2) }}</div>
                            </div>
                            <div class="rounded-xl bg-n0 dark:bg-bg3 p-2.5 border border-n30">
                                <div class="text-n100">Go-Live Bonus</div>
                                <div class="font-bold mt-0.5">₦{{ number_format($pm['bonus_amount'], 2) }}</div>
                            </div>
                            <div class="rounded-xl bg-n0 dark:bg-bg3 p-2.5 border border-n30">
                                <div class="text-n100">SLA Risk ({{ $setting->pm_sla_penalty_pct }}%)</div>
                                <div class="font-bold text-[#B45309] mt-0.5">-₦{{ number_format($pm['potential_sla_deduction'], 2) }}</div>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        <!-- Sales Representatives Compensation -->
        <div class="box border border-n30 flex flex-col">
            <div class="flex flex-wrap items-center justify-between gap-2 bb-dashed pb-4 mb-4">
                <div>
                    <h4 class="h4">2. Sales Representatives Compensation</h4>
                    <p class="text-xs text-n100 mt-0.5">
                        {{ $setting->sales_month1_maintenance_pct }}% M1 Maint &bull; {{ $setting->sales_recurring_maintenance_pct }}% {{ $setting->sales_post_trail_factor >= 100 ? 'Lifetime Maint' : 'M2–M'.$setting->sales_trail_months }} &bull; {{ $setting->sales_ussd_margin_pct }}% USSD Margin &bull; {{ $setting->sales_sms_margin_pct }}% SMS (Active Only)
                    </p>
                </div>
                <span class="rounded-full bg-[#0878F8]/15 px-3 py-1 text-xs font-semibold text-[#0878F8] shrink-0">Sales &amp; BD</span>
            </div>

            <div class="space-y-4">
                @forelse ($sales_summaries as $rep)
                    <div class="rounded-2xl border border-n30 bg-secondary/5 p-4 space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <h5 class="font-bold text-base">{{ $rep['name'] }}</h5>
                                    @if ($rep['quota_qualified'])
                                        <span class="rounded-full bg-[#10B981]/15 px-2.5 py-0.5 text-[11px] font-semibold text-[#10B981]">
                                            {{ $quarter_label }} Quota Hit ({{ $rep['quarter_launches'] }}/{{ $rep['quota_threshold'] }})
                                        </span>
                                    @else
                                        <span class="rounded-full bg-n30/60 px-2.5 py-0.5 text-[11px] font-medium text-n200">
                                            {{ $quarter_label }} Launches: {{ $rep['quarter_launches'] }}/{{ $rep['quota_threshold'] }}
                                        </span>
                                    @endif
                                </div>
                                <p class="text-xs text-n100 mt-0.5">
                                    {{ $rep['active_clients_count'] }}/{{ $rep['clients_count'] }} assigned client(s) &bull;
                                    Q4 Retained from Portfolio: ₦{{ number_format($rep['q4_retained_profit'], 2) }}
                                </p>
                            </div>
                            <div class="text-end">
                                <div class="text-lg font-extrabold text-[#0878F8]">₦{{ number_format($rep['total_payout'], 2) }}</div>
                                <div class="text-[11px] text-n100">Comm: ₦{{ number_format($rep['total_commission'], 2) }} + Base: ₦{{ number_format($rep['base_salary'], 2) }}</div>
                            </div>
                        </div>

                        <div class="grid grid-cols-2 md:grid-cols-4 gap-2 text-xs">
                            <div class="rounded-xl bg-n0 dark:bg-bg3 p-2.5 border border-n30">
                                <div class="text-n100">Maint. Comm</div>
                                <div class="font-bold mt-0.5">₦{{ number_format($rep['maintenance_commission'], 2) }}</div>
                            </div>
                            <div class="rounded-xl bg-n0 dark:bg-bg3 p-2.5 border border-n30">
                                <div class="text-n100">USSD ({{ $setting->sales_ussd_margin_pct }}%)</div>
                                <div class="font-bold mt-0.5">₦{{ number_format($rep['ussd_commission'], 2) }}</div>
                            </div>
                            <div class="rounded-xl bg-n0 dark:bg-bg3 p-2.5 border border-n30">
                                <div class="text-n100">SMS ({{ $setting->sales_sms_margin_pct }}%)</div>
                                <div class="font-bold mt-0.5">₦{{ number_format($rep['sms_commission'], 2) }}</div>
                            </div>
                            <div class="rounded-xl bg-n0 dark:bg-bg3 p-2.5 border border-n30">
                                <div class="text-n100">Quarter Bonus</div>
                                <div class="font-bold text-[#10B981] mt-0.5">₦{{ number_format($rep['bonus_amount'], 2) }}</div>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="rounded-2xl border border-dashed border-n30 p-6 text-center text-xs text-n100">
                        No Sales Representatives added yet. Add your Sales Reps in the <strong>Staff Roster</strong> section below and tag them to clients to compute individual payouts.
                    </div>
                @endforelse
            </div>
        </div>
    </div>

    <!-- Client-by-Client Attribution & Margin Ledger -->
    <div class="box border border-n30 mb-6">
        <div class="flex flex-wrap items-center justify-between gap-4 bb-dashed pb-4 mb-4">
            <div>
                <h4 class="h4">Client Attribution &amp; Earnings Ledger</h4>
                <p class="text-xs text-n100 mt-0.5">Reconciled and active client margins driving both Product Manager and Sales Rep commissions.</p>
            </div>
            <form method="POST" action="{{ route('admin.commissions.payouts.store') }}" class="flex flex-wrap items-center gap-3">
                @csrf
                <input type="hidden" name="month" value="{{ ($period['is_all'] ?? false) ? now()->format('Y-m') : $period['month'] }}" />
                <label class="inline-flex items-center gap-1.5 text-xs cursor-pointer">
                    <input type="checkbox" name="apply_sla_penalty" value="1" />
                    <span>Apply PM SLA Deduction ({{ $setting->pm_sla_penalty_pct }}%)</span>
                </label>
                <input type="text" name="reference_note" placeholder="Optional HR payroll memo"
                    class="w-48 rounded-xl border border-n30 bg-primary/5 px-3 py-1.5 text-xs" />
                <button type="submit" class="btn-primary py-2 px-4 text-xs">
                    <i class="las la-lock"></i> Approve &amp; Lock HR Statements ({{ $period['month'] }})
                </button>
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full whitespace-nowrap text-xs">
                <thead>
                    <tr class="bg-secondary/5">
                        <th class="px-3 py-2.5 text-start">Client / Tier</th>
                        <th class="px-3 py-2.5 text-start">Cycle</th>
                        <th class="px-3 py-2.5 text-start">Sales Rep</th>
                        <th class="px-3 py-2.5 text-start">Maint. Paid</th>
                        <th class="px-3 py-2.5 text-start">USSD Margin</th>
                        <th class="px-3 py-2.5 text-start">SMS Margin</th>
                        <th class="px-3 py-2.5 text-start">Sales Cut</th>
                        <th class="px-3 py-2.5 text-start">PM Cut</th>
                        <th class="px-3 py-2.5 text-start">Q4 Retained</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($client_rows as $cr)
                        <tr class="even:bg-secondary/5">
                            <td class="px-3 py-2.5">
                                <div class="font-semibold text-sm">{{ $cr['client_name'] }}</div>
                                <div class="text-[11px] text-n100">{{ $cr['ussd_code'] }} &bull; {{ $cr['tier_name'] }} ({{ $cr['multiplier'] }}x)</div>
                            </td>
                            <td class="px-3 py-2.5">
                                <span class="rounded-full bg-primary/10 px-2.5 py-0.5 font-semibold text-primary">{{ $cr['cycle_label'] }}</span>
                                @if ($cr['is_new_launch'])
                                    <div class="text-[10px] text-[#10B981] font-semibold mt-0.5">New Live Launch</div>
                                @endif
                            </td>
                            <td class="px-3 py-2.5">{{ $cr['sales_rep_name'] }}</td>
                            <td class="px-3 py-2.5 font-medium">₦{{ number_format($cr['maintenance_collected'], 2) }}</td>
                            <td class="px-3 py-2.5">
                                <div class="font-semibold">₦{{ number_format($cr['ussd_net_margin'], 2) }}</div>
                                <div class="text-[10px] text-n100">{{ $cr['ussd_sessions'] }} sess (Billed ₦{{ number_format($cr['ussd_billed'], 0) }})</div>
                            </td>
                            <td class="px-3 py-2.5">
                                <div class="font-medium">₦{{ number_format($cr['sms_net_margin'], 2) }}</div>
                                <div class="text-[10px] text-n100">{{ $cr['sms_count'] }} SMS</div>
                            </td>
                            <td class="px-3 py-2.5 font-bold text-[#0878F8]">₦{{ number_format($cr['sales_total_comm'], 2) }}</td>
                            <td class="px-3 py-2.5 font-bold text-[#6D5EF7]">
                                ₦{{ number_format($cr['pm_total_comm'], 2) }}
                                @if ($cr['pm_go_live_bonus'] > 0)
                                    <div class="text-[10px] text-[#10B981]">incl. ₦{{ number_format($cr['pm_go_live_bonus'], 0) }} SLA bonus</div>
                                @endif
                            </td>
                            <td class="px-3 py-2.5 font-bold text-[#10B981]">₦{{ number_format($cr['q4_retained_profit'], 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="px-4 py-6 text-center text-n100">No non-admin client accounts found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- Quick Client Attribution & External/Perfex Maintenance Recorder -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
        <div class="box border border-n30 flex flex-col">
            <h4 class="h4 bb-dashed pb-3 mb-4">Assign Client to Sales Rep / Go-Live Date</h4>
            <p class="text-[11px] text-n100 mb-4">Tag each onboarding client to the closing Sales Rep and their USSD launch date to track Month 1 vs. recurring commissions automatically.</p>
            <form method="POST" action="{{ route('admin.commissions.assign-clients') }}" class="flex flex-col flex-1 justify-between gap-4">
                @csrf
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label for="assign_client_id" class="block text-xs font-medium mb-1">Client Account</label>
                        <select id="assign_client_id" name="client_id" required class="w-full rounded-xl border border-n30 bg-primary/5 px-3 py-2 text-xs">
                            @foreach ($clients as $c)
                                <option value="{{ $c->id }}">{{ $c->name }} {{ $c->ussd_code ? "({$c->ussd_code})" : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="assign_sales_rep_id" class="block text-xs font-medium mb-1">Sales Representative</label>
                        <select id="assign_sales_rep_id" name="sales_rep_id" class="w-full rounded-xl border border-n30 bg-primary/5 px-3 py-2 text-xs">
                            <option value="">House / Unassigned</option>
                            @foreach ($sales_reps as $sr)
                                <option value="{{ $sr->id }}">{{ $sr->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="assign_pm_id" class="block text-xs font-medium mb-1">Product Manager Override</label>
                        <select id="assign_pm_id" name="product_manager_id" class="w-full rounded-xl border border-n30 bg-primary/5 px-3 py-2 text-xs">
                            <option value="">Default Platform PM Pool</option>
                            @foreach ($product_managers as $pm)
                                <option value="{{ $pm->id }}">{{ $pm->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="assign_go_live_at" class="block text-xs font-medium mb-1">Go-Live Date</label>
                        <input id="assign_go_live_at" type="date" name="go_live_at" value="{{ now()->format('Y-m-d') }}"
                            class="w-full rounded-xl border border-n30 bg-primary/5 px-3 py-2 text-xs" />
                    </div>
                </div>
                <button type="submit" class="btn-primary w-full justify-center py-2.5 px-4 text-xs">Save Client Attribution</button>
            </form>
        </div>

        <div class="box border border-n30 flex flex-col">
            <h4 class="h4 bb-dashed pb-3 mb-4">Record Settled Maintenance (Perfex / Bank Transfer)</h4>
            <p class="text-[11px] text-n100 mb-4">Wallet maintenance deductions are counted automatically; use this when a client settles their ₦159,500 fee via Perfex CRM invoice or direct bank transfer.</p>
            <form method="POST" action="{{ route('admin.commissions.maintenance.store') }}" class="flex flex-col flex-1 justify-between gap-4">
                @csrf
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label for="maint_client_id" class="block text-xs font-medium mb-1">Client Account</label>
                        <select id="maint_client_id" name="client_id" required class="w-full rounded-xl border border-n30 bg-secondary/5 px-3 py-2 text-xs">
                            @foreach ($clients as $c)
                                <option value="{{ $c->id }}">{{ $c->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="maint_period_month" class="block text-xs font-medium mb-1">Billing Month</label>
                        <input id="maint_period_month" type="month" name="period_month" value="{{ ($period['is_all'] ?? false) ? now()->format('Y-m') : $period['month'] }}" required
                            class="w-full rounded-xl border border-n30 bg-secondary/5 px-3 py-2 text-xs" />
                    </div>
                    <div>
                        <label for="maint_amount" class="block text-xs font-medium mb-1">Settled Amount (₦)</label>
                        <input id="maint_amount" type="number" step="0.01" min="1" name="amount" value="159500" required
                            class="w-full rounded-xl border border-n30 bg-secondary/5 px-3 py-2 text-xs" />
                    </div>
                    <div>
                        <label for="maint_source" class="block text-xs font-medium mb-1">Payment Source</label>
                        <select id="maint_source" name="source" class="w-full rounded-xl border border-n30 bg-secondary/5 px-3 py-2 text-xs">
                            <option value="perfex">Perfex Invoice</option>
                            <option value="transfer">Bank Transfer</option>
                        </select>
                    </div>
                    <div class="md:col-span-2">
                        <label for="maint_reference" class="block text-xs font-medium mb-1">Invoice / Receipt Reference</label>
                        <input id="maint_reference" type="text" name="reference" placeholder="e.g. Q4-INV-00012 or Bank Transfer Ref"
                            class="w-full rounded-xl border border-n30 bg-secondary/5 px-3 py-2 text-xs" />
                    </div>
                </div>
                <button type="submit" class="btn-secondary w-full justify-center py-2.5 px-4 text-xs">Record Paid Maintenance</button>
            </form>
        </div>
    </div>

    <!-- Staff Roster & Editable Policy Settings -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
        <!-- Staff Roster -->
        <div class="box border border-n30 space-y-4">
            <h4 class="h4 bb-dashed pb-3">Staff Roster (Product Manager &amp; Sales Reps)</h4>
            <form method="POST" action="{{ route('admin.commissions.staff.store') }}" class="rounded-2xl border border-n30 bg-primary/5 p-4 space-y-3">
                @csrf
                <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                    <div>
                        <label for="staff_name" class="block text-xs font-medium mb-1">Staff Name</label>
                        <input id="staff_name" type="text" name="name" required placeholder="Adaeze O."
                            class="w-full rounded-xl border border-n30 bg-n0 px-3 py-2 text-xs" />
                    </div>
                    <div>
                        <label for="staff_role" class="block text-xs font-medium mb-1">Role</label>
                        <select id="staff_role" name="role" required class="w-full rounded-xl border border-n30 bg-n0 px-3 py-2 text-xs">
                            <option value="sales_rep">Sales Rep</option>
                            <option value="product_manager">Product Manager</option>
                        </select>
                    </div>
                    <div>
                        <label for="staff_base_salary" class="block text-xs font-medium mb-1">Base Salary (₦)</label>
                        <input id="staff_base_salary" type="number" step="100" min="0" name="base_salary" value="0"
                            class="w-full rounded-xl border border-n30 bg-n0 px-3 py-2 text-xs" />
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label for="staff_email" class="block text-xs font-medium mb-1">Work Email</label>
                        <input id="staff_email" type="email" name="email" placeholder="staff@q4iltd.com"
                            class="w-full rounded-xl border border-n30 bg-n0 px-3 py-2 text-xs" />
                    </div>
                    <div>
                        <label for="staff_phone" class="block text-xs font-medium mb-1">Phone Number</label>
                        <input id="staff_phone" type="text" name="phone" placeholder="08012345678"
                            class="w-full rounded-xl border border-n30 bg-n0 px-3 py-2 text-xs" />
                    </div>
                </div>
                <button type="submit" class="btn-primary w-full justify-center py-2.5 px-4 text-xs">Add Staff Member</button>
            </form>

            <div class="space-y-2.5">
                @forelse ($staff_members as $sm)
                    <div class="rounded-xl border border-n30 p-3 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="font-bold text-sm">{{ $sm->name }}</span>
                                <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold {{ $sm->isProductManager() ? 'bg-[#6D5EF7]/15 text-[#6D5EF7]' : 'bg-[#0878F8]/15 text-[#0878F8]' }}">
                                    {{ $sm->roleLabel() }}
                                </span>
                            </div>
                            <div class="text-n100 mt-0.5">
                                Base: ₦{{ number_format($sm->base_salary, 2) }}
                                @if ($sm->email) &bull; {{ $sm->email }} @endif
                                @if ($sm->phone) &bull; {{ $sm->phone }} @endif
                            </div>
                        </div>
                        <form method="POST" action="{{ route('admin.commissions.staff.destroy', $sm) }}"
                            data-confirm="Remove {{ $sm->name }} from the commission roster? Clients assigned to them will revert to House / Unassigned."
                            data-confirm-title="Remove Staff Member"
                            data-confirm-label="Remove">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn-error py-1 px-2.5 text-[11px]">Remove</button>
                        </form>
                    </div>
                @empty
                    <p class="text-xs text-n100 text-center py-4">No staff members configured yet.</p>
                @endforelse
            </div>
        </div>

        <!-- Configurable Commission Rates (HR Policy Engine) -->
        <div class="box border border-n30 flex flex-col">
            <h4 class="h4 bb-dashed pb-3 mb-4">HR Commission Policy Rules (%)</h4>
            <form method="POST" action="{{ route('admin.commissions.settings.update') }}" class="flex flex-col flex-1 justify-between gap-4 text-xs">
                @csrf
                <div class="space-y-4">
                    <div>
                        <div class="font-semibold text-[#0878F8] mb-2">Sales Representative Rates</div>
                        <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
                            <div>
                                <label class="block mb-1 font-medium">M1 Maint (%)</label>
                                <input type="number" step="0.1" min="0" max="100" name="sales_month1_maintenance_pct" value="{{ $setting->sales_month1_maintenance_pct }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                            <div>
                                <label class="block mb-1 font-medium">M2+ Maint (%)</label>
                                <input type="number" step="0.1" min="0" max="100" name="sales_recurring_maintenance_pct" value="{{ $setting->sales_recurring_maintenance_pct }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                            <div>
                                <label class="block mb-1 font-medium">USSD Margin (%)</label>
                                <input type="number" step="0.1" min="0" max="100" name="sales_ussd_margin_pct" value="{{ $setting->sales_ussd_margin_pct }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                            <div>
                                <label class="block mb-1 font-medium">SMS Margin (%)</label>
                                <input type="number" step="0.1" min="0" max="100" name="sales_sms_margin_pct" value="{{ $setting->sales_sms_margin_pct }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                            <div>
                                <label class="block mb-1 font-medium">Trail Months</label>
                                <input type="number" min="1" max="120" name="sales_trail_months" value="{{ $setting->sales_trail_months }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                            <div>
                                <label class="block mb-1 font-medium">Post-Trail Rate (%)</label>
                                <input type="number" step="1" min="0" max="100" name="sales_post_trail_factor" value="{{ $setting->sales_post_trail_factor }}" required title="100% = No post-trail cut (lifetime active rate)" class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                            <div>
                                <label class="block mb-1 font-medium">Quota Clients</label>
                                <input type="number" min="1" max="100" name="sales_quarterly_threshold" value="{{ $setting->sales_quarterly_threshold }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                            <div>
                                <label class="block mb-1 font-medium">Quota Bonus (₦)</label>
                                <input type="number" step="1000" min="0" name="sales_quarterly_bonus" value="{{ $setting->sales_quarterly_bonus }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-n30">
                        <div class="font-semibold text-[#6D5EF7] mb-2">Product Manager Pool Rates</div>
                        <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-3">
                            <div>
                                <label class="block mb-1 font-medium">PM USSD (%)</label>
                                <input type="number" step="0.1" min="0" max="100" name="pm_ussd_margin_pct" value="{{ $setting->pm_ussd_margin_pct }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                            <div>
                                <label class="block mb-1 font-medium">PM Maint (%)</label>
                                <input type="number" step="0.1" min="0" max="100" name="pm_maintenance_pct" value="{{ $setting->pm_maintenance_pct }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                            <div>
                                <label class="block mb-1 font-medium">PM SMS (%)</label>
                                <input type="number" step="0.1" min="0" max="100" name="pm_sms_margin_pct" value="{{ $setting->pm_sms_margin_pct }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                            <div>
                                <label class="block mb-1 font-medium">Go-Live Bonus (₦)</label>
                                <input type="number" step="500" min="0" name="pm_go_live_bonus" value="{{ $setting->pm_go_live_bonus }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                        </div>
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-3 items-center">
                            <div>
                                <label class="block mb-1 font-medium">SLA Penalty (%)</label>
                                <input type="number" step="1" min="0" max="100" name="pm_sla_penalty_pct" value="{{ $setting->pm_sla_penalty_pct }}" required class="w-full rounded-xl border border-n30 bg-primary/5 px-2.5 py-2" />
                            </div>
                            <div class="md:col-span-2 md:pt-4">
                                <label class="flex items-center gap-2.5 rounded-xl border border-n30 bg-primary/5 px-3 py-2 cursor-pointer">
                                    <input type="checkbox" name="only_reconciled_ussd" value="1" @checked($setting->only_reconciled_ussd) class="shrink-0" />
                                    <span class="leading-tight">Strict Mode: Only count CSV/event-reconciled USSD sessions</span>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <button type="submit" class="btn-secondary w-full justify-center py-2.5 px-4 text-xs">Save Commission Policy Rules</button>
            </form>
        </div>
    </div>

    <!-- Approved HR Payroll History -->
    <div class="box border border-n30">
        <div class="flex flex-wrap items-center justify-between gap-2 bb-dashed pb-3 mb-4">
            <h4 class="h4">Approved HR Payroll Ledger ({{ $period['month'] }})</h4>
            <span class="text-xs text-n100">Locked historical records for HR filing and disbursement tracking.</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full whitespace-nowrap text-xs">
                <thead>
                    <tr class="bg-secondary/5">
                        <th class="px-3 py-2.5 text-start">Staff Member</th>
                        <th class="px-3 py-2.5 text-start">Role</th>
                        <th class="px-3 py-2.5 text-start">Base Salary</th>
                        <th class="px-3 py-2.5 text-start">Maint / USSD / SMS</th>
                        <th class="px-3 py-2.5 text-start">Bonus</th>
                        <th class="px-3 py-2.5 text-start">SLA Ded.</th>
                        <th class="px-3 py-2.5 text-start">Total Payable</th>
                        <th class="px-3 py-2.5 text-start">Status</th>
                        <th class="px-3 py-2.5 text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($approved_payouts as $payout)
                        <tr class="even:bg-secondary/5">
                            <td class="px-3 py-2.5 font-semibold">{{ $payout->staff_name }}</td>
                            <td class="px-3 py-2.5">{{ $payout->role === 'product_manager' ? 'Product Manager' : 'Sales Rep' }}</td>
                            <td class="px-3 py-2.5">₦{{ number_format($payout->base_salary, 2) }}</td>
                            <td class="px-3 py-2.5">₦{{ number_format($payout->maintenance_commission, 2) }} / ₦{{ number_format($payout->ussd_commission, 2) }} / ₦{{ number_format($payout->sms_commission, 2) }}</td>
                            <td class="px-3 py-2.5">₦{{ number_format($payout->bonus_amount, 2) }}</td>
                            <td class="px-3 py-2.5 text-error">{{ $payout->sla_deduction > 0 ? '-₦'.number_format($payout->sla_deduction, 2) : '—' }}</td>
                            <td class="px-3 py-2.5 font-bold">₦{{ number_format($payout->total_payout, 2) }}</td>
                            <td class="px-3 py-2.5">
                                <span class="rounded-full px-2.5 py-0.5 font-semibold {{ $payout->status === 'paid' ? 'bg-[#10B981]/15 text-[#10B981]' : 'bg-primary/15 text-primary' }}">
                                    {{ ucfirst($payout->status) }}
                                </span>
                            </td>
                            <td class="px-3 py-2.5 text-end">
                                @if ($payout->status !== 'paid')
                                    <form method="POST" action="{{ route('admin.commissions.payouts.paid', $payout) }}">
                                        @csrf
                                        <button type="submit" class="btn-secondary py-1 px-3 text-[11px]">Mark Paid</button>
                                    </form>
                                @else
                                    <span class="text-n100">{{ optional($payout->paid_at)->format('M d, Y') }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="px-4 py-6 text-center text-n100">No HR statements locked for {{ $period['month'] }} yet. Click <strong>Approve &amp; Lock HR Statements</strong> above when ready.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
