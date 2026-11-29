<?php

namespace App\Services;

use App\Models\Client;
use App\Models\SmsLog;
use App\Models\Transaction;
use App\Models\UssdLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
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
                ];
            } catch (\Throwable) {
            }
        }

        $cleanMonth = trim((string) $month);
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

        $dates = UssdLog::query()
            ->when($clientId !== null, fn ($q) => $q->where('client_id', $clientId))
            ->whereNotNull('created_at')
            ->orderByDesc('created_at')
            ->limit(5000)
            ->pluck('created_at');

        foreach ($dates as $dt) {
            $c = Carbon::parse($dt);
            $months[$c->format('Y-m')] = $c->format('F Y');
        }

        krsort($months);

        $out = [];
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
        bool $includeSampleSessions = true
    ): array {
        $totalSessions = 0;
        $totalBilled = 0.0;
        $totalUpstream = 0.0;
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

        $startStr = $start->format('Y-m-d H:i:s');
        $endStr = $end->format('Y-m-d H:i:s');
        $fallbackDay = $start->format('Y-m-d');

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
                'created_at',
            ])
            ->where('client_id', $client->id)
            ->whereBetween('created_at', [$startStr, $endStr])
            ->lazyById(2000, 'id');

        foreach ($rows as $row) {
            $totalSessions++;
            $billed = round((float) ($row->client_price ?? $row->cost ?? 0), 2);
            $upstream = round((float) ($row->upstream_cost ?? 0), 4);
            $totalBilled += $billed;
            $totalUpstream += $upstream;
            $totalHops += max(1, (int) ($row->hops ?? 1));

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

            $rawDate = (string) ($row->created_at ?? '');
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
            if (! str_contains($st, 'incomplete') && ! str_contains($st, 'fail') && ! str_contains($st, 'reject')) {
                $dailyStats[$dayKey]['success']++;
            }
            $dailyStats[$dayKey]['spend'] = round($dailyStats[$dayKey]['spend'] + $billed, 2);
            if ($phone !== '') {
                $dailyStats[$dayKey]['users'][$phone] = true;
            }
        }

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
        $avgCost = $totalSessions > 0 ? round($totalBilled / $totalSessions, 2) : 0.0;
        $successRate = $totalSessions > 0 ? round(($successCount / $totalSessions) * 100, 1) : 0.0;
        $avgDurationSec = $durationCount > 0 ? round(($durationSum / $durationCount) / 1000, 1) : 0.0;
        $avgHops = $totalSessions > 0 ? round($totalHops / $totalSessions, 1) : 0.0;

        $periodTopUps = round((float) Transaction::query()
            ->where('client_id', $client->id)
            ->where('type', 'credit')
            ->whereIn(DB::raw('LOWER(status)'), ['success'])
            ->whereBetween('created_at', [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')])
            ->sum('amount'), 2);

        $periodMaintenance = round((float) Transaction::query()
            ->where('client_id', $client->id)
            ->where('type', 'debit')
            ->where('gateway', 'maintenance')
            ->whereIn(DB::raw('LOWER(status)'), ['success'])
            ->whereBetween('created_at', [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')])
            ->sum('amount'), 2);

        $periodSmsSpend = round((float) SmsLog::query()
            ->where('client_id', $client->id)
            ->whereBetween('created_at', [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')])
            ->sum('cost'), 2);

        $sampleSessions = $includeSampleSessions
            ? UssdLog::query()
                ->where('client_id', $client->id)
                ->whereBetween('created_at', [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')])
                ->orderByDesc('id')
                ->limit(25)
                ->get()
            : collect();

        $summary = [
            'client_name' => $client->name,
            'service_code' => $client->ussd_code ?: 'Unassigned',
            'total_sessions' => $totalSessions,
            'unique_users' => count($uniqueUsers),
            'total_cost' => $totalBilled,
            'avg_cost_per_session' => $avgCost,
            'success_rate' => $successRate,
            'success_count' => $successCount,
            'incomplete_count' => $incompleteCount,
            'failed_count' => $failedCount,
            'avg_duration_sec' => $avgDurationSec,
            'avg_hops' => $avgHops,
            'remaining_balance' => round((float) $client->token_balance, 2),
            'period_top_ups' => $periodTopUps,
            'period_maintenance' => $periodMaintenance,
            'period_sms_spend' => $periodSmsSpend,
            'top_numbers' => $topNumbers,
            'carrier_breakdown' => array_values($carrierStats),
            'daily_breakdown' => $dailyRows,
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
    public function writeXlsxReport(Client $client, Carbon $start, Carbon $end, string $periodLabel, string $outputPath): string
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }
        DB::disableQueryLog();

        $summary = $this->buildSummary($client, $start, $end, false, false);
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
                ['value' => 'Average Cost per Session', 'style' => 5],
                ['value' => 'NGN '.number_format($summary['avg_cost_per_session'], 2), 'style' => 4],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Success Rate', 'style' => 4],
                ['value' => number_format($summary['success_rate'], 1).'%', 'style' => 4],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Completed / Incomplete / Failed', 'style' => 5],
                ['value' => "{$summary['success_count']} / {$summary['incomplete_count']} / {$summary['failed_count']}", 'style' => 4],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Remaining Wallet Balance', 'style' => 4],
                ['value' => 'NGN '.number_format($summary['remaining_balance'], 2), 'style' => 3],
            ],
            [
                ['value' => '', 'style' => 0],
                ['value' => 'Top-Ups Credited in Period', 'style' => 5],
                ['value' => 'NGN '.number_format($summary['period_top_ups'], 2), 'style' => 4],
            ],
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
        ];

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

        $sessionRows = (function () use ($client, $start, $end): \Generator {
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
                ])
                ->where('client_id', $client->id)
                ->whereBetween('created_at', [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')])
                ->lazyByIdDesc(2000, 'id');

            foreach ($rows as $row) {
                $billed = round((float) ($row->client_price ?? $row->cost ?? 0), 4);
                $durSec = $row->duration_ms !== null ? round(((int) $row->duration_ms) / 1000).'s' : '';
                $inputText = trim((string) ($row->final_user_string ?? ''));
                if ($inputText === '' && ! in_array((string) $row->session_data, ['Main Menu', 'Session Event', 'Verified via AT CSV', 'Verified via AT CSV (Estimated)'], true)) {
                    $inputText = trim((string) ($row->session_data ?? ''));
                }

                yield [
                    ['value' => $this->formatDisplayDateTime($row->created_at ? (string) $row->created_at : null)],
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
            [4, 34, 24, 24, 22],
            $sessionHeaders,
            $sessionRows,
            [24, 40, 15, 18, 8, 16, 12, 16, 14, 26]
        );
    }

    public function streamXlsxDownload(Client $client, Carbon $start, Carbon $end, string $periodLabel, string $shortLabel): BinaryFileResponse
    {
        $slug = Str::slug($client->name) ?: "client_{$client->id}";
        $filename = "{$slug}_{$shortLabel}_UssdSessions_Report.xlsx";
        $tmpDir = $this->temporaryReportDir();
        $tmpPath = $tmpDir.DIRECTORY_SEPARATOR.'q4_monthly_'.bin2hex(random_bytes(8)).'.xlsx';

        $this->writeXlsxReport($client, $start, $end, $periodLabel, $tmpPath);

        return response()
            ->download($tmpPath, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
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
     * Automatically generate and store monthly .xlsx reports for all active or active-traffic clients.
     *
     * @return array{month: string, generated: int, files: array<int, string>}
     */
    public function generateMonthlyArchive(?string $month = null): array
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
        foreach ($clients as $client) {
            $hasTraffic = UssdLog::query()
                ->where('client_id', $client->id)
                ->whereBetween('created_at', [$period['start']->format('Y-m-d H:i:s'), $period['end']->format('Y-m-d H:i:s')])
                ->exists();

            if (! $hasTraffic && empty($client->ussd_code)) {
                continue;
            }

            $slug = Str::slug($client->name) ?: "client_{$client->id}";
            $relPath = "monthly_reports/{$targetMonth}/{$client->id}_{$slug}_{$period['short_label']}_UssdSessions_Report.xlsx";
            $fullPath = Storage::disk('local')->path($relPath);
            $this->writeXlsxReport($client, $period['start'], $period['end'], $period['label'], $fullPath);
            $files[] = $relPath;
        }

        return [
            'month' => $targetMonth,
            'generated' => count($files),
            'files' => $files,
        ];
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
