@extends('layout.main')
@section('title', 'HR Compensation Policy & Commission Statement — ' . config('app.name'))

@section('content')
@php
    $exportParams = array_filter([
        'month' => $period['is_custom'] ? null : $period['month'],
        'date_from' => $period['is_custom'] ? $period['start']->format('Y-m-d') : null,
        'date_to' => $period['is_custom'] ? $period['end']->format('Y-m-d') : null,
    ]);
@endphp
<style>
    @media print {
        .topbar-container, footer, .no-print { display: none !important; }
        .main-content.has-sidebar { margin-left: 0 !important; padding: 0 !important; width: 100% !important; max-width: 100% !important; }
        body, .main-inner { background: #ffffff !important; color: #111827 !important; }
        .box { box-shadow: none !important; border: 1px solid #d1d5db !important; break-inside: avoid; }
    }
</style>

<div class="main-inner">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3 no-print">
        <a href="{{ route('admin.commissions', $exportParams) }}" class="btn-outline py-2 px-4 text-xs">
            <i class="las la-arrow-left"></i> Back to Commissions Dashboard
        </a>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('admin.commissions.export', $exportParams) }}" class="btn-secondary py-2 px-4 text-xs">
                <i class="las la-file-excel"></i> Download Excel (.xlsx)
            </a>
            <button type="button" onclick="window.print()" class="btn-primary py-2 px-4 text-xs">
                <i class="las la-print"></i> Print / Save HR PDF
            </button>
        </div>
    </div>

    <div class="box border border-n30 p-6 md:p-8 space-y-8 bg-n0">
        <!-- Official Letterhead -->
        <div class="flex flex-wrap items-start justify-between gap-4 border-b border-n30 pb-6">
            <div>
                <img src="{{ asset('assets/images/q4-logo.png') }}" alt="Q4 International" class="h-10 w-auto mb-2" />
                <h1 class="text-2xl font-bold text-[#0B3A75] dark:text-white">
                    Staff Sales &amp; Product Compensation Policy &amp; Statement
                </h1>
                <p class="text-xs text-n100 mt-1">Q4 International Limited &bull; USSD &amp; Messaging Services Division (<code>ussd.q4iltd.com</code>)</p>
            </div>
            <div class="text-xs text-end space-y-1">
                <div><strong>Document Ref:</strong> HR-COMP-{{ strtoupper(str_replace('-', '', $period['month'])) }}</div>
                <div><strong>Reporting Period:</strong> {{ $period['label'] }} ({{ $quarter_label }})</div>
                <div><strong>Generated:</strong> {{ now()->format('M d, Y H:i') }}</div>
            </div>
        </div>

        <!-- Section 1: Policy Summary -->
        <div>
            <h2 class="text-base font-bold text-[#0B3A75] dark:text-white mb-3">1. Approved Commission Rules &amp; Economics</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-xs border border-n30">
                    <thead>
                        <tr class="bg-secondary/5 border-b border-n30">
                            <th class="px-3 py-2 text-start">Role</th>
                            <th class="px-3 py-2 text-start">Revenue Base</th>
                            <th class="px-3 py-2 text-start">Rate / Formula</th>
                            <th class="px-3 py-2 text-start">Settlement &amp; Governance Clause</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-n30">
                        <tr>
                            <td class="px-3 py-2 font-semibold">Sales Representative</td>
                            <td class="px-3 py-2">Month 1 Maintenance (₦159,500)</td>
                            <td class="px-3 py-2 font-bold">{{ $setting->sales_month1_maintenance_pct }}%</td>
                            <td class="px-3 py-2">Paid once an assigned new client goes live, is Active, and Month 1 invoice settles.</td>
                        </tr>
                        <tr>
                            <td class="px-3 py-2 font-semibold">Sales Representative</td>
                            <td class="px-3 py-2">Recurring Maintenance ({{ $setting->sales_post_trail_factor >= 100 ? 'Lifetime' : 'Months 2–'.$setting->sales_trail_months }})</td>
                            <td class="px-3 py-2 font-bold">{{ $setting->sales_recurring_maintenance_pct }}%</td>
                            <td class="px-3 py-2">
                                @if ($setting->sales_post_trail_factor >= 100)
                                    Paid for the lifetime of the account while customer status remains Active and fee is settled (pauses automatically if suspended).
                                @else
                                    Paid monthly while customer stays Active; steps down to {{ $setting->sales_post_trail_factor }}% after Month {{ $setting->sales_trail_months }}.
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td class="px-3 py-2 font-semibold">Sales Representative</td>
                            <td class="px-3 py-2">USSD Net Margin (Client Billed &minus; AT Cost)</td>
                            <td class="px-3 py-2 font-bold">{{ $setting->sales_ussd_margin_pct }}%</td>
                            <td class="px-3 py-2">Paid for active assigned customers strictly on consumed USSD session margin (never unspent wallet deposits).</td>
                        </tr>
                        <tr>
                            <td class="px-3 py-2 font-semibold">Sales Representative</td>
                            <td class="px-3 py-2">Bulk SMS Net Margin (₦6.38 − ₦5.80 = ₦0.58)</td>
                            <td class="px-3 py-2 font-bold">{{ $setting->sales_sms_margin_pct }}%</td>
                            <td class="px-3 py-2">Calculated on SMS net profit only for Active assigned customers (never gross SMS revenue).</td>
                        </tr>
                        <tr>
                            <td class="px-3 py-2 font-semibold">Sales Representative</td>
                            <td class="px-3 py-2">Quarterly Quota Accelerator</td>
                            <td class="px-3 py-2 font-bold">₦{{ number_format($setting->sales_quarterly_bonus, 2) }}</td>
                            <td class="px-3 py-2">Awarded on closing &ge; {{ $setting->sales_quarterly_threshold }} active paying USSD clients within the calendar quarter.</td>
                        </tr>
                        <tr>
                            <td class="px-3 py-2 font-semibold text-[#6D5EF7]">Product Manager</td>
                            <td class="px-3 py-2">Total Platform USSD Net Margin</td>
                            <td class="px-3 py-2 font-bold">{{ $setting->pm_ussd_margin_pct }}%</td>
                            <td class="px-3 py-2">Covers all non-admin clients across Basic (4x), Plus (3.5x), Premium (2.9x), and Max (2.5x).</td>
                        </tr>
                        <tr>
                            <td class="px-3 py-2 font-semibold text-[#6D5EF7]">Product Manager</td>
                            <td class="px-3 py-2">Total Collected Platform Maintenance</td>
                            <td class="px-3 py-2 font-bold">{{ $setting->pm_maintenance_pct }}%</td>
                            <td class="px-3 py-2">Retention pool across all settled monthly maintenance fees.</td>
                        </tr>
                        <tr>
                            <td class="px-3 py-2 font-semibold text-[#6D5EF7]">Product Manager</td>
                            <td class="px-3 py-2">Go-Live Onboarding SLA Bonus</td>
                            <td class="px-3 py-2 font-bold">₦{{ number_format($setting->pm_go_live_bonus, 2) }} / client</td>
                            <td class="px-3 py-2">Per newly launched active shortcode/menu; subject to {{ $setting->pm_sla_penalty_pct }}% SLA guardrail deduction on preventable outages.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Section 2: Product Manager Schedule -->
        <div>
            <h2 class="text-base font-bold text-[#6D5EF7] mb-3">2. Product Manager Compensation Schedule ({{ $period['label'] }})</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-xs border border-n30">
                    <thead>
                        <tr class="bg-secondary/5 border-b border-n30">
                            <th class="px-3 py-2 text-start">Name</th>
                            <th class="px-3 py-2 text-start">Clients / Launches</th>
                            <th class="px-3 py-2 text-end">Base Salary</th>
                            <th class="px-3 py-2 text-end">USSD Pool ({{ $setting->pm_ussd_margin_pct }}%)</th>
                            <th class="px-3 py-2 text-end">Maint Pool ({{ $setting->pm_maintenance_pct }}%)</th>
                            <th class="px-3 py-2 text-end">Go-Live Bonus</th>
                            <th class="px-3 py-2 text-end">Total Variable</th>
                            <th class="px-3 py-2 text-end">Total Payable</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-n30">
                        @foreach ($pm_summaries as $pm)
                            <tr>
                                <td class="px-3 py-2 font-semibold">{{ $pm['name'] }}</td>
                                <td class="px-3 py-2">{{ $pm['clients_count'] }} clients / {{ $pm['new_launches_count'] }} launches</td>
                                <td class="px-3 py-2 text-end">₦{{ number_format($pm['base_salary'], 2) }}</td>
                                <td class="px-3 py-2 text-end">₦{{ number_format($pm['ussd_commission'], 2) }}</td>
                                <td class="px-3 py-2 text-end">₦{{ number_format($pm['maintenance_commission'], 2) }}</td>
                                <td class="px-3 py-2 text-end">₦{{ number_format($pm['bonus_amount'], 2) }}</td>
                                <td class="px-3 py-2 text-end font-semibold">₦{{ number_format($pm['total_commission'], 2) }}</td>
                                <td class="px-3 py-2 text-end font-bold text-[#6D5EF7]">₦{{ number_format($pm['total_payout'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Section 3: Sales Representatives Schedule -->
        <div>
            <h2 class="text-base font-bold text-[#0878F8] mb-3">3. Sales Representatives Compensation Schedule ({{ $period['label'] }})</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-xs border border-n30">
                    <thead>
                        <tr class="bg-secondary/5 border-b border-n30">
                            <th class="px-3 py-2 text-start">Sales Rep</th>
                            <th class="px-3 py-2 text-start">Clients / Quarter</th>
                            <th class="px-3 py-2 text-end">Base Salary</th>
                            <th class="px-3 py-2 text-end">Maint Comm</th>
                            <th class="px-3 py-2 text-end">USSD Comm</th>
                            <th class="px-3 py-2 text-end">SMS Comm</th>
                            <th class="px-3 py-2 text-end">Quota Bonus</th>
                            <th class="px-3 py-2 text-end">Total Payable</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-n30">
                        @forelse ($sales_summaries as $rep)
                            <tr>
                                <td class="px-3 py-2 font-semibold">{{ $rep['name'] }}</td>
                                <td class="px-3 py-2">{{ $rep['clients_count'] }} assigned ({{ $rep['quarter_launches'] }}/{{ $rep['quota_threshold'] }} {{ $quarter_label }})</td>
                                <td class="px-3 py-2 text-end">₦{{ number_format($rep['base_salary'], 2) }}</td>
                                <td class="px-3 py-2 text-end">₦{{ number_format($rep['maintenance_commission'], 2) }}</td>
                                <td class="px-3 py-2 text-end">₦{{ number_format($rep['ussd_commission'], 2) }}</td>
                                <td class="px-3 py-2 text-end">₦{{ number_format($rep['sms_commission'], 2) }}</td>
                                <td class="px-3 py-2 text-end">₦{{ number_format($rep['bonus_amount'], 2) }}</td>
                                <td class="px-3 py-2 text-end font-bold text-[#0878F8]">₦{{ number_format($rep['total_payout'], 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="px-4 py-4 text-center text-n100">No sales representatives assigned on roster yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Section 4: Governance Clauses & Sign-Off -->
        <div class="rounded-2xl border border-n30 bg-primary/5 p-4 text-xs space-y-1.5">
            <h3 class="font-bold text-sm">4. HR Governance Clauses</h3>
            <p><strong>a) House &amp; Legacy In-House Accounts Excluded from Sales:</strong> Internal Q4 admin accounts never accrue commission. Pre-staff legacy accounts (such as Modern Lottery) remain under <code>In-House</code> management by the Product Manager (₦0 Sales Rep cut).</p>
            <p><strong>b) Active-Customer Lifetime Rule:</strong> Sales Rep commissions continue for the lifetime of assigned customers only while the account status is <code>Active</code> and invoices are settled; suspended/paused accounts accrue ₦0 Sales commission.</p>
            <p><strong>c) Product Manager Platform Pool As-Is:</strong> The Product Manager earns strictly from the company-wide Platform Pool ({{ $setting->pm_ussd_margin_pct }}% USSD Margin, {{ $setting->pm_maintenance_pct }}% Maintenance, and Go-Live SLA bonuses), including In-House accounts and PM-handled deals—no double-stacking of Sales commissions.</p>
            <p><strong>d) Paid &amp; Reconciled Rule &amp; 30-Day Clawback:</strong> Commissions trigger strictly on settled fees and consumed USSD margins (never unspent deposits); Month 1 refunds reverse the corresponding activation commission in the next payroll cycle.</p>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-6 pt-6 text-xs">
            <div class="border-t border-n30 pt-2">
                <div class="font-semibold">Prepared By (Operations / Finance)</div>
                <div class="text-n100 mt-4">Signature &amp; Date: _______________________</div>
            </div>
            <div class="border-t border-n30 pt-2">
                <div class="font-semibold">Reviewed By (Human Resources)</div>
                <div class="text-n100 mt-4">Signature &amp; Date: _______________________</div>
            </div>
            <div class="border-t border-n30 pt-2">
                <div class="font-semibold">Approved By (Managing Director)</div>
                <div class="text-n100 mt-4">Signature &amp; Date: _______________________</div>
            </div>
        </div>
    </div>
</div>
@endsection
