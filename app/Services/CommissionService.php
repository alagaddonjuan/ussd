<?php

namespace App\Services;

use App\Models\Client;
use App\Models\CommissionPayout;
use App\Models\CommissionSetting;
use App\Models\MaintenancePayment;
use App\Models\StaffMember;
use App\Models\Transaction;
use App\Models\UssdLog;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CommissionService
{
    public function __construct(
        protected MonthlyUssdReportService $monthlyReports,
        protected XlsxReportWriter $xlsxWriter
    ) {}

    /**
     * Build complete Product Manager & Sales Rep commission calculations for a period.
     *
     * @return array<string, mixed>
     */
    public function calculateForPeriod(?string $month = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $period = $this->monthlyReports->resolvePeriod($month, $dateFrom, $dateTo);
        $setting = CommissionSetting::current();

        $start = $period['start'];
        $end = $period['end'];
        $isAll = (bool) ($period['is_all'] ?? false);
        $startStr = $start->format('Y-m-d H:i:s');
        $endStr = $end->format('Y-m-d H:i:s');

        $quarterStart = $end->copy()->firstOfQuarter()->startOfDay();
        $quarterEnd = $end->copy()->lastOfQuarter()->endOfDay();

        $staffMembers = StaffMember::query()
            ->orderByRaw("CASE WHEN role = 'product_manager' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        $salesReps = $staffMembers->where('role', StaffMember::ROLE_SALES_REP)->values();
        $productManagers = $staffMembers->where('role', StaffMember::ROLE_PRODUCT_MANAGER)->values();

        // Exclude house / admin accounts strictly per HR policy
        $clients = Client::query()
            ->with(['pricingTier', 'salesRep', 'productManager'])
            ->where(fn ($q) => $q->where('is_admin', false)->orWhereNull('is_admin'))
            ->orderBy('name')
            ->get();

        $clientIds = $clients->pluck('id')->all();

        // 1) Collect all settled Maintenance payments (wallet deductions + external/Perfex transfers)
        $maintByClient = [];
        if (! empty($clientIds)) {
            $walletMaint = Transaction::query()
                ->whereIn('client_id', $clientIds)
                ->whereIn(DB::raw('LOWER(COALESCE(gateway, \'\'))'), ['maintenance_fee', 'maintenance'])
                ->whereIn(DB::raw('LOWER(COALESCE(status, \'\'))'), ['success'])
                ->get(['client_id', 'amount', 'created_at', 'reference', 'gateway']);

            foreach ($walletMaint as $tx) {
                $paidAt = $tx->created_at ? Carbon::parse($tx->created_at) : now();
                $maintByClient[(int) $tx->client_id][] = [
                    'amount' => round((float) $tx->amount, 2),
                    'paid_at' => $paidAt,
                    'source' => 'wallet',
                    'reference' => (string) ($tx->reference ?? ''),
                ];
            }

            $externalMaint = MaintenancePayment::query()
                ->whereIn('client_id', $clientIds)
                ->get(['client_id', 'period_month', 'amount', 'paid_at', 'created_at', 'source', 'reference']);

            foreach ($externalMaint as $mp) {
                $paidAt = $mp->paid_at
                    ? Carbon::parse($mp->paid_at)
                    : (preg_match('/^\d{4}-\d{2}$/', (string) $mp->period_month) === 1
                        ? Carbon::createFromFormat('Y-m-d H:i:s', "{$mp->period_month}-15 12:00:00")
                        : ($mp->created_at ? Carbon::parse($mp->created_at) : now()));

                $maintByClient[(int) $mp->client_id][] = [
                    'amount' => round((float) $mp->amount, 2),
                    'paid_at' => $paidAt,
                    'source' => (string) ($mp->source ?: 'perfex'),
                    'reference' => (string) ($mp->reference ?? ''),
                ];
            }

            foreach ($maintByClient as &$list) {
                usort($list, fn (array $a, array $b) => $a['paid_at']->getTimestamp() <=> $b['paid_at']->getTimestamp());
            }
            unset($list);
        }

        // 2) Aggregate USSD usage, billed amount, AT upstream cost & net margin per client in period
        $ussdStats = [];
        if (! empty($clientIds)) {
            $tsExpr = UssdLog::effectiveTimestampSql();
            $clientMap = $clients->keyBy('id');

            DB::table('ussd_logs')
                ->whereIn('client_id', $clientIds)
                ->when(! $isAll, fn ($q) => $q->whereRaw("{$tsExpr} BETWEEN ? AND ?", [$startStr, $endStr]))
                ->select(['id', 'client_id', 'cost', 'client_price', 'upstream_cost', 'reconciled_at'])
                ->orderBy('id')
                ->lazyById(2000, 'id')
                ->each(function (object $row) use (&$ussdStats, $clientMap, $setting): void {
                    $cid = (int) $row->client_id;
                    $clientObj = $clientMap->get($cid);
                    if (! $clientObj) {
                        return;
                    }

                    if (! isset($ussdStats[$cid])) {
                        $ussdStats[$cid] = [
                            'sessions' => 0,
                            'reconciled_sessions' => 0,
                            'billed' => 0.0,
                            'upstream' => 0.0,
                            'eligible_billed' => 0.0,
                            'eligible_upstream' => 0.0,
                        ];
                    }

                    $billed = round(UssdLog::resolveBilledAmount($row->client_price, $row->cost), 2);
                    $actualUpstream = round((float) ($row->upstream_cost ?? 0), 4);
                    $isReconciled = $row->reconciled_at !== null || $actualUpstream > 0;

                    $ussdStats[$cid]['sessions']++;
                    if ($isReconciled) {
                        $ussdStats[$cid]['reconciled_sessions']++;
                    }
                    $ussdStats[$cid]['billed'] = round($ussdStats[$cid]['billed'] + $billed, 2);

                    $multiplier = max(1.0, $clientObj->getUssdCostMultiplier());
                    $upstreamForTotal = $actualUpstream > 0 ? $actualUpstream : ($billed > 0 ? round($billed / $multiplier, 4) : 0.0);
                    $ussdStats[$cid]['upstream'] = round($ussdStats[$cid]['upstream'] + $upstreamForTotal, 2);

                    if (! $setting->only_reconciled_ussd || $isReconciled) {
                        $ussdStats[$cid]['eligible_billed'] = round($ussdStats[$cid]['eligible_billed'] + $billed, 2);
                        $ussdStats[$cid]['eligible_upstream'] = round($ussdStats[$cid]['eligible_upstream'] + $upstreamForTotal, 2);
                    }
                });
        }

        // 3) Aggregate SMS revenue, AT wholesale cost & net margin per client in period
        $smsStats = [];
        $baseSmsCost = (float) config('services.sms.base_cost', 5.80);
        if (! empty($clientIds)) {
            DB::table('sms_logs')
                ->whereIn('client_id', $clientIds)
                ->when(! $isAll, fn ($q) => $q->whereBetween('created_at', [$startStr, $endStr]))
                ->where('cost', '>', 0)
                ->whereRaw("LOWER(COALESCE(status, '')) NOT IN ('failed', 'rejected', 'deliveryfailure', 'expired', 'invalid', 'undelivered')")
                ->select(['id', 'client_id', 'message', 'cost', 'upstream_cost'])
                ->orderBy('id')
                ->lazyById(2000, 'id')
                ->each(function (object $row) use (&$smsStats, $baseSmsCost): void {
                    $cid = (int) $row->client_id;
                    if (! isset($smsStats[$cid])) {
                        $smsStats[$cid] = ['count' => 0, 'billed' => 0.0, 'upstream' => 0.0];
                    }
                    $billed = round((float) $row->cost, 2);
                    $pages = max(1, (int) ceil(mb_strlen((string) ($row->message ?? '')) / 160));
                    $upstream = (float) ($row->upstream_cost ?? 0) > 0
                        ? round((float) $row->upstream_cost, 4)
                        : round($pages * $baseSmsCost, 2);

                    $smsStats[$cid]['count']++;
                    $smsStats[$cid]['billed'] = round($smsStats[$cid]['billed'] + $billed, 2);
                    $smsStats[$cid]['upstream'] = round($smsStats[$cid]['upstream'] + $upstream, 2);
                });
        }

        // 4) Build unified per-client attribution ledger
        $primaryPmId = $productManagers->first()?->id;
        $clientRows = [];

        $platformTotals = [
            'clients_count' => 0,
            'active_clients_count' => 0,
            'new_launches_count' => 0,
            'maintenance_collected' => 0.0,
            'ussd_sessions' => 0,
            'reconciled_sessions' => 0,
            'ussd_billed' => 0.0,
            'ussd_upstream' => 0.0,
            'ussd_net_margin' => 0.0,
            'sms_count' => 0,
            'sms_billed' => 0.0,
            'sms_upstream' => 0.0,
            'sms_net_margin' => 0.0,
            'total_gross_profit' => 0.0,
            'sales_total_commissions' => 0.0,
            'sales_total_payroll' => 0.0,
            'pm_total_commissions' => 0.0,
            'pm_total_payroll' => 0.0,
            'q4_retained_profit' => 0.0,
        ];

        $salesClientCountsQuarter = []; // track newly launched active clients per rep for Quarterly Bonus

        foreach ($clients as $client) {
            $cid = (int) $client->id;
            $payments = $maintByClient[$cid] ?? [];
            $firstMaintAt = ! empty($payments) ? $payments[0]['paid_at'] : null;

            $priorMaintCount = 0;
            $maintCollectedInPeriod = 0.0;
            $maintPaymentsInPeriodCount = 0;

            foreach ($payments as $p) {
                if (! $isAll && $p['paid_at']->lt($start)) {
                    $priorMaintCount++;
                } elseif ($isAll || ($p['paid_at']->gte($start) && $p['paid_at']->lte($end))) {
                    $maintCollectedInPeriod = round($maintCollectedInPeriod + $p['amount'], 2);
                    $maintPaymentsInPeriodCount++;
                }
            }

            // Activation / Go-Live timestamp determines Month 1 cycle, Go-Live SLA bonus & Quarter quota credit
            $activationAt = $client->go_live_at ?: $firstMaintAt;
            $isNewLaunchInPeriod = $activationAt !== null
                && ($isAll || ($activationAt->gte($start) && $activationAt->lte($end)))
                && $client->status === 'active';

            if ($client->sales_rep_id && $client->status === 'active' && $activationAt !== null) {
                if ($activationAt->gte($quarterStart) && $activationAt->lte($quarterEnd)) {
                    $salesClientCountsQuarter[(int) $client->sales_rep_id] = ($salesClientCountsQuarter[(int) $client->sales_rep_id] ?? 0) + 1;
                }
            }

            // Cycle age & trail window check
            // Default Post-Trail = 100% => Lifetime commissions while client stays active (no step-down).
            $tenureStart = $activationAt ?: $client->created_at;
            $elapsedMonths = ($tenureStart && $tenureStart->lt($end)) ? (int) floor($tenureStart->diffInMonths($end)) : 0;
            $cycleNumber = max($priorMaintCount + 1, $elapsedMonths + 1);
            $isLifetimeMode = (float) $setting->sales_post_trail_factor >= 100.0;
            $trailFactor = ($isLifetimeMode || $cycleNumber <= max(1, (int) $setting->sales_trail_months))
                ? 1.0
                : max(0.0, min(1.0, ((float) $setting->sales_post_trail_factor) / 100.0));

            $isMonth1Activation = $maintCollectedInPeriod > 0 && $priorMaintCount === 0;
            $isClientActive = $client->status === 'active';

            if (! $client->sales_rep_id) {
                $cycleLabel = $isClientActive ? 'In-House (PM Pool)' : 'In-House ('.ucfirst((string) $client->status).')';
            } elseif (! $isClientActive) {
                $cycleLabel = 'Paused ('.ucfirst((string) $client->status).')';
            } elseif ($isMonth1Activation) {
                $cycleLabel = 'M1 Activation';
            } elseif ($isLifetimeMode) {
                $cycleLabel = "Lifetime Active (M{$cycleNumber})";
            } elseif ($cycleNumber <= (int) $setting->sales_trail_months) {
                $cycleLabel = "M{$cycleNumber} Trail";
            } else {
                $cycleLabel = "M{$cycleNumber} (Post-Trail)";
            }

            $u = $ussdStats[$cid] ?? [
                'sessions' => 0,
                'reconciled_sessions' => 0,
                'billed' => 0.0,
                'upstream' => 0.0,
                'eligible_billed' => 0.0,
                'eligible_upstream' => 0.0,
            ];
            $ussdNetMargin = max(0.0, round($u['eligible_billed'] - $u['eligible_upstream'], 2));

            $s = $smsStats[$cid] ?? ['count' => 0, 'billed' => 0.0, 'upstream' => 0.0];
            $smsNetMargin = max(0.0, round($s['billed'] - $s['upstream'], 2));

            $clientGrossProfit = round($maintCollectedInPeriod + $ussdNetMargin + $smsNetMargin, 2);

            // Sales Rep Commission only accrues for active assigned customers (lifetime while active)
            $salesMaintComm = 0.0;
            $salesUssdComm = 0.0;
            $salesSmsComm = 0.0;
            $salesTotalComm = 0.0;

            if ($client->sales_rep_id && $isClientActive) {
                if ($maintCollectedInPeriod > 0) {
                    if ($isMonth1Activation) {
                        $salesMaintComm = round($maintCollectedInPeriod * ($setting->sales_month1_maintenance_pct / 100.0), 2);
                    } else {
                        $salesMaintComm = round($maintCollectedInPeriod * ($setting->sales_recurring_maintenance_pct / 100.0) * $trailFactor, 2);
                    }
                }
                $salesUssdComm = round($ussdNetMargin * ($setting->sales_ussd_margin_pct / 100.0) * $trailFactor, 2);
                $salesSmsComm = round($smsNetMargin * ($setting->sales_sms_margin_pct / 100.0) * $trailFactor, 2);
                $salesTotalComm = round($salesMaintComm + $salesUssdComm + $salesSmsComm, 2);
            }

            // Product Manager Pool attribution (assigned PM, or primary PM platform-wide)
            $effectivePmId = $client->product_manager_id ?: $primaryPmId;
            $pmMaintComm = round($maintCollectedInPeriod * ($setting->pm_maintenance_pct / 100.0), 2);
            $pmUssdComm = round($ussdNetMargin * ($setting->pm_ussd_margin_pct / 100.0), 2);
            $pmSmsComm = round($smsNetMargin * ($setting->pm_sms_margin_pct / 100.0), 2);
            $pmGoLiveBonus = $isNewLaunchInPeriod ? round((float) $setting->pm_go_live_bonus, 2) : 0.0;
            $pmTotalComm = round($pmMaintComm + $pmUssdComm + $pmSmsComm + $pmGoLiveBonus, 2);

            $clientRetained = round($clientGrossProfit - $salesTotalComm - $pmTotalComm, 2);

            $clientRows[] = [
                'client_id' => $cid,
                'client_name' => $client->name,
                'ussd_code' => $client->ussd_code ?: '—',
                'status' => $client->status,
                'tier_name' => $client->pricingTier?->tier_name ?? 'Standard (4x)',
                'multiplier' => $client->getUssdCostMultiplier(),
                'sales_rep_id' => $client->sales_rep_id,
                'sales_rep_name' => $client->salesRep?->name ?? 'House / Unassigned',
                'product_manager_id' => $effectivePmId,
                'product_manager_name' => $client->productManager?->name ?? ($productManagers->firstWhere('id', $effectivePmId)?->name ?? 'Platform PM Pool'),
                'go_live_at' => $activationAt?->format('Y-m-d'),
                'is_new_launch' => $isNewLaunchInPeriod,
                'cycle_label' => $cycleLabel,
                'trail_factor' => $trailFactor,
                'maintenance_collected' => $maintCollectedInPeriod,
                'maintenance_count' => $maintPaymentsInPeriodCount,
                'ussd_sessions' => $u['sessions'],
                'reconciled_sessions' => $u['reconciled_sessions'],
                'ussd_billed' => $u['billed'],
                'ussd_upstream' => $u['upstream'],
                'ussd_net_margin' => $ussdNetMargin,
                'sms_count' => $s['count'],
                'sms_billed' => $s['billed'],
                'sms_upstream' => $s['upstream'],
                'sms_net_margin' => $smsNetMargin,
                'gross_profit' => $clientGrossProfit,
                'sales_maint_comm' => $salesMaintComm,
                'sales_ussd_comm' => $salesUssdComm,
                'sales_sms_comm' => $salesSmsComm,
                'sales_total_comm' => $salesTotalComm,
                'pm_maint_comm' => $pmMaintComm,
                'pm_ussd_comm' => $pmUssdComm,
                'pm_sms_comm' => $pmSmsComm,
                'pm_go_live_bonus' => $pmGoLiveBonus,
                'pm_total_comm' => $pmTotalComm,
                'q4_retained_profit' => $clientRetained,
            ];

            $platformTotals['clients_count']++;
            if ($client->status === 'active') {
                $platformTotals['active_clients_count']++;
            }
            if ($isNewLaunchInPeriod) {
                $platformTotals['new_launches_count']++;
            }
            $platformTotals['maintenance_collected'] = round($platformTotals['maintenance_collected'] + $maintCollectedInPeriod, 2);
            $platformTotals['ussd_sessions'] += $u['sessions'];
            $platformTotals['reconciled_sessions'] += $u['reconciled_sessions'];
            $platformTotals['ussd_billed'] = round($platformTotals['ussd_billed'] + $u['billed'], 2);
            $platformTotals['ussd_upstream'] = round($platformTotals['ussd_upstream'] + $u['upstream'], 2);
            $platformTotals['ussd_net_margin'] = round($platformTotals['ussd_net_margin'] + $ussdNetMargin, 2);
            $platformTotals['sms_count'] += $s['count'];
            $platformTotals['sms_billed'] = round($platformTotals['sms_billed'] + $s['billed'], 2);
            $platformTotals['sms_upstream'] = round($platformTotals['sms_upstream'] + $s['upstream'], 2);
            $platformTotals['sms_net_margin'] = round($platformTotals['sms_net_margin'] + $smsNetMargin, 2);
            $platformTotals['total_gross_profit'] = round($platformTotals['total_gross_profit'] + $clientGrossProfit, 2);
        }

        // 5) Build Sales Rep Payroll Sheets
        $salesSummaries = [];
        foreach ($salesReps as $rep) {
            $repClients = array_values(array_filter($clientRows, fn (array $r): bool => (int) ($r['sales_rep_id'] ?? 0) === (int) $rep->id));
            $quarterLaunches = (int) ($salesClientCountsQuarter[$rep->id] ?? 0);
            $quotaQualified = $quarterLaunches >= max(1, (int) $setting->sales_quarterly_threshold);
            $quotaBonus = $quotaQualified ? round((float) $setting->sales_quarterly_bonus, 2) : 0.0;

            $maintComm = round(array_sum(array_column($repClients, 'sales_maint_comm')), 2);
            $ussdComm = round(array_sum(array_column($repClients, 'sales_ussd_comm')), 2);
            $smsComm = round(array_sum(array_column($repClients, 'sales_sms_comm')), 2);
            $totalComm = round($maintComm + $ussdComm + $smsComm + $quotaBonus, 2);
            $baseSalary = round((float) $rep->base_salary, 2);
            $totalPayable = round($baseSalary + $totalComm, 2);
            $grossProfit = round(array_sum(array_column($repClients, 'gross_profit')), 2);
            $retained = round($grossProfit - $totalComm, 2);

            $salesSummaries[] = [
                'staff_id' => $rep->id,
                'name' => $rep->name,
                'email' => $rep->email,
                'phone' => $rep->phone,
                'role' => StaffMember::ROLE_SALES_REP,
                'role_label' => 'Sales Representative',
                'is_active' => $rep->is_active,
                'base_salary' => $baseSalary,
                'clients_count' => count($repClients),
                'active_clients_count' => count(array_filter($repClients, fn (array $r): bool => $r['status'] === 'active')),
                'quarter_launches' => $quarterLaunches,
                'quota_threshold' => (int) $setting->sales_quarterly_threshold,
                'quota_qualified' => $quotaQualified,
                'maintenance_collected' => round(array_sum(array_column($repClients, 'maintenance_collected')), 2),
                'ussd_net_margin' => round(array_sum(array_column($repClients, 'ussd_net_margin')), 2),
                'sms_net_margin' => round(array_sum(array_column($repClients, 'sms_net_margin')), 2),
                'gross_profit' => $grossProfit,
                'maintenance_commission' => $maintComm,
                'ussd_commission' => $ussdComm,
                'sms_commission' => $smsComm,
                'bonus_amount' => $quotaBonus,
                'sla_deduction' => 0.0,
                'total_commission' => $totalComm,
                'total_payout' => $totalPayable,
                'q4_retained_profit' => $retained,
                'clients' => $repClients,
            ];

            $platformTotals['sales_total_commissions'] = round($platformTotals['sales_total_commissions'] + $totalComm, 2);
            $platformTotals['sales_total_payroll'] = round($platformTotals['sales_total_payroll'] + $totalPayable, 2);
        }

        // 6) Build Product Manager Compensation Sheet(s)
        $pmSummaries = [];
        $pmTargets = $productManagers->isNotEmpty()
            ? $productManagers
            : collect([new StaffMember([
                'name' => 'Product Manager (Unassigned Pool)',
                'role' => StaffMember::ROLE_PRODUCT_MANAGER,
                'base_salary' => 0,
                'is_active' => true,
            ])]);

        foreach ($pmTargets as $pm) {
            $pmClients = $pm->id
                ? array_values(array_filter($clientRows, fn (array $r): bool => (int) ($r['product_manager_id'] ?? 0) === (int) $pm->id))
                : $clientRows;

            $maintComm = round(array_sum(array_column($pmClients, 'pm_maint_comm')), 2);
            $ussdComm = round(array_sum(array_column($pmClients, 'pm_ussd_comm')), 2);
            $smsComm = round(array_sum(array_column($pmClients, 'pm_sms_comm')), 2);
            $goLiveBonus = round(array_sum(array_column($pmClients, 'pm_go_live_bonus')), 2);
            $newLaunchesCount = count(array_filter($pmClients, fn (array $r): bool => (bool) $r['is_new_launch']));
            $variablePool = round($maintComm + $ussdComm + $smsComm + $goLiveBonus, 2);
            $potentialSlaDeduction = round($variablePool * ($setting->pm_sla_penalty_pct / 100.0), 2);
            $baseSalary = round((float) $pm->base_salary, 2);
            $totalPayable = round($baseSalary + $variablePool, 2);
            $grossProfit = round(array_sum(array_column($pmClients, 'gross_profit')), 2);
            $salesCostOnPool = round(array_sum(array_column($pmClients, 'sales_total_comm')), 2);
            $retained = round($grossProfit - $salesCostOnPool - $variablePool, 2);

            $pmSummaries[] = [
                'staff_id' => $pm->id,
                'name' => $pm->name,
                'email' => $pm->email,
                'phone' => $pm->phone,
                'role' => StaffMember::ROLE_PRODUCT_MANAGER,
                'role_label' => 'Product Manager',
                'is_active' => (bool) ($pm->is_active ?? true),
                'base_salary' => $baseSalary,
                'clients_count' => count($pmClients),
                'active_clients_count' => count(array_filter($pmClients, fn (array $r): bool => $r['status'] === 'active')),
                'new_launches_count' => $newLaunchesCount,
                'maintenance_collected' => round(array_sum(array_column($pmClients, 'maintenance_collected')), 2),
                'ussd_net_margin' => round(array_sum(array_column($pmClients, 'ussd_net_margin')), 2),
                'sms_net_margin' => round(array_sum(array_column($pmClients, 'sms_net_margin')), 2),
                'gross_profit' => $grossProfit,
                'maintenance_commission' => $maintComm,
                'ussd_commission' => $ussdComm,
                'sms_commission' => $smsComm,
                'bonus_amount' => $goLiveBonus,
                'sla_deduction' => 0.0,
                'potential_sla_deduction' => $potentialSlaDeduction,
                'total_commission' => $variablePool,
                'total_payout' => $totalPayable,
                'q4_retained_profit' => $retained,
                'clients' => $pmClients,
            ];

            $platformTotals['pm_total_commissions'] = round($platformTotals['pm_total_commissions'] + $variablePool, 2);
            $platformTotals['pm_total_payroll'] = round($platformTotals['pm_total_payroll'] + $totalPayable, 2);
        }

        $platformTotals['q4_retained_profit'] = round(
            $platformTotals['total_gross_profit']
            - $platformTotals['sales_total_commissions']
            - $platformTotals['pm_total_commissions'],
            2
        );

        $approvedPayouts = CommissionPayout::query()
            ->with(['staffMember', 'approver'])
            ->where('period_month', $period['month'])
            ->orderBy('role')
            ->orderBy('staff_name')
            ->get();

        $months = $this->availableCommissionMonths();

        return [
            'period' => $period,
            'months' => $months,
            'setting' => $setting,
            'staff_members' => $staffMembers,
            'sales_reps' => $salesReps,
            'product_managers' => $productManagers,
            'clients' => $clients,
            'client_rows' => $clientRows,
            'sales_summaries' => $salesSummaries,
            'pm_summaries' => $pmSummaries,
            'platform_totals' => $platformTotals,
            'approved_payouts' => $approvedPayouts,
            'quarter_label' => 'Q'.(int) ceil($end->month / 3).' '.$end->year,
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function availableCommissionMonths(): array
    {
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $m = now()->startOfMonth()->subMonths($i);
            $months[$m->format('Y-m')] = $m->format('F Y');
        }

        return collect($months)
            ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
            ->values()
            ->all();
    }

    /**
     * Download an HR-ready two-sheet Excel (.xlsx) workbook with Summary Policy + Payroll + Client Attribution Ledger.
     */
    public function downloadExcelReport(?string $month = null, ?string $dateFrom = null, ?string $dateTo = null): BinaryFileResponse
    {
        $data = $this->calculateForPeriod($month, $dateFrom, $dateTo);
        $period = $data['period'];
        $setting = $data['setting'];
        $totals = $data['platform_totals'];

        $summaryRows = [
            [['value' => 'Q4 International Limited — Staff Compensation & Commission Statement', 'style' => 1]],
            [['value' => "Period: {$period['label']} ({$data['quarter_label']}) · Generated: ".now()->format('Y-m-d H:i'), 'style' => 2]],
            [],
            [['value' => 'COMPENSATION POLICY RULES (HR REFERENCE)', 'style' => 3]],
            [['value' => 'Sales Rep Month 1 Maintenance Bonus', 'style' => 5], ['value' => "{$setting->sales_month1_maintenance_pct}% of settled Month 1 ₦159,500 fee (active customers only)", 'style' => 4]],
            [['value' => 'Sales Rep Lifetime Maintenance', 'style' => 5], ['value' => ($setting->sales_post_trail_factor >= 100 ? "{$setting->sales_recurring_maintenance_pct}% lifetime while client remains Active & Paid (no step-down)" : "{$setting->sales_recurring_maintenance_pct}% Months 2–{$setting->sales_trail_months}; {$setting->sales_post_trail_factor}% post-trail"), 'style' => 4]],
            [['value' => 'Sales Rep USSD Net Margin Cut', 'style' => 5], ['value' => "{$setting->sales_ussd_margin_pct}% of (Client USSD Billed − AT Cost) while Active", 'style' => 4]],
            [['value' => 'Sales Rep Bulk SMS Cut', 'style' => 5], ['value' => "{$setting->sales_sms_margin_pct}% of Net SMS Margin (₦6.38 − ₦5.80 = ₦0.58/page) while Active", 'style' => 4]],
            [['value' => 'Post-Trail / Legacy Policy', 'style' => 5], ['value' => ($setting->sales_post_trail_factor >= 100 ? 'Lifetime (100%, no Post-Trail reduction). Legacy In-House clients earn ₦0 Sales Cut.' : "{$setting->sales_post_trail_factor}% of trail rates after Month {$setting->sales_trail_months}"), 'style' => 4]],
            [['value' => 'Sales Rep Quarterly Quota Bonus', 'style' => 5], ['value' => '₦'.number_format($setting->sales_quarterly_bonus, 2)." when closing >= {$setting->sales_quarterly_threshold} active clients in quarter", 'style' => 4]],
            [['value' => 'Product Manager Platform USSD Pool', 'style' => 5], ['value' => "{$setting->pm_ussd_margin_pct}% of Total Platform USSD Net Margin (platform pool as-is, incl. In-House & PM deals)", 'style' => 4]],
            [['value' => 'Product Manager Maintenance Pool', 'style' => 5], ['value' => "{$setting->pm_maintenance_pct}% of Total Collected Maintenance", 'style' => 4]],
            [['value' => 'Product Manager Go-Live SLA Bonus', 'style' => 5], ['value' => '₦'.number_format($setting->pm_go_live_bonus, 2).' per newly launched live client', 'style' => 4]],
            [['value' => 'Product Manager SLA Accuracy Guardrail', 'style' => 5], ['value' => "Up to {$setting->pm_sla_penalty_pct}% variable reduction for preventable SLA breach", 'style' => 4]],
            [],
            [['value' => 'PLATFORM FINANCIAL SUMMARY (NGN)', 'style' => 3]],
            [['value' => 'Maintenance Collected', 'style' => 5], ['value' => $totals['maintenance_collected'], 'type' => 'n', 'style' => 6]],
            [['value' => 'USSD Net Margin (Billed − AT Cost)', 'style' => 5], ['value' => $totals['ussd_net_margin'], 'type' => 'n', 'style' => 6]],
            [['value' => 'SMS Net Margin', 'style' => 5], ['value' => $totals['sms_net_margin'], 'type' => 'n', 'style' => 6]],
            [['value' => 'Total Platform Gross Profit', 'style' => 5], ['value' => $totals['total_gross_profit'], 'type' => 'n', 'style' => 6]],
            [['value' => 'Total Sales Rep Commissions', 'style' => 5], ['value' => $totals['sales_total_commissions'], 'type' => 'n', 'style' => 6]],
            [['value' => 'Total Product Manager Pool', 'style' => 5], ['value' => $totals['pm_total_commissions'], 'type' => 'n', 'style' => 6]],
            [['value' => 'Q4 Net Retained Profit (After Commissions)', 'style' => 5], ['value' => $totals['q4_retained_profit'], 'type' => 'n', 'style' => 6]],
            [],
            [
                ['value' => 'STAFF PAYROLL SUMMARY', 'style' => 3],
                ['value' => 'Role', 'style' => 3],
                ['value' => 'Clients', 'style' => 3],
                ['value' => 'Base Salary (NGN)', 'style' => 3],
                ['value' => 'Maint. Comm (NGN)', 'style' => 3],
                ['value' => 'USSD Comm (NGN)', 'style' => 3],
                ['value' => 'SMS Comm (NGN)', 'style' => 3],
                ['value' => 'Bonus (NGN)', 'style' => 3],
                ['value' => 'Total Commission (NGN)', 'style' => 3],
                ['value' => 'Total Payable (NGN)', 'style' => 3],
            ],
        ];

        foreach (array_merge($data['pm_summaries'], $data['sales_summaries']) as $row) {
            $summaryRows[] = [
                ['value' => $row['name'], 'style' => 4],
                ['value' => $row['role_label'], 'style' => 4],
                ['value' => $row['clients_count'], 'type' => 'n', 'style' => 4],
                ['value' => $row['base_salary'], 'type' => 'n', 'style' => 6],
                ['value' => $row['maintenance_commission'], 'type' => 'n', 'style' => 6],
                ['value' => $row['ussd_commission'], 'type' => 'n', 'style' => 6],
                ['value' => $row['sms_commission'], 'type' => 'n', 'style' => 6],
                ['value' => $row['bonus_amount'], 'type' => 'n', 'style' => 6],
                ['value' => $row['total_commission'], 'type' => 'n', 'style' => 6],
                ['value' => $row['total_payout'], 'type' => 'n', 'style' => 6],
            ];
        }

        $detailHeaders = [
            'Client Name',
            'Shortcode',
            'Status',
            'Plan Tier',
            'Cycle',
            'Sales Rep',
            'Product Manager',
            'Maint. Collected (NGN)',
            'USSD Sessions',
            'USSD Net Margin (NGN)',
            'SMS Net Margin (NGN)',
            'Sales Maint Comm (NGN)',
            'Sales USSD Comm (NGN)',
            'Sales SMS Comm (NGN)',
            'Sales Total Comm (NGN)',
            'PM Total Cut (NGN)',
            'Q4 Retained (NGN)',
        ];

        $detailRows = [];
        foreach ($data['client_rows'] as $cr) {
            $detailRows[] = [
                ['value' => $cr['client_name']],
                ['value' => $cr['ussd_code']],
                ['value' => ucfirst($cr['status'])],
                ['value' => $cr['tier_name']],
                ['value' => $cr['cycle_label']],
                ['value' => $cr['sales_rep_name']],
                ['value' => $cr['product_manager_name']],
                ['value' => $cr['maintenance_collected'], 'type' => 'n', 'style' => 6],
                ['value' => $cr['ussd_sessions'], 'type' => 'n'],
                ['value' => $cr['ussd_net_margin'], 'type' => 'n', 'style' => 6],
                ['value' => $cr['sms_net_margin'], 'type' => 'n', 'style' => 6],
                ['value' => $cr['sales_maint_comm'], 'type' => 'n', 'style' => 6],
                ['value' => $cr['sales_ussd_comm'], 'type' => 'n', 'style' => 6],
                ['value' => $cr['sales_sms_comm'], 'type' => 'n', 'style' => 6],
                ['value' => $cr['sales_total_comm'], 'type' => 'n', 'style' => 6],
                ['value' => $cr['pm_total_comm'], 'type' => 'n', 'style' => 6],
                ['value' => $cr['q4_retained_profit'], 'type' => 'n', 'style' => 6],
            ];
        }

        $relDir = 'reports/commissions';
        $filename = "Q4_Staff_Commissions_{$period['short_label']}.xlsx";
        $absPath = Storage::disk('local')->path("{$relDir}/{$filename}");

        $this->xlsxWriter->writeWorkbook(
            $absPath,
            $summaryRows,
            [38, 22, 12, 18, 18, 18, 16, 16, 20, 20],
            $detailHeaders,
            $detailRows,
            [26, 14, 12, 18, 16, 22, 22, 18, 14, 20, 18, 18, 18, 18, 18, 18, 18]
        );

        return response()->download($absPath, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function downloadCsvReport(?string $month = null, ?string $dateFrom = null, ?string $dateTo = null): StreamedResponse
    {
        $data = $this->calculateForPeriod($month, $dateFrom, $dateTo);
        $period = $data['period'];
        $filename = "Q4_Staff_Commissions_{$period['short_label']}.csv";

        return response()->streamDownload(function () use ($data): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'Staff Name',
                'Role',
                'Clients',
                'Base Salary (NGN)',
                'Maintenance Commission (NGN)',
                'USSD Commission (NGN)',
                'SMS Commission (NGN)',
                'Bonus (NGN)',
                'Total Commission (NGN)',
                'Total Payable (NGN)',
                'Q4 Retained Profit (NGN)',
            ]);

            foreach (array_merge($data['pm_summaries'], $data['sales_summaries']) as $row) {
                fputcsv($out, [
                    $row['name'],
                    $row['role_label'],
                    $row['clients_count'],
                    number_format($row['base_salary'], 2, '.', ''),
                    number_format($row['maintenance_commission'], 2, '.', ''),
                    number_format($row['ussd_commission'], 2, '.', ''),
                    number_format($row['sms_commission'], 2, '.', ''),
                    number_format($row['bonus_amount'], 2, '.', ''),
                    number_format($row['total_commission'], 2, '.', ''),
                    number_format($row['total_payout'], 2, '.', ''),
                    number_format($row['q4_retained_profit'], 2, '.', ''),
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}
