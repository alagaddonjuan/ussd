<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Transaction;
use App\Models\UssdLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class WalletLedgerService
{
    /**
     * Build a unified wallet statement combining credits, debits, maintenance fees, SMS/airtime, and daily USSD totals.
     *
     * @return array{
     *     entries: array<int, array<string, mixed>>,
     *     total_credits: float,
     *     total_debits: float,
     *     closing_balance: float,
     *     implied_opening_balance: float
     * }
     */
    public function buildLedger(Client $client, ?Carbon $from = null, ?Carbon $to = null, int $limit = 100): array
    {
        $fromStr = $from?->copy()->startOfDay()->format('Y-m-d H:i:s');
        $toStr = $to?->copy()->endOfDay()->format('Y-m-d H:i:s');

        $entries = [];
        $totalCredits = 0.0;
        $totalDebits = 0.0;

        // 1) Wallet transactions (Top-ups, maintenance fees, manual debits)
        $transactions = Transaction::query()
            ->where('client_id', $client->id)
            ->whereIn(DB::raw('LOWER(status)'), ['success'])
            ->when($fromStr && $toStr, fn ($q) => $q->whereBetween('created_at', [$fromStr, $toStr]))
            ->orderByDesc('id')
            ->get();

        foreach ($transactions as $tx) {
            $isCredit = strtolower((string) $tx->type) === 'credit';
            $amount = round((float) $tx->amount, 2);
            if ($isCredit && (int) ($tx->tokens_purchased ?? 0) > 0 && abs((int) $tx->tokens_purchased - $amount) >= 1.0) {
                $amount = round((float) $tx->tokens_purchased, 2);
            }

            if ($isCredit) {
                $totalCredits += $amount;
            } else {
                $totalDebits += $amount;
            }

            $ts = $tx->created_at ? Carbon::parse($tx->created_at) : now();
            $gw = strtolower((string) ($tx->gateway ?? ''));
            $category = $isCredit
                ? 'Wallet Top-Up'
                : (in_array($gw, ['maintenance', 'maintenance_fee'], true) ? 'Maintenance Fee' : 'Wallet Debit');

            $entries[] = [
                'sort_ts' => $ts->format('Y-m-d H:i:s'),
                'date_label' => $ts->format('Y-m-d H:i'),
                'category' => $category,
                'direction' => $isCredit ? 'credit' : 'debit',
                'reference' => (string) ($tx->reference ?? ''),
                'description' => trim((string) ($tx->notes ?: ($tx->gateway ? strtoupper($tx->gateway) : $category))),
                'amount' => $amount,
                'count' => 1,
            ];
        }

        // 2) Consolidated daily USSD usage debits (keeps thousands of sessions readable in a single ledger)
        $tsExpr = UssdLog::effectiveTimestampSql();
        $billedSql = UssdLog::effectiveBilledSql();

        $ussdDaily = DB::table('ussd_logs')
            ->where('client_id', $client->id)
            ->when($fromStr && $toStr, fn ($q) => $q->whereRaw("{$tsExpr} BETWEEN ? AND ?", [$fromStr, $toStr]))
            ->selectRaw("COALESCE(SUBSTR({$tsExpr}, 1, 10), 'Undated') as day_key")
            ->selectRaw('COUNT(*) as session_count')
            ->selectRaw("COALESCE(SUM({$billedSql}), 0) as total_billed")
            ->groupByRaw("COALESCE(SUBSTR({$tsExpr}, 1, 10), 'Undated')")
            ->orderByDesc('day_key')
            ->get();

        foreach ($ussdDaily as $day) {
            $spend = round((float) ($day->total_billed ?? 0), 2);
            $cnt = (int) ($day->session_count ?? 0);
            if ($cnt === 0 && $spend <= 0) {
                continue;
            }
            $totalDebits += $spend;
            $dayKey = (string) $day->day_key;
            $sortDay = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dayKey) === 1 ? $dayKey : now()->format('Y-m-d');

            $entries[] = [
                'sort_ts' => "{$sortDay} 23:59:59",
                'date_label' => $dayKey,
                'category' => 'USSD Traffic',
                'direction' => 'debit',
                'reference' => "USSD-{$dayKey}",
                'description' => number_format($cnt).' USSD session(s)',
                'amount' => $spend,
                'count' => $cnt,
            ];
        }

        // 3) Daily SMS spend
        $smsDaily = DB::table('sms_logs')
            ->where('client_id', $client->id)
            ->when($fromStr && $toStr, fn ($q) => $q->whereBetween('created_at', [$fromStr, $toStr]))
            ->selectRaw("COALESCE(SUBSTR(created_at, 1, 10), 'Undated') as day_key")
            ->selectRaw('COUNT(*) as msg_count')
            ->selectRaw('COALESCE(SUM(COALESCE(cost, 0)), 0) as total_cost')
            ->groupByRaw("COALESCE(SUBSTR(created_at, 1, 10), 'Undated')")
            ->get();

        foreach ($smsDaily as $day) {
            $spend = round((float) ($day->total_cost ?? 0), 2);
            $cnt = (int) ($day->msg_count ?? 0);
            if ($spend <= 0) {
                continue;
            }
            $totalDebits += $spend;
            $dayKey = (string) $day->day_key;
            $sortDay = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dayKey) === 1 ? $dayKey : now()->format('Y-m-d');

            $entries[] = [
                'sort_ts' => "{$sortDay} 23:59:00",
                'date_label' => $dayKey,
                'category' => 'SMS Dispatch',
                'direction' => 'debit',
                'reference' => "SMS-{$dayKey}",
                'description' => number_format($cnt).' SMS message(s)',
                'amount' => $spend,
                'count' => $cnt,
            ];
        }

        // 4) Airtime spend
        $airtimeRows = DB::table('airtime_logs')
            ->where('client_id', $client->id)
            ->when($fromStr && $toStr, fn ($q) => $q->whereBetween('created_at', [$fromStr, $toStr]))
            ->orderByDesc('id')
            ->get(['phone_number', 'network', 'amount', 'status', 'created_at']);

        foreach ($airtimeRows as $air) {
            $amt = round((float) ($air->amount ?? 0), 2);
            if ($amt <= 0) {
                continue;
            }
            $totalDebits += $amt;
            $tsStr = (string) ($air->created_at ?? now()->format('Y-m-d H:i:s'));

            $entries[] = [
                'sort_ts' => $tsStr,
                'date_label' => substr($tsStr, 0, 16),
                'category' => 'Airtime Vend',
                'direction' => 'debit',
                'reference' => (string) ($air->phone_number ?? ''),
                'description' => ($air->network ?: 'Mobile').' · '.($air->status ?: 'Success'),
                'amount' => $amt,
                'count' => 1,
            ];
        }

        usort($entries, fn (array $a, array $b) => strcmp($b['sort_ts'], $a['sort_ts']));

        $totalCredits = round($totalCredits, 2);
        $totalDebits = round($totalDebits, 2);
        $closingBalance = round((float) $client->token_balance, 2);
        $impliedOpening = round($closingBalance - ($totalCredits - $totalDebits), 2);

        return [
            'entries' => array_slice($entries, 0, $limit),
            'total_credits' => $totalCredits,
            'total_debits' => $totalDebits,
            'closing_balance' => $closingBalance,
            'implied_opening_balance' => $impliedOpening,
        ];
    }
}
