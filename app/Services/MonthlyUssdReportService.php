<?php

namespace App\Services;

use App\Mail\MonthlyReportMail;
use App\Models\AirtimeLog;
use App\Models\Client;
use App\Models\SmsLog;
use App\Models\Transaction;
use App\Models\UssdLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MonthlyUssdReportService
{
    public function __construct(
        protected XlsxReportWriter $xlsxWriter
    ) {}

    /**
     * Resolve start/end Carbon dates and display labels from month ("YYYY-MM") or explicit date range.
     *
     * @return array{month: string, label: string, short_label: string, start: Carbon, end: Carbon, is_custom: bool}
     */
    public function resolvePeriod(?string $month = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $df = trim((string) $dateFrom);
        $dt = trim((string) $dateTo);

        if ($df !== '' || $dt !== '') {
            try {
                if ($df !== '' && $dt !== '') {
                    $start = Carbon::parse($df)->startOfDay();
                    $end = Carbon::parse($dt)->endOfDay();
                } elseif ($df !== '') {
                    $start = Carbon::parse($df)->startOfDay();
                    $end = $start->copy()->endOfMonth();
                } else {
                    $end = Carbon::parse($dt)->endOfDay();
                    $start = $end->copy()->startOfMonth();
                }

                if ($end->lt($start)) {
                    [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
                }

                return [
                    'month' => $start->format('Y-m'),
                    'label' => $start->format('M j, Y').' – '.$end->format('M j, Y'),
                    'short_label' => $start->format('Y-m-d').'_to_'.$end->format('Y-m-d'),
                    'start' => $start,
                    'end' => $end,
                    'is_custom' => true,
                    'is_all' => false,
                ];
            } catch (\Throwable) {
            }
        }

        $cleanMonth = strtolower(trim((string) $month));
        if ($cleanMonth === 'all') {
            return [
                'month' => 'all',
                'label' => 'All Recorded Dates',
                'short_label' => 'All_Dates',
                'start' => Carbon::create(2020, 1, 1, 0, 0, 0),
                'end' => now()->endOfDay(),
                'is_custom' => false,
                'is_all' => true,
            ];
        }

        if (preg_match('/^\d{4}-\d{2}$/', $cleanMonth) === 1) {
            try {
                $start = Carbon::createFromFormat('Y-m-d H:i:s', "{$cleanMonth}-01 00:00:00");
                $end = $start->copy()->endOfMonth();

                return [
                    'month' => $cleanMonth,
                    'label' => $start->format('F Y'),
                    'short_label' => $start->format('F_Y'),
                    'start' => $start,
                    'end' => $end,
                    'is_custom' => false,
                    'is_all' => false,
                ];
            } catch (\Throwable) {
            }
        }

        $start = now()->startOfMonth();
        $end = now()->endOfMonth();

        return [
            'month' => $start->format('Y-m'),
            'label' => $start->format('F Y'),
            'short_label' => $start->format('F_Y'),
            'start' => $start,
            'end' => $end,
            'is_custom' => false,
            'is_all' => false,
        ];
    }

    /**
     * List recent months plus any months with recorded USSD sessions for selectors.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function availableMonths(?int $clientId = null): array
    {
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $m = now()->subMonthsNoOverflow($i);
            $key = $m->format('Y-m');
            $months[$key] = $m->format('F Y');
        }

        $tsExpr = UssdLog::effectiveTimestampSql();
        $yearMonths = DB::table('ussd_logs')
            ->when($clientId !== null, fn ($q) => $q->where('client_id', $clientId))
            ->whereRaw("{$tsExpr} IS NOT NULL")
            ->selectRaw("DISTINCT SUBSTR({$tsExpr}, 1, 7) as ym")
            ->pluck('ym');

        foreach ($yearMonths as $ym) {
            $ymStr = trim((string) $ym);
            if (preg_match('/^\d{4}-\d{2}$/', $ymStr) === 1 && ! isset($months[$ymStr])) {
                try {
                    $c = Carbon::createFromFormat('Y-m-d', "{$ymStr}-01");
                    $months[$ymStr] = $c->format('F Y');
                } catch (\Throwable) {
                }
            }
        }

        krsort($months);

        $out = [
            ['value' => 'all', 'label' => 'All Recorded Dates (Full Statement)'],
        ];
        foreach ($months as $val => $lbl) {
            $out[] = ['value' => $val, 'label' => $lbl];
        }

        return $out;
    }

    /**
     * Build complete Dashboard Summary + Wallet Position + Top 5 Numbers + Breakdown for a client period.
     *
     * @return array<string, mixed>
     */
    public function buildSummary(
        Client $client,
        Carbon $start,
        Carbon $end,
        bool $includeAdminMetrics = false,
        bool $includeSampleSessions = true,
        bool $allDates = false
    ): array {
        $totalSessions = 0;
        $totalBilled = 0.0;
        $totalUpstream = 0.0;
        $reconciledSessions = 0;
        $reconciledCost = 0.0;
        $directSessions = 0;
        $directCost = 0.0;
        $successCount = 0;
        $incompleteCount = 0;
        $failedCount = 0;
        $totalHops = 0;
        $durationSum = 0;
        $durationCount = 0;

        $uniqueUsers = [];
        $phoneStats = [];
        $carrierStats = [];
        $dailyStats = [];
        $hopDepthStats = [];
        $pathStats = [];

        $startStr = $start->format('Y-m-d H:i:s');
        $endStr = $end->format('Y-m-d H:i:s');
        $fallbackDay = $allDates ? 'Undated' : $start->format('Y-m-d');
        $tsExpr = UssdLog::effectiveTimestampSql();

        $rows = DB::table('ussd_logs')
            ->select([
                'id',
                'phone_number',
                'client_price',
                'cost',
                'upstream_cost',
                'hops',
                'duration_ms',
                'network_name',
                'status',
                'session_data',
                'final_user_string',
                'created_at',
                'logged_at',
                'reconciled_at',
            ])
            ->where('client_id', $client->id)
            ->when(! $allDates, fn ($q) => $q->whereRaw("{$tsExpr} BETWEEN ? AND ?", [$startStr, $endStr]))
            ->lazyById(2000, 'id');

        foreach ($rows as $row) {
            $totalSessions++;
            $billed = round(UssdLog::resolveBilledAmount($row->client_price, $row->cost), 2);
            $upstream = round((float) ($row->upstream_cost ?? 0), 4);
            $totalBilled += $billed;
            $totalUpstream += $upstream;
            $totalHops += max(1, (int) ($row->hops ?? 1));

            if ($row->reconciled_at !== null || $upstream > 0) {
                $reconciledSessions++;
                $reconciledCost += $billed;
            } else {
                $directSessions++;
                $directCost += $billed;
            }

            if ($row->duration_ms !== null) {
                $durationSum += (int) $row->duration_ms;
                $durationCount++;
            }

            $st = strtolower(trim((string) ($row->status ?? 'Success')));
            if (str_contains($st, 'incomplete')) {
                $incompleteCount++;
            } elseif (str_contains($st, 'fail') || str_contains($st, 'reject') || str_contains($st, 'error')) {
                $failedCount++;
            } else {
                $successCount++;
            }

            $phone = $this->formatReportPhone((string) ($row->phone_number ?? ''));
            if ($phone !== '') {
                $uniqueUsers[$phone] = true;
                if (! isset($phoneStats[$phone])) {
                    $phoneStats[$phone] = ['phone_number' => $phone, 'session_count' => 0, 'total_spend' => 0.0];
                }
                $phoneStats[$phone]['session_count']++;
                $phoneStats[$phone]['total_spend'] = round($phoneStats[$phone]['total_spend'] + $billed, 2);
            }

            $carrier = trim((string) ($row->network_name ?? '')) ?: 'Other';
            if (! isset($carrierStats[$carrier])) {
                $carrierStats[$carrier] = ['carrier' => $carrier, 'sessions' => 0, 'spend' => 0.0];
            }
            $carrierStats[$carrier]['sessions']++;
            $carrierStats[$carrier]['spend'] = round($carrierStats[$carrier]['spend'] + $billed, 2);

            $rawDate = $this->resolveEffectiveRawTimestamp($row);
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $rawDate, $dateMatch) === 1) {
                $dayKey = $dateMatch[0];
            } elseif ($rawDate !== '') {
                try {
                    $dayKey = Carbon::parse($rawDate)->format('Y-m-d');
                } catch (\Throwable) {
                    $dayKey = $fallbackDay;
                }
            } else {
                $dayKey = $fallbackDay;
            }
            if (! isset($dailyStats[$dayKey])) {
                $dailyStats[$dayKey] = [
                    'date' => $dayKey,
                    'sessions' => 0,
                    'success' => 0,
                    'spend' => 0.0,
                    'users' => [],
                ];
            }
            $dailyStats[$dayKey]['sessions']++;
            $isSuccessRow = ! str_contains($st, 'incomplete') && ! str_contains($st, 'fail') && ! str_contains($st, 'reject') && ! str_contains($st, 'error');
            if ($isSuccessRow) {
                $dailyStats[$dayKey]['success']++;
            }
            $dailyStats[$dayKey]['spend'] = round($dailyStats[$dayKey]['spend'] + $billed, 2);
            if ($phone !== '') {
                $dailyStats[$dayKey]['users'][$phone] = true;
            }

            $hopCount = max(1, (int) ($row->hops ?? 1));
            $depthBucket = $hopCount >= 4 ? '4+' : (string) $hopCount;
            if (! isset($hopDepthStats[$depthBucket])) {
                $hopDepthStats[$depthBucket] = ['depth' => $depthBucket, 'sessions' => 0, 'completed' => 0, 'dropped' => 0];
            }
            $hopDepthStats[$depthBucket]['sessions']++;
            if ($isSuccessRow) {
                $hopDepthStats[$depthBucket]['completed']++;
            } else {
                $hopDepthStats[$depthBucket]['dropped']++;
            }

            $rawPath = trim((string) ($row->final_user_string ?? ''));
            if ($rawPath === '') {
                $sd = trim((string) ($row->session_data ?? ''));
                $rawPath = in_array($sd, ['', 'Main Menu', 'Session Event', 'Verified via AT CSV', 'Verified via AT CSV (Estimated)'], true)
                    ? '(Root Menu)'
                    : $sd;
            }
            if (! isset($pathStats[$rawPath])) {
                $pathStats[$rawPath] = ['path' => $rawPath, 'sessions' => 0, 'completed' => 0, 'dropped' => 0, 'spend' => 0.0];
            }
            $pathStats[$rawPath]['sessions']++;
            if ($isSuccessRow) {
                $pathStats[$rawPath]['completed']++;
            } else {
                $pathStats[$rawPath]['dropped']++;
            }
            $pathStats[$rawPath]['spend'] = round($pathStats[$rawPath]['spend'] + $billed, 2);
        }

        $hopFunnel = [];
        foreach (['1', '2', '3', '4+'] as $bucket) {
            if (isset($hopDepthStats[$bucket])) {
                $b = $hopDepthStats[$bucket];
                $hopFunnel[] = [
                    'label' => $bucket === '4+' ? '4+ Hops' : ($bucket === '1' ? '1 Hop (Entry)' : "{$bucket} Hops"),
                    'sessions' => $b['sessions'],
                    'completed' => $b['completed'],
                    'dropped' => $b['dropped'],
                    'completion_rate' => $b['sessions'] > 0 ? round(($b['completed'] / $b['sessions']) * 100, 1) : 0.0,
                ];
            }
        }

        usort($pathStats, fn (array $a, array $b) => $b['sessions'] <=> $a['sessions']);
        $topPaths = array_map(function (array $p): array {
            return [
                'path' => $p['path'],
                'sessions' => $p['sessions'],
                'completed' => $p['completed'],
                'dropped' => $p['dropped'],
                'completion_rate' => $p['sessions'] > 0 ? round(($p['completed'] / $p['sessions']) * 100, 1) : 0.0,
                'spend' => $p['spend'],
            ];
        }, array_slice($pathStats, 0, 8));

        usort($phoneStats, fn (array $a, array $b) => $b['session_count'] <=> $a['session_count'] ?: ($b['total_spend'] <=> $a['total_spend']));
        $topNumbers = array_slice($phoneStats, 0, 5);

        uasort($carrierStats, fn (array $a, array $b) => $b['sessions'] <=> $a['sessions']);
        krsort($dailyStats);
        $dailyRows = array_map(function (array $d): array {
            return [
                'date' => $d['date'],
                'sessions' => $d['sessions'],
                'success' => $d['success'],
                'unique_users' => count($d['users']),
                'spend' => $d['spend'],
            ];
        }, array_values($dailyStats));

        $totalBilled = round($totalBilled, 2);
        $reconciledCost = round($reconciledCost, 2);
        $directCost = round($directCost, 2);
        $avgCost = $totalSessions > 0 ? round($totalBilled / $totalSessions, 2) : 0.0;
        $successRate = $totalSessions > 0 ? round(($successCount / $totalSessions) * 100, 1) : 0.0;
        $avgDurationSec = $durationCount > 0 ? round(($durationSum / $durationCount) / 1000, 1) : 0.0;
        $avgHops = $totalSessions > 0 ? round($totalHops / $totalSessions, 1) : 0.0;

        $periodCreditRows = Transaction::query()
            ->where('client_id', $client->id)
            ->where('type', 'credit')
            ->whereIn(DB::raw('LOWER(status)'), ['success'])
            ->when(! $allDates, fn ($q) => $q->whereBetween('created_at', [$startStr, $endStr]))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'reference', 'amount', 'tokens_purchased', 'gateway', 'notes', 'created_at']);

        $periodTopUpItems = [];
        $periodTopUps = 0.0;
        foreach ($periodCreditRows as $tx) {
            $credited = $this->resolveCreditedTopUpAmount($tx);
            $periodTopUps = round($periodTopUps + $credited, 2);
            $periodTopUpItems[] = [
                'date' => $tx->created_at ? Carbon::parse($tx->created_at)->format('Y-m-d H:i') : '—',
                'reference' => (string) ($tx->reference ?? ''),
                'gateway' => (string) ($tx->gateway ?: 'manual'),
                'amount_paid' => round((float) $tx->amount, 2),
                'credited_amount' => $credited,
                'notes' => (string) ($tx->notes ?? ''),
            ];
        }

        $latestCreditTx = $periodCreditRows->first() ?? Transaction::query()
            ->where('client_id', $client->id)
            ->where('type', 'credit')
            ->whereIn(DB::raw('LOWER(status)'), ['success'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first(['id', 'reference', 'amount', 'tokens_purchased', 'gateway', 'notes', 'created_at']);

        $lastTopUp = $latestCreditTx ? [
            'amount' => $this->resolveCreditedTopUpAmount($latestCreditTx),
            'amount_paid' => round((float) $latestCreditTx->amount, 2),
            'date' => $latestCreditTx->created_at ? Carbon::parse($latestCreditTx->created_at)->format('M j, Y') : '—',
            'reference' => (string) ($latestCreditTx->reference ?? ''),
            'gateway' => (string) ($latestCreditTx->gateway ?: 'manual'),
        ] : null;

        $periodMaintenance = round((float) Transaction::query()
            ->where('client_id', $client->id)
            ->where('type', 'debit')
            ->whereIn('gateway', ['maintenance', 'maintenance_fee'])
            ->whereIn(DB::raw('LOWER(status)'), ['success'])
            ->when(! $allDates, fn ($q) => $q->whereBetween('created_at', [$startStr, $endStr]))
            ->sum('amount'), 2);

        $periodSmsSpend = round((float) SmsLog::query()
            ->where('client_id', $client->id)
            ->when(! $allDates, fn ($q) => $q->whereBetween('created_at', [$startStr, $endStr]))
            ->sum('cost'), 2);

        $periodAirtimeSpend = round((float) AirtimeLog::query()
            ->where('client_id', $client->id)
            ->when(! $allDates, fn ($q) => $q->whereBetween('created_at', [$startStr, $endStr]))
            ->sum('amount'), 2);

        $outsideSessions = 0;
        $outsideCost = 0.0;
        if (! $allDates) {
            $billedSql = UssdLog::effectiveBilledSql();
            $outsideAgg = DB::table('ussd_logs')
                ->where('client_id', $client->id)
                ->whereRaw("({$tsExpr} IS NULL OR {$tsExpr} < ? OR {$tsExpr} > ?)", [$startStr, $endStr])
                ->selectRaw('COUNT(*) as cnt')
                ->selectRaw("COALESCE(SUM({$billedSql}), 0) as total_cost")
                ->first();
            $outsideSessions = (int) ($outsideAgg->cnt ?? 0);
            $outsideCost = round((float) ($outsideAgg->total_cost ?? 0), 2);
        }

        $sampleSessions = $includeSampleSessions
            ? UssdLog::query()
                ->where('client_id', $client->id)
                ->when(! $allDates, fn ($q) => $q->whereRaw("{$tsExpr} BETWEEN ? AND ?", [$startStr, $endStr]))
                ->orderByRaw("{$tsExpr} DESC")
                ->orderByDesc('id')
                ->limit(25)
                ->get()
            : collect();

        $totalPeriodDeductions = round($totalBilled + $periodMaintenance + $periodSmsSpend + $periodAirtimeSpend, 2);

        $summary = [
            'client_name' => $client->name,
            'service_code' => $client->ussd_code ?: 'Unassigned',
            'total_sessions' => $totalSessions,
            'unique_users' => count($uniqueUsers),
            'total_cost' => $totalBilled,
            'reconciled_sessions' => $reconciledSessions,
            'reconciled_cost' => $reconciledCost,
            'direct_sessions' => $directSessions,
            'direct_cost' => $directCost,
            'avg_cost_per_session' => $avgCost,
            'success_rate' => $successRate,
            'success_count' => $successCount,
            'incomplete_count' => $incompleteCount,
            'failed_count' => $failedCount,
            'avg_duration_sec' => $avgDurationSec,
            'avg_hops' => $avgHops,
            'remaining_balance' => round((float) $client->token_balance, 2),
            'period_top_ups' => $periodTopUps,
            'period_top_up_count' => count($periodTopUpItems),
            'period_top_up_items' => array_slice($periodTopUpItems, 0, 25),
            'last_top_up' => $lastTopUp,
            'period_maintenance' => $periodMaintenance,
            'period_sms_spend' => $periodSmsSpend,
            'period_airtime_spend' => $periodAirtimeSpend,
            'total_period_deductions' => $totalPeriodDeductions,
            'outside_period_ussd_sessions' => $outsideSessions,
            'outside_period_ussd_cost' => $outsideCost,
            'all_time_ussd_sessions' => $totalSessions + $outsideSessions,
            'all_time_ussd_cost' => round($totalBilled + $outsideCost, 2),
            'top_numbers' => $topNumbers,
            'carrier_breakdown' => array_values($carrierStats),
            'daily_breakdown' => $dailyRows,
            'hop_funnel' => $hopFunnel,
            'top_paths' => $topPaths,
            'sample_sessions' => $sampleSessions,
        ];

        if ($includeAdminMetrics) {
            $summary['admin_upstream_cost'] = round($totalUpstream, 2);
            $summary['admin_net_margin'] = round($totalBilled - $totalUpstream, 2);
        }

        return $summary;
    }

    /**
     * Build and save a two-sheet Excel (.xlsx) workbook modeled on August_UssdSessions_Report.xlsx.
     */
    public function writeXlsxReport(Client $client, Carbon $start, Carbon $end, string $periodLabel, string $outputPath, bool $allDates = false): string
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }
        DB::disableQueryLog();

        $summary = $this->buildSummary($client, $start, $end, false, false, $allDates);
        $title = "{$periodLabel} USSD Traffic & Cost Dashboard";

        $summaryRows = [
            [
                ['value' => '', 'style' => 0],
                ['value' => $title, 'style' => 1],
                ['value' => '', 'style' => 1],
                ['value' => '', 'style' => 1],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Client Account', 'style' => 4],
                ['value' => $client->name.' ('.($client->ussd_code ?: 'No Shortcode').')', 'style' => 3],
                ['value' => 'Generated: '.now()->format('F j, Y g:i A'), 'style' => 4],
            ],
            [],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Total Sessions', 'style' => 4],
                ['value' => $summary['total_sessions'], 'type' => 'n', 'style' => 6],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Unique Users', 'style' => 5],
                ['value' => $summary['unique_users'], 'type' => 'n', 'style' => 6],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Total Adjusted Cost', 'style' => 4],
                ['value' => 'NGN '.number_format($summary['total_cost'], 2), 'style' => 3],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'AT-Verified / Reconciled Charges', 'style' => 5],
                ['value' => $summary['reconciled_sessions'].' session(s) — NGN '.number_format($summary['reconciled_cost'], 2), 'style' => 4],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Average Cost per Session', 'style' => 4],
                ['value' => 'NGN '.number_format($summary['avg_cost_per_session'], 2), 'style' => 4],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Success Rate', 'style' => 5],
                ['value' => number_format($summary['success_rate'], 1).'%', 'style' => 4],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Completed / Incomplete / Failed', 'style' => 4],
                ['value' => "{$summary['success_count']} / {$summary['incomplete_count']} / {$summary['failed_count']}", 'style' => 4],
            ],
        ];

        if ($summary['period_maintenance'] > 0) {
            $summaryRows[] = [
                ['value' => '', 'style' => 0],
                ['value' => 'Monthly Maintenance Fee (Period)', 'style' => 5],
                ['value' => 'NGN '.number_format($summary['period_maintenance'], 2), 'style' => 4],
            ];
        }

        if (($summary['period_sms_spend'] + $summary['period_airtime_spend']) > 0) {
            $summaryRows[] = [
                ['value' => '', 'style' => 0],
                ['value' => 'SMS & Airtime Spend (Period)', 'style' => 4],
                ['value' => 'NGN '.number_format($summary['period_sms_spend'] + $summary['period_airtime_spend'], 2), 'style' => 4],
            ];
        }

        $summaryRows[] = [
            ['value' => '', 'style' => 0],
            ['value' => 'Total Period Deductions', 'style' => 5],
            ['value' => 'NGN '.number_format($summary['total_period_deductions'], 2), 'style' => 3],
        ];

        if (! $allDates && $summary['outside_period_ussd_sessions'] > 0) {
            $summaryRows[] = [
                ['value' => '', 'style' => 0],
                ['value' => 'Outside-Period USSD Charges (In Balance)', 'style' => 4],
                ['value' => $summary['outside_period_ussd_sessions'].' session(s) — NGN '.number_format($summary['outside_period_ussd_cost'], 2), 'style' => 4],
            ];
        }

        $topUpSummaryRows = [
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Remaining Wallet Balance', 'style' => 5],
                ['value' => 'NGN '.number_format($summary['remaining_balance'], 2), 'style' => 3],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Top-Ups Credited in Period ('.$summary['period_top_up_count'].' tx)', 'style' => 4],
                ['value' => 'NGN '.number_format($summary['period_top_ups'], 2), 'style' => 4],
            ],
        ];

        if (! empty($summary['last_top_up'])) {
            $lt = $summary['last_top_up'];
            $topUpSummaryRows[] = [
                ['value' => '', 'style' => 0],
                ['value' => 'Last Top-Up Recorded', 'style' => 5],
                ['value' => 'NGN '.number_format($lt['amount'], 2).' ('.$lt['date'].($lt['reference'] !== '' ? ' · '.$lt['reference'] : '').')', 'style' => 4],
            ];
        }

        if ($summary['period_top_up_count'] > 1) {
            $topUpSummaryRows[] = [];
            $topUpSummaryRows[] = [
                ['value' => '', 'style' => 0],
                ['value' => 'Period Top-Ups Breakdown', 'style' => 7],
            ];
            $topUpSummaryRows[] = [
                ['value' => '', 'style' => 0],
                ['value' => 'Date / Gateway', 'style' => 2],
                ['value' => 'Reference', 'style' => 2],
                ['value' => 'Credited Amount (NGN)', 'style' => 2],
            ];
            foreach ($summary['period_top_up_items'] as $idx => $item) {
                $st = ($idx % 2 === 1) ? 5 : 4;
                $topUpSummaryRows[] = [
                    ['value' => '', 'style' => 0],
                    ['value' => $item['date'].' ('.strtoupper($item['gateway']).')', 'style' => $st],
                    ['value' => $item['reference'], 'style' => $st],
                    ['value' => 'NGN '.number_format($item['credited_amount'], 2), 'style' => $st],
                ];
            }
        }

        $summaryRows = array_merge($summaryRows, $topUpSummaryRows, [
            [],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Top 5 Most Active Phone Numbers', 'style' => 7],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Phone Number', 'style' => 2],
                ['value' => 'Session Count', 'style' => 2],
                ['value' => 'Total Cost (NGN)', 'style' => 2],
            ],
        ]);

        foreach ($summary['top_numbers'] as $idx => $item) {
            $st = ($idx % 2 === 1) ? 5 : 4;
            $summaryRows[] = [
                ['value' => '', 'style' => 0],
                ['value' => $item['phone_number'], 'style' => $st],
                ['value' => $item['session_count'], 'type' => 'n', 'style' => 6],
                ['value' => 'NGN '.number_format($item['total_spend'], 2), 'style' => $st],
            ];
        }

        if (! empty($summary['carrier_breakdown'])) {
            $summaryRows[] = [];
            $summaryRows[] = [
                ['value' => '', 'style' => 0],
                ['value' => 'Telco / Network Breakdown', 'style' => 7],
            ];
            $summaryRows[] = [
                ['value' => '', 'style' => 0],
                ['value' => 'Network', 'style' => 2],
                ['value' => 'Session Count', 'style' => 2],
                ['value' => 'Total Cost (NGN)', 'style' => 2],
            ];
            foreach ($summary['carrier_breakdown'] as $idx => $c) {
                $st = ($idx % 2 === 1) ? 5 : 4;
                $summaryRows[] = [
                    ['value' => '', 'style' => 0],
                    ['value' => $c['carrier'], 'style' => $st],
                    ['value' => $c['sessions'], 'type' => 'n', 'style' => 6],
                    ['value' => 'NGN '.number_format($c['spend'], 2), 'style' => $st],
                ];
            }
        }

        if (! empty($summary['daily_breakdown'])) {
            $summaryRows[] = [];
            $summaryRows[] = [
                ['value' => '', 'style' => 0],
                ['value' => 'Daily Usage Summary', 'style' => 7],
            ];
            $summaryRows[] = [
                ['value' => '', 'style' => 0],
                ['value' => 'Date', 'style' => 2],
                ['value' => 'Sessions', 'style' => 2],
                ['value' => 'Unique Users', 'style' => 2],
                ['value' => 'Total Cost (NGN)', 'style' => 2],
            ];
            foreach ($summary['daily_breakdown'] as $idx => $d) {
                $st = ($idx % 2 === 1) ? 5 : 4;
                $summaryRows[] = [
                    ['value' => '', 'style' => 0],
                    ['value' => $d['date'], 'style' => $st],
                    ['value' => $d['sessions'], 'type' => 'n', 'style' => 6],
                    ['value' => $d['unique_users'], 'type' => 'n', 'style' => 6],
                    ['value' => 'NGN '.number_format($d['spend'], 2), 'style' => $st],
                ];
            }
        }

        $sessionHeaders = [
            'Date',
            'SessionId',
            'Service Code',
            'Phone Number',
            'Hops',
            'Hops Metadata',
            'Duration',
            'Cost',
            'Status',
            'Input',
        ];

        $tsExpr = UssdLog::effectiveTimestampSql();
        $sessionRows = (function () use ($client, $start, $end, $allDates, $tsExpr): \Generator {
            $rows = DB::table('ussd_logs')
                ->select([
                    'id',
                    'session_id',
                    'service_code',
                    'phone_number',
                    'hops',
                    'network_name',
                    'duration_ms',
                    'client_price',
                    'cost',
                    'status',
                    'session_data',
                    'final_user_string',
                    'created_at',
                    'logged_at',
                    'reconciled_at',
                ])
                ->where('client_id', $client->id)
                ->when(! $allDates, fn ($q) => $q->whereRaw("{$tsExpr} BETWEEN ? AND ?", [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')]))
                ->orderByRaw("{$tsExpr} DESC")
                ->orderByDesc('id')
                ->lazy(2000);

            foreach ($rows as $row) {
                $billed = UssdLog::resolveBilledAmount($row->client_price, $row->cost);
                $durSec = $row->duration_ms !== null ? round(((int) $row->duration_ms) / 1000).'s' : '';
                $inputText = trim((string) ($row->final_user_string ?? ''));
                if ($inputText === '' && ! in_array((string) $row->session_data, ['Main Menu', 'Session Event', 'Verified via AT CSV', 'Verified via AT CSV (Estimated)'], true)) {
                    $inputText = trim((string) ($row->session_data ?? ''));
                }

                $rawTs = $this->resolveEffectiveRawTimestamp($row);

                yield [
                    ['value' => $this->formatDisplayDateTime($rawTs !== '' ? $rawTs : null)],
                    ['value' => (string) ($row->session_id ?? '')],
                    ['value' => (string) ($row->service_code ?: $client->ussd_code ?: '')],
                    ['value' => $this->formatReportPhone((string) ($row->phone_number ?? ''))],
                    ['value' => max(1, (int) ($row->hops ?? 1)), 'type' => 'n'],
                    ['value' => (string) ($row->network_name ?? '')],
                    ['value' => $durSec],
                    ['value' => 'NGN '.number_format($billed, 4, '.', '')],
                    ['value' => (string) ($row->status ?: 'Success')],
                    ['value' => $inputText],
                ];
            }
        })();

        return $this->xlsxWriter->writeWorkbook(
            $outputPath,
            $summaryRows,
            [4, 38, 30, 24, 22],
            $sessionHeaders,
            $sessionRows,
            [24, 40, 15, 18, 8, 16, 12, 16, 14, 26]
        );
    }

    public function streamXlsxDownload(Client $client, Carbon $start, Carbon $end, string $periodLabel, string $shortLabel, bool $allDates = false): BinaryFileResponse
    {
        $slug = Str::slug($client->name) ?: "client_{$client->id}";
        $filename = "{$slug}_{$shortLabel}_UssdSessions_Report.xlsx";
        $tmpDir = $this->temporaryReportDir();
        $tmpPath = $tmpDir.DIRECTORY_SEPARATOR.'q4_monthly_'.bin2hex(random_bytes(8)).'.xlsx';

        $this->writeXlsxReport($client, $start, $end, $periodLabel, $tmpPath, $allDates);

        return response()
            ->download($tmpPath, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    protected function resolveEffectiveRawTimestamp(object $row): string
    {
        $created = trim((string) ($row->created_at ?? ''));
        $logged = trim((string) ($row->logged_at ?? ''));
        $reconciled = trim((string) ($row->reconciled_at ?? ''));

        if ($created === '') {
            return $logged !== '' ? $logged : $reconciled;
        }

        if ($logged !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $created) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}/', $logged) === 1) {
                if (strcmp($logged, $created) < 0) {
                    return $logged;
                }
            } else {
                try {
                    if (Carbon::parse($logged)->lt(Carbon::parse($created))) {
                        return $logged;
                    }
                } catch (\Throwable) {
                }
            }
        }

        return $created;
    }

    protected function temporaryReportDir(): string
    {
        $candidates = [
            storage_path('app'.DIRECTORY_SEPARATOR.'monthly_reports_tmp'),
            storage_path('framework'.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'monthly_reports_tmp'),
            rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'q4_monthly_reports_tmp',
        ];

        $chosen = null;
        foreach ($candidates as $dir) {
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            if (! is_dir($dir)) {
                continue;
            }
            $probe = $dir.DIRECTORY_SEPARATOR.'.q4_probe_'.bin2hex(random_bytes(4));
            $fp = @fopen($probe, 'wb');
            if ($fp !== false) {
                fclose($fp);
                @unlink($probe);
                $chosen = $dir;
                break;
            }
        }

        if ($chosen === null) {
            throw new RuntimeException('No writable directory available for temporary monthly XLSX reports.');
        }

        // Purge stale aborted temp files older than 2 hours so storage/app never fills up.
        $cutoff = time() - 7200;
        $entries = @scandir($chosen);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $full = $chosen.DIRECTORY_SEPARATOR.$entry;
                if (is_file($full) && (@filemtime($full) ?: time()) < $cutoff) {
                    @unlink($full);
                }
            }
        }

        return $chosen;
    }

    protected function formatDisplayDateTime(?string $raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $raw) === 1) {
            $ts = strtotime($raw);
            if ($ts !== false) {
                return date('F j, Y g:i A', $ts);
            }
        }

        try {
            return Carbon::parse($raw)->format('F j, Y g:i A');
        } catch (\Throwable) {
            return $raw;
        }
    }

    /**
     * Generate, attach, and email the Excel report directly to the client's registered email.
     */
    public function sendClientMonthlyReport(Client $client, Carbon $start, Carbon $end, string $periodLabel, string $shortLabel, bool $allDates = false): string
    {
        if (empty($client->email)) {
            throw new RuntimeException("Client {$client->name} does not have an email address configured.");
        }

        $slug = Str::slug($client->name) ?: "client_{$client->id}";
        $attachmentName = "{$slug}_{$shortLabel}_UssdSessions_Report.xlsx";
        $tmpPath = $this->temporaryReportDir().DIRECTORY_SEPARATOR.'mail_'.bin2hex(random_bytes(8)).'.xlsx';

        try {
            $summary = $this->buildSummary($client, $start, $end, false, false, $allDates);
            $this->writeXlsxReport($client, $start, $end, $periodLabel, $tmpPath, $allDates);

            Mail::to($client->email)->send(new MonthlyReportMail(
                $client,
                $periodLabel,
                $summary,
                $tmpPath,
                $attachmentName
            ));
        } finally {
            @unlink($tmpPath);
        }

        return $attachmentName;
    }

    /**
     * Automatically generate and store monthly .xlsx reports for all active or active-traffic clients.
     *
     * @return array{month: string, generated: int, emailed: int, files: array<int, string>}
     */
    public function generateMonthlyArchive(?string $month = null, bool $emailClients = false): array
    {
        $targetMonth = $month && preg_match('/^\d{4}-\d{2}$/', $month) === 1
            ? $month
            : now()->subMonthNoOverflow()->format('Y-m');

        $period = $this->resolvePeriod($targetMonth);

        $clients = Client::query()
            ->where(fn ($q) => $q->where('is_admin', false)->orWhereNull('is_admin'))
            ->where('status', 'active')
            ->orderBy('id')
            ->get();

        $files = [];
        $emailed = 0;
        $tsExpr = UssdLog::effectiveTimestampSql();
        foreach ($clients as $client) {
            $hasTraffic = UssdLog::query()
                ->where('client_id', $client->id)
                ->whereRaw("{$tsExpr} BETWEEN ? AND ?", [$period['start']->format('Y-m-d H:i:s'), $period['end']->format('Y-m-d H:i:s')])
                ->exists();

            if (! $hasTraffic && empty($client->ussd_code)) {
                continue;
            }

            $slug = Str::slug($client->name) ?: "client_{$client->id}";
            $attachmentName = "{$client->id}_{$slug}_{$period['short_label']}_UssdSessions_Report.xlsx";
            $relPath = "monthly_reports/{$targetMonth}/{$attachmentName}";
            $fullPath = Storage::disk('local')->path($relPath);
            $this->writeXlsxReport($client, $period['start'], $period['end'], $period['label'], $fullPath);
            $files[] = $relPath;

            if ($emailClients && ! empty($client->email)) {
                try {
                    $summary = $this->buildSummary($client, $period['start'], $period['end'], false, false, false);
                    Mail::to($client->email)->send(new MonthlyReportMail(
                        $client,
                        $period['label'],
                        $summary,
                        $fullPath,
                        "{$slug}_{$period['short_label']}_UssdSessions_Report.xlsx"
                    ));
                    $emailed++;
                } catch (\Throwable $e) {
                    Log::warning('Failed emailing monthly USSD report', [
                        'client_id' => $client->id,
                        'email' => $client->email,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return [
            'month' => $targetMonth,
            'generated' => count($files),
            'emailed' => $emailed,
            'files' => $files,
        ];
    }

    protected function resolveCreditedTopUpAmount(Transaction $tx): float
    {
        $amount = round((float) $tx->amount, 2);
        $tokens = (int) ($tx->tokens_purchased ?? 0);

        if ($tokens > 0 && abs($tokens - $amount) >= 1.0) {
            return round((float) $tokens, 2);
        }

        return $amount;
    }

    protected function formatReportPhone(string $rawPhone): string
    {
        $trimmed = trim($rawPhone);
        if ($trimmed === '') {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return '234'.substr($digits, 1);
        }
        if (str_starts_with($digits, '234') && strlen($digits) >= 13) {
            return $digits;
        }

        return ltrim($trimmed, '+');
    }
}
