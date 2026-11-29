<?php

namespace App\Services;

use App\Models\Client;
use App\Models\UssdLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class UssdReconciliationService
{
    public function __construct(
        protected UssdEngineService $engine
    ) {}

    /**
     * Parse Africa's Talking CSV export or pasted table rows into normalized session entries.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseInput(string $rawContent): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($rawContent)) ?: [];
        $lines = array_values(array_filter(array_map('trim', $lines), fn ($l) => $l !== ''));

        if (empty($lines)) {
            return [];
        }

        $firstLine = $lines[0];
        $delimiter = str_contains($firstLine, "\t") ? "\t" : ',';
        $rows = [];

        foreach ($lines as $line) {
            if ($delimiter === "\t") {
                $cols = array_map('trim', explode("\t", $line));
            } else {
                $cols = array_map(fn ($v) => trim((string) $v), str_getcsv($line));
            }
            $rows[] = $cols;
        }

        $headerMap = $this->detectHeaderMap($rows[0]);
        $expectedCols = count($rows[0]);
        $startIndex = $headerMap !== null ? 1 : 0;

        if ($headerMap === null) {
            $expectedCols = 7;
            $headerMap = [
                'date' => 0,
                'service_code' => 1,
                'phone_number' => 2,
                'hops' => 3,
                'duration' => 4,
                'cost' => 5,
                'status' => 6,
            ];
        }

        $dateColIndex = $headerMap['date'] ?? 0;
        $rawDates = [];
        for ($i = $startIndex; $i < count($rows); $i++) {
            $cols = $this->repairSplitDateColumns($rows[$i], $expectedCols, $dateColIndex);
            $rawDate = $this->col($cols, $headerMap['date'] ?? null);
            if ($rawDate !== '') {
                $rawDates[] = $rawDate;
            }
        }
        $preferDayFirst = $this->detectPreferDayFirst($rawDates);

        $parsed = [];
        for ($i = $startIndex; $i < count($rows); $i++) {
            $cols = $this->repairSplitDateColumns($rows[$i], $expectedCols, $dateColIndex);
            if (count($cols) < 3) {
                continue;
            }

            $rawDate = $this->col($cols, $headerMap['date'] ?? null);
            $serviceCode = $this->col($cols, $headerMap['service_code'] ?? null);
            $phone = $this->col($cols, $headerMap['phone_number'] ?? null);
            $rawHops = $this->col($cols, $headerMap['hops'] ?? null);
            $rawDuration = $this->col($cols, $headerMap['duration'] ?? null);
            $rawCost = $this->col($cols, $headerMap['cost'] ?? null);
            $rawEstCost = $this->col($cols, $headerMap['estimated_cost'] ?? null);
            $status = $this->col($cols, $headerMap['status'] ?? null);
            $sessionId = $this->col($cols, $headerMap['session_id'] ?? null);
            $network = $this->col($cols, $headerMap['network'] ?? null);
            $errorMsg = $this->col($cols, $headerMap['error'] ?? null);

            $atCost = $this->engine->parseAtCost($rawCost);
            $estCost = $this->engine->parseAtCost($rawEstCost);
            $isNanCost = $rawCost !== '' && preg_match('/\bnan\b/i', $rawCost) === 1;
            if ($phone === '' && $serviceCode === '' && $sessionId === '' && $atCost === null && ! $isNanCost) {
                continue;
            }

            $parsed[] = [
                'row_num' => $i + 1,
                'raw_date' => $rawDate,
                'timestamp' => $this->parseDate($rawDate, $preferDayFirst),
                'service_code' => $serviceCode,
                'phone_number' => $this->normalizePhoneDisplay($phone),
                'phone_key' => $this->phoneKey($phone),
                'hops' => is_numeric($rawHops) ? max(1, (int) $rawHops) : 1,
                'duration_ms' => $this->parseDurationMs($rawDuration),
                'raw_cost' => $rawCost,
                'has_cost' => $atCost !== null || $isNanCost,
                'at_cost' => $atCost ?? 0.0,
                'estimated_cost' => $estCost,
                'status' => $status !== '' ? $status : 'Success',
                'session_id' => $sessionId,
                'network' => $network,
                'error_message' => $errorMsg,
            ];
        }

        return $parsed;
    }

    /**
     * Compare parsed Africa's Talking rows against local ussd_logs using indexed batch lookups.
     *
     * @param  array<int, array<string, mixed>>  $parsedRows
     * @param  array{use_estimated_cost?: bool, reprocess_zero?: bool}  $options
     * @return array<string, mixed>
     */
    public function analyze(array $parsedRows, array $options = []): array
    {
        $useEstimatedCost = (bool) ($options['use_estimated_cost'] ?? false);
        $reprocessZero = (bool) ($options['reprocess_zero'] ?? false);

        $allClients = Client::query()
            ->with('pricingTier')
            ->get();

        $clientsById = $allClients->keyBy('id');
        $clientsByCode = $allClients
            ->filter(fn (Client $c) => trim((string) $c->ussd_code) !== '')
            ->keyBy(fn (Client $c) => trim((string) $c->ussd_code));

        $lookup = $this->preloadCandidateLookup($parsedRows, $clientsByCode);
        $usedLogIds = [];
        $items = [];

        $totals = [
            'at_rows' => count($parsedRows),
            'at_cost' => 0.0,
            'expected_billed' => 0.0,
            'local_upstream' => 0.0,
            'local_billed' => 0.0,
            'unbilled_delta' => 0.0,
            'matched_ok' => 0,
            'mismatch' => 0,
            'missing_local' => 0,
            'missing_cost' => 0,
            'unknown_client' => 0,
        ];

        foreach ($parsedRows as $idx => $row) {
            $matched = $this->findMatchingLocalLogIndexed($row, $clientsByCode, $lookup, $usedLogIds);

            $client = $clientsByCode->get(trim((string) $row['service_code']));
            if (! $client && $matched) {
                $client = $clientsById->get((int) $matched->client_id);
            }

            $hasCost = (bool) ($row['has_cost'] ?? ($row['raw_cost'] ?? '') !== '');
            $effectiveAtCost = round((float) ($row['at_cost'] ?? 0), 4);
            $usedEstimated = false;

            if ((! $hasCost || ($useEstimatedCost && $reprocessZero && $effectiveAtCost <= 0)) && $useEstimatedCost) {
                $fallbackEst = $row['estimated_cost'] ?? null;
                $effectiveAtCost = round(
                    $fallbackEst !== null && (float) $fallbackEst > 0
                        ? (float) $fallbackEst
                        : $this->engine->estimateAtUpstreamCost('', (string) ($row['network'] ?: $row['phone_number'])),
                    4
                );
                $hasCost = true;
                $usedEstimated = true;
            }

            $effectiveRow = $row;
            $effectiveRow['at_cost'] = $effectiveAtCost;
            $effectiveRow['has_cost'] = $hasCost;
            $effectiveRow['used_estimated'] = $usedEstimated;

            if (! $hasCost) {
                $state = 'missing_cost';
                $totals['missing_cost']++;
                $localUpstream = $matched ? round((float) ($matched->upstream_cost ?? 0), 4) : 0.0;
                $localBilled = $matched ? $matched->effectiveBilled() : 0.0;
                $expectedCharge = 0.0;
                $delta = 0.0;
                if ($matched) {
                    $usedLogIds[$matched->id] = true;
                }
            } elseif (! $client) {
                $state = 'unknown_client';
                $totals['unknown_client']++;
                $localUpstream = 0.0;
                $localBilled = 0.0;
                $expectedCharge = 0.0;
                $delta = 0.0;
                $totals['at_cost'] += $effectiveAtCost;
            } elseif (! $matched) {
                $state = 'missing_local';
                $totals['missing_local']++;
                $expectedCharge = round($effectiveAtCost * $client->getUssdCostMultiplier(), 2);
                $localUpstream = 0.0;
                $localBilled = 0.0;
                $delta = $expectedCharge;
                $totals['at_cost'] += $effectiveAtCost;
                $totals['expected_billed'] += $expectedCharge;
            } else {
                $usedLogIds[$matched->id] = true;
                $expectedCharge = round($effectiveAtCost * $client->getUssdCostMultiplier(), 2);
                $localUpstream = round((float) ($matched->upstream_cost ?? 0), 4);
                $localBilled = $matched->effectiveBilled();
                $delta = round($expectedCharge - $localBilled, 2);

                $totals['at_cost'] += $effectiveAtCost;
                $totals['expected_billed'] += $expectedCharge;

                $upstreamMismatch = abs($localUpstream - $effectiveAtCost) > 0.01;
                $billedMismatch = abs($delta) > 0.01;
                $unreconciled = ! $matched->isReconciled();
                $zeroReprocess = $reprocessZero && $localUpstream <= 0 && $localBilled <= 0 && $effectiveAtCost > 0;

                if ($upstreamMismatch || $billedMismatch || $unreconciled || $zeroReprocess) {
                    $state = 'mismatch';
                    $totals['mismatch']++;
                } else {
                    $state = 'matched_ok';
                    $totals['matched_ok']++;
                }
            }

            $totals['local_upstream'] += $localUpstream;
            $totals['local_billed'] += $localBilled;
            $totals['unbilled_delta'] += max(0.0, $delta);

            $items[] = [
                'index' => $idx,
                'at' => $effectiveRow,
                'client' => $client,
                'log' => $matched,
                'state' => $state,
                'expected_billed' => $expectedCharge,
                'local_upstream' => $localUpstream,
                'local_billed' => $localBilled,
                'delta' => $delta,
            ];
        }

        $totals['at_cost'] = round($totals['at_cost'], 2);
        $totals['expected_billed'] = round($totals['expected_billed'], 2);
        $totals['local_upstream'] = round($totals['local_upstream'], 2);
        $totals['local_billed'] = round($totals['local_billed'], 2);
        $totals['unbilled_delta'] = round($totals['unbilled_delta'], 2);

        return [
            'totals' => $totals,
            'items' => $items,
        ];
    }

    /**
     * Backfill missing sessions and reconcile cost/status mismatches against AT records in batched transactions.
     *
     * @param  array<int, array<string, mixed>>  $parsedRows
     * @param  array{use_estimated_cost?: bool, reprocess_zero?: bool}  $options
     * @return array{created: int, updated: int, skipped: int, missing_cost: int, total_delta_charged: float, total_at_cost: float}
     */
    public function apply(array $parsedRows, array $options = []): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        DB::disableQueryLog();

        $analysis = $this->analyze($parsedRows, $options);
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $missingCost = (int) ($analysis['totals']['missing_cost'] ?? 0);
        $totalDeltaCharged = 0.0;
        $totalAtCost = 0.0;

        $actionable = [];
        foreach ($analysis['items'] as $item) {
            $state = $item['state'];
            if (! $item['client'] || $state === 'matched_ok' || $state === 'unknown_client' || $state === 'missing_cost') {
                $skipped++;

                continue;
            }
            $actionable[] = $item;
        }

        foreach (array_chunk($actionable, 400) as $chunk) {
            DB::transaction(function () use (
                $chunk,
                &$created,
                &$updated,
                &$skipped,
                &$totalDeltaCharged,
                &$totalAtCost
            ): void {
                $syntheticIds = [];
                $missingRows = [];
                $updateItems = [];

                foreach ($chunk as $item) {
                    if ($item['state'] === 'missing_local') {
                        $at = $item['at'];
                        $client = $item['client'];
                        $atCost = round((float) $at['at_cost'], 4);
                        $sid = trim((string) ($at['session_id'] ?? ''));
                        if ($sid === '') {
                            $fingerprint = implode('|', [
                                $client->id,
                                $at['service_code'],
                                $at['phone_key'],
                                $at['raw_date'],
                                $at['hops'],
                                (string) ($at['duration_ms'] ?? ''),
                                (string) $atCost,
                                (string) $at['row_num'],
                            ]);
                            $sid = 'AT-CSV-'.substr(md5($fingerprint), 0, 20);
                        }
                        $item['_synthetic_sid'] = $sid;
                        $syntheticIds[] = $sid;
                        $missingRows[] = $item;
                    } elseif ($item['log']) {
                        $updateItems[] = $item;
                    }
                }

                $existingSynthetic = [];
                if ($syntheticIds !== []) {
                    foreach (array_chunk(array_values(array_unique($syntheticIds)), 400) as $sidChunk) {
                        $found = UssdLog::query()
                            ->whereIn('session_id', $sidChunk)
                            ->get(['client_id', 'session_id']);
                        foreach ($found as $f) {
                            $existingSynthetic[((int) $f->client_id).'|'.trim((string) $f->session_id)] = true;
                        }
                    }
                }

                $clientDeltas = [];
                $toInsert = [];
                $now = now();

                foreach ($missingRows as $item) {
                    $client = $item['client'];
                    $at = $item['at'];
                    $sid = $item['_synthetic_sid'];
                    $key = ((int) $client->id).'|'.$sid;

                    if (isset($existingSynthetic[$key])) {
                        $skipped++;

                        continue;
                    }
                    $existingSynthetic[$key] = true;

                    $atCost = round((float) $at['at_cost'], 4);
                    $expectedCharge = round((float) $item['expected_billed'], 2);
                    $totalAtCost += $atCost;

                    if ($expectedCharge > 0) {
                        $clientDeltas[$client->id] = ($clientDeltas[$client->id] ?? 0.0) + $expectedCharge;
                        $totalDeltaCharged += $expectedCharge;
                    }

                    $networkName = $at['network'] !== ''
                        ? $at['network']
                        : $this->engine->resolveNetworkName('', (string) $at['phone_number']);
                    $createdAt = $at['timestamp'] ?? $now;

                    $toInsert[] = [
                        'client_id' => $client->id,
                        'phone_number' => $at['phone_number'],
                        'session_id' => $sid,
                        'service_code' => $at['service_code'] ?: (string) $client->ussd_code,
                        'session_data' => ($at['used_estimated'] ?? false) ? 'Verified via AT CSV (Estimated)' : 'Verified via AT CSV',
                        'cost' => $expectedCharge,
                        'client_price' => $expectedCharge,
                        'upstream_cost' => $atCost,
                        'duration_ms' => $at['duration_ms'],
                        'hops' => $at['hops'],
                        'network_name' => $networkName !== 'Unknown' ? $networkName : null,
                        'status' => $at['status'] ?: 'Success',
                        'gateway_error' => $at['error_message'] !== '' ? $at['error_message'] : null,
                        'created_at' => $createdAt,
                        'logged_at' => $createdAt,
                        'reconciled_at' => $now,
                    ];

                    $created++;
                }

                foreach (array_chunk($toInsert, 200) as $insertBatch) {
                    DB::table('ussd_logs')->insert($insertBatch);
                }

                if ($updateItems !== []) {
                    $updateIds = array_values(array_unique(array_map(fn ($it) => (int) $it['log']->id, $updateItems)));
                    $lockedMap = UssdLog::query()
                        ->whereIn('id', $updateIds)
                        ->get(['id', 'client_id', 'session_id', 'cost', 'client_price', 'upstream_cost', 'duration_ms', 'hops', 'status', 'gateway_error', 'created_at', 'logged_at'])
                        ->keyBy('id');

                    foreach ($updateItems as $item) {
                        $lockedLog = $lockedMap->get((int) $item['log']->id);
                        if (! $lockedLog) {
                            $skipped++;

                            continue;
                        }

                        $client = $item['client'];
                        $at = $item['at'];
                        $atCost = round((float) $at['at_cost'], 4);
                        $expectedCharge = round((float) $item['expected_billed'], 2);
                        $totalAtCost += $atCost;

                        $alreadyBilled = $lockedLog->effectiveBilled();
                        $delta = round($expectedCharge - $alreadyBilled, 2);

                        if ($delta > 0) {
                            $clientDeltas[$client->id] = ($clientDeltas[$client->id] ?? 0.0) + $delta;
                            $totalDeltaCharged += $delta;
                        } elseif ($delta < 0 && $alreadyBilled > 0) {
                            $clientDeltas[$client->id] = ($clientDeltas[$client->id] ?? 0.0) + $delta;
                            $totalDeltaCharged += $delta;
                        }

                        $updatePayload = [
                            'cost' => $expectedCharge,
                            'client_price' => $expectedCharge,
                            'upstream_cost' => $atCost,
                            'duration_ms' => $at['duration_ms'] ?? $lockedLog->duration_ms,
                            'hops' => max((int) $at['hops'], (int) ($lockedLog->hops ?? 1)),
                            'status' => $at['status'] ?: $lockedLog->status,
                            'gateway_error' => $at['error_message'] !== '' ? $at['error_message'] : $lockedLog->gateway_error,
                            'reconciled_at' => $now,
                        ];

                        if ($lockedLog->created_at === null) {
                            $updatePayload['created_at'] = $at['timestamp'] ?? $lockedLog->logged_at ?? $now;
                        }
                        if ($lockedLog->logged_at === null) {
                            $updatePayload['logged_at'] = $at['timestamp'] ?? $lockedLog->created_at ?? $now;
                        }

                        UssdLog::query()->whereKey($lockedLog->id)->update($updatePayload);

                        // Clean any leftover unbilled 0-cost duplicate row for the same (client_id, session_id)
                        $sid = trim((string) ($lockedLog->session_id ?? ''));
                        if ($sid !== '') {
                            UssdLog::query()
                                ->where('client_id', $lockedLog->client_id)
                                ->where('session_id', $sid)
                                ->where('id', '!=', $lockedLog->id)
                                ->whereNull('reconciled_at')
                                ->whereRaw('COALESCE(upstream_cost, 0) <= 0')
                                ->whereRaw('COALESCE(client_price, cost, 0) <= 0')
                                ->delete();
                        }

                        $updated++;
                    }
                }

                foreach ($clientDeltas as $clientId => $netDelta) {
                    $netDelta = round((float) $netDelta, 2);
                    if (abs($netDelta) < 0.01) {
                        continue;
                    }
                    $lockedClient = Client::query()->whereKey($clientId)->lockForUpdate()->first();
                    if (! $lockedClient) {
                        continue;
                    }
                    if ($netDelta > 0) {
                        $lockedClient->decrement('token_balance', $netDelta);
                    } else {
                        $lockedClient->increment('token_balance', abs($netDelta));
                    }
                }
            });
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'missing_cost' => $missingCost,
            'total_delta_charged' => round($totalDeltaCharged, 2),
            'total_at_cost' => round($totalAtCost, 2),
        ];
    }

    /**
     * Reconcile and charge a single UssdLog record against a known Africa's Talking cost.
     *
     * @return array{client_charge: float, delta: float, at_cost: float}
     */
    public function reconcileSingleLog(
        UssdLog $log,
        float $atCost,
        ?string $status = null,
        ?int $durationMs = null,
        ?int $hops = null
    ): array {
        $atCost = round(max(0.0, $atCost), 4);
        $result = ['client_charge' => 0.0, 'delta' => 0.0, 'at_cost' => $atCost];

        DB::transaction(function () use ($log, $atCost, $status, $durationMs, $hops, &$result): void {
            $lockedLog = UssdLog::query()->whereKey($log->id)->lockForUpdate()->firstOrFail();
            $lockedClient = Client::query()->whereKey($lockedLog->client_id)->lockForUpdate()->firstOrFail();

            $clientCharge = round($atCost * $lockedClient->getUssdCostMultiplier(), 2);
            $alreadyBilled = $lockedLog->effectiveBilled();
            $delta = round($clientCharge - $alreadyBilled, 2);

            if ($delta > 0) {
                $lockedClient->decrement('token_balance', $delta);
            } elseif ($delta < 0 && $alreadyBilled > 0) {
                $lockedClient->increment('token_balance', abs($delta));
            }

            $lockedLog->update([
                'cost' => $clientCharge,
                'client_price' => $clientCharge,
                'upstream_cost' => $atCost,
                'duration_ms' => $durationMs ?? $lockedLog->duration_ms,
                'hops' => $hops ?? $lockedLog->hops,
                'status' => ($status !== null && $status !== '') ? $status : ($lockedLog->status === 'In Progress' ? 'Success' : $lockedLog->status),
                'reconciled_at' => now(),
            ]);

            // Remove any leftover unbilled duplicate rows sharing the same session_id
            $sid = trim((string) ($lockedLog->session_id ?? ''));
            if ($sid !== '') {
                UssdLog::query()
                    ->where('client_id', $lockedLog->client_id)
                    ->where('session_id', $sid)
                    ->where('id', '!=', $lockedLog->id)
                    ->whereNull('reconciled_at')
                    ->whereRaw('COALESCE(upstream_cost, 0) <= 0')
                    ->whereRaw('COALESCE(client_price, cost, 0) <= 0')
                    ->delete();
            }

            $result = [
                'client_charge' => $clientCharge,
                'delta' => $delta,
                'at_cost' => $atCost,
            ];
        });

        return $result;
    }

    /**
     * Preload candidate UssdLogs via O(1) indexed hash maps across the entire table (no limit(2000) blindness).
     *
     * @param  array<int, array<string, mixed>>  $parsedRows
     * @param  \Illuminate\Support\Collection<string, Client>  $clientsByCode
     * @return array{by_session: array<string, UssdLog>, by_client_phone: array<string, array<int, UssdLog>>}
     */
    protected function preloadCandidateLookup(array $parsedRows, $clientsByCode): array
    {
        $cols = [
            'id', 'client_id', 'phone_number', 'session_id', 'service_code',
            'cost', 'client_price', 'upstream_cost', 'hops', 'duration_ms',
            'network_name', 'status', 'gateway_error', 'reconciled_at', 'created_at', 'logged_at',
        ];

        $bySession = [];
        $sessionIds = [];
        $needFallbackClientIds = [];
        $minTs = null;
        $maxTs = null;

        foreach ($parsedRows as $row) {
            $sid = trim((string) ($row['session_id'] ?? ''));
            if ($sid !== '') {
                $sessionIds[$sid] = $sid;
            }
        }

        foreach (array_chunk(array_values($sessionIds), 500) as $sidChunk) {
            $logs = UssdLog::query()
                ->whereIn('session_id', $sidChunk)
                ->orderByDesc('upstream_cost')
                ->orderBy('id')
                ->get($cols);

            foreach ($logs as $log) {
                $k = trim((string) $log->session_id);
                if ($k !== '' && ! isset($bySession[$k])) {
                    $bySession[$k] = $log;
                }
            }
        }

        foreach ($parsedRows as $row) {
            $sid = trim((string) ($row['session_id'] ?? ''));
            if ($sid !== '' && isset($bySession[$sid])) {
                continue;
            }
            $client = $clientsByCode->get(trim((string) $row['service_code']));
            if ($client) {
                $needFallbackClientIds[$client->id] = (int) $client->id;
            }
            $ts = $row['timestamp'] ?? null;
            if ($ts instanceof Carbon) {
                $minTs = $minTs === null || $ts->lt($minTs) ? $ts->copy() : $minTs;
                $maxTs = $maxTs === null || $ts->gt($maxTs) ? $ts->copy() : $maxTs;
            }
        }

        $byClientPhone = [];
        if ($needFallbackClientIds !== []) {
            $q = UssdLog::query()
                ->whereIn('client_id', array_values($needFallbackClientIds))
                ->orderByDesc('id');

            if ($minTs !== null && $maxTs !== null) {
                $tsExpr = UssdLog::effectiveTimestampSql();
                $q->whereRaw("{$tsExpr} BETWEEN ? AND ?", [
                    $minTs->copy()->subHours(48)->format('Y-m-d H:i:s'),
                    $maxTs->copy()->addHours(48)->format('Y-m-d H:i:s'),
                ]);
            }

            foreach ($q->limit(40000)->cursor() as $log) {
                $pk = $this->phoneKey((string) $log->phone_number);
                if ($pk === '') {
                    continue;
                }
                $byClientPhone[((int) $log->client_id).'|'.$pk][] = $log;
            }
        }

        return [
            'by_session' => $bySession,
            'by_client_phone' => $byClientPhone,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<string, Client>  $clientsByCode
     * @param  array{by_session: array<string, UssdLog>, by_client_phone: array<string, array<int, UssdLog>>}  $lookup
     * @param  array<int, bool>  $usedLogIds
     */
    protected function findMatchingLocalLogIndexed(array $row, $clientsByCode, array $lookup, array $usedLogIds): ?UssdLog
    {
        $sessionId = trim((string) ($row['session_id'] ?? ''));
        if ($sessionId !== '' && isset($lookup['by_session'][$sessionId])) {
            $bySession = $lookup['by_session'][$sessionId];
            if (! isset($usedLogIds[$bySession->id])) {
                return $bySession;
            }
        }

        $client = $clientsByCode->get(trim((string) $row['service_code']));
        if (! $client) {
            return null;
        }

        $phoneKey = (string) $row['phone_key'];
        if ($phoneKey === '') {
            return null;
        }

        $bucket = $lookup['by_client_phone'][((int) $client->id).'|'.$phoneKey] ?? [];
        $matches = [];
        foreach ($bucket as $log) {
            if (! isset($usedLogIds[$log->id])) {
                $matches[] = $log;
            }
        }

        if ($matches === []) {
            return null;
        }

        $targetHops = (int) $row['hops'];
        $targetDur = $row['duration_ms'];
        $targetTs = $row['timestamp'];

        $bestLog = null;
        $bestScore = null;

        foreach ($matches as $log) {
            $hopsDiff = abs((int) ($log->hops ?? 1) - $targetHops);
            $durDiff = ($targetDur !== null && $log->duration_ms !== null)
                ? abs((int) $log->duration_ms - (int) $targetDur)
                : 5000;

            $timeDiff = 999999;
            $logTs = $log->effectiveTimestamp();
            if ($targetTs && $logTs) {
                $rawDiff = abs($logTs->diffInSeconds($targetTs));
                $modDiff = min($rawDiff % 3600, 3600 - ($rawDiff % 3600));
                $timeDiff = $rawDiff <= 900 ? $rawDiff : ($rawDiff <= 43200 ? 1000 + $modDiff : $rawDiff);
            }

            $score = [
                $hopsDiff <= 1 ? 0 : 1,
                $durDiff <= 5000 ? 0 : 1,
                $hopsDiff,
                $durDiff,
                $timeDiff,
            ];

            if ($bestScore === null || $score < $bestScore) {
                $bestScore = $score;
                $bestLog = $log;
            }
        }

        return $bestLog;
    }

    /**
     * @param  array<int, string>  $headerRow
     * @return array<string, int>|null
     */
    protected function detectHeaderMap(array $headerRow): ?array
    {
        $map = [];
        foreach ($headerRow as $idx => $cell) {
            $norm = preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($cell))) ?? '';
            $norm = trim($norm, '_');

            if (in_array($norm, ['date', 'time', 'created_at', 'timestamp'], true)) {
                $map['date'] = $idx;
            } elseif (in_array($norm, ['service_code', 'servicecode', 'code', 'shortcode', 'ussd_code'], true)) {
                $map['service_code'] = $idx;
            } elseif (in_array($norm, ['phone_number', 'phonenumber', 'phone', 'msisdn'], true)) {
                $map['phone_number'] = $idx;
            } elseif (in_array($norm, ['hops', 'hop', 'hops_count', 'hopscount'], true)) {
                $map['hops'] = $idx;
            } elseif (in_array($norm, ['duration', 'duration_s', 'duration_in_millis', 'durationinmillis', 'dur'], true)) {
                $map['duration'] = $idx;
            } elseif (in_array($norm, ['cost', 'cost_ngn', 'upstream_cost', 'at_cost', 'at_cost_ngn', 'total_cost', 'session_cost', 'charge', 'fee', 'price', 'amount'], true)) {
                $map['cost'] = $idx;
            } elseif (in_array($norm, ['estimated_at_cost', 'estimated_at_cost_ngn', 'estimated_cost', 'estimated_cost_ngn'], true)) {
                $map['estimated_cost'] = $idx;
            } elseif ($norm === 'status') {
                $map['status'] = $idx;
            } elseif (in_array($norm, ['session_id', 'sessionid', 'at_session_id'], true)) {
                $map['session_id'] = $idx;
            } elseif (in_array($norm, ['network', 'carrier', 'network_name', 'networkcode'], true)) {
                $map['network'] = $idx;
            } elseif (in_array($norm, ['error', 'error_message', 'errormessage', 'gateway_error'], true)) {
                $map['error'] = $idx;
            }
        }

        if ((isset($map['phone_number']) || isset($map['session_id'])) && (isset($map['cost']) || isset($map['estimated_cost']) || isset($map['status']) || isset($map['hops']))) {
            return $map;
        }

        return null;
    }

    /**
     * Rejoin unquoted "Month DD, YYYY ..." (or "Month DD, YYYY, HH:MM AM") date cells split on commas inside CSV rows.
     *
     * @param  array<int, string>  $cols
     * @return array<int, string>
     */
    protected function repairSplitDateColumns(array $cols, int $expectedCols, int $dateIndex = 0): array
    {
        if (count($cols) > $expectedCols && isset($cols[$dateIndex], $cols[$dateIndex + 1])) {
            if (preg_match('/^[A-Za-z]+\s+\d{1,2}$/', $cols[$dateIndex]) && preg_match('/^\d{4}\b/', $cols[$dateIndex + 1])) {
                $merged = $cols[$dateIndex].', '.$cols[$dateIndex + 1];
                $repaired = array_values(array_merge(
                    array_slice($cols, 0, $dateIndex),
                    [$merged],
                    array_slice($cols, $dateIndex + 2)
                ));

                if (
                    count($repaired) > $expectedCols
                    && isset($repaired[$dateIndex + 1])
                    && preg_match('/^\d{1,2}:\d{2}/', $repaired[$dateIndex + 1])
                ) {
                    $repaired[$dateIndex] = $repaired[$dateIndex].' '.$repaired[$dateIndex + 1];
                    $repaired = array_values(array_merge(
                        array_slice($repaired, 0, $dateIndex + 1),
                        array_slice($repaired, $dateIndex + 2)
                    ));
                }

                return $repaired;
            }
        }

        return $cols;
    }

    /**
     * @param  array<int, string>  $rawDates
     */
    protected function detectPreferDayFirst(array $rawDates): bool
    {
        $sawDayFirstOnly = false;
        $sawMonthFirstOnly = false;

        foreach ($rawDates as $raw) {
            if (preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})/', trim($raw), $m) === 1) {
                $p1 = (int) $m[1];
                $p2 = (int) $m[2];
                if ($p1 > 12) {
                    $sawDayFirstOnly = true;
                } elseif ($p2 > 12) {
                    $sawMonthFirstOnly = true;
                }
            }
        }

        if ($sawMonthFirstOnly && ! $sawDayFirstOnly) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<int, string>  $cols
     */
    protected function col(array $cols, ?int $index): string
    {
        if ($index === null || ! array_key_exists($index, $cols)) {
            return '';
        }

        return trim((string) $cols[$index]);
    }

    protected function parseDate(string $rawDate, bool $preferDayFirst = true): ?Carbon
    {
        $raw = trim($rawDate);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})(?:\s+(.+))?$/', $raw, $m) === 1) {
            $p1 = (int) $m[1];
            $p2 = (int) $m[2];
            $year = (int) $m[3];
            $timePart = trim((string) ($m[4] ?? ''));

            if ($p1 > 12 && $p2 <= 12) {
                $day = $p1;
                $month = $p2;
            } elseif ($p2 > 12 && $p1 <= 12) {
                $month = $p1;
                $day = $p2;
            } elseif ($preferDayFirst) {
                $day = $p1;
                $month = $p2;
            } else {
                $month = $p1;
                $day = $p2;
            }

            if ($month >= 1 && $month <= 12 && $day >= 1 && $day <= 31) {
                try {
                    $isoDate = sprintf('%04d-%02d-%02d', $year, $month, $day);

                    return Carbon::parse($timePart !== '' ? "{$isoDate} {$timePart}" : $isoDate);
                } catch (\Throwable) {
                }
            }
        }

        try {
            return Carbon::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function parseDurationMs(string $raw): ?int
    {
        $clean = strtolower(trim($raw));
        if ($clean === '' || $clean === '—' || $clean === '-') {
            return null;
        }

        if (preg_match('/^(\d+)\s*ms$/', $clean, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/^(\d+(?:\.\d+)?)\s*s$/', $clean, $m)) {
            return (int) round(((float) $m[1]) * 1000);
        }
        if (preg_match('/^(\d+):(\d{2})$/', $clean, $m)) {
            return ((int) $m[1] * 60 + (int) $m[2]) * 1000;
        }
        if (is_numeric($clean)) {
            $val = (float) $clean;

            return $val > 500 ? (int) round($val) : (int) round($val * 1000);
        }

        return null;
    }

    protected function normalizePhoneDisplay(string $phone): string
    {
        $trimmed = trim($phone);
        if ($trimmed === '') {
            return '';
        }
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return '+234'.substr($digits, 1);
        }
        if (strlen($digits) === 13 && str_starts_with($digits, '234')) {
            return '+'.$digits;
        }

        return $trimmed;
    }

    protected function phoneKey(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) > 10) {
            return substr($digits, -10);
        }

        return $digits;
    }
}
