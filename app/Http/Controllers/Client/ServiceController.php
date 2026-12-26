<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\AirtimeLog;
use App\Models\Client;
use App\Models\SmsLog;
use App\Models\UssdLog;
use App\Services\AfricasTalkingService;
use App\Services\LowBalanceNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ServiceController extends Controller
{
    public function index(Request $request, AfricasTalkingService $at): View
    {
        $client = $request->user()->workspaceOwner();
        $smsRate = $client->getServicePrice('SMS', 3.50);
        $airtimeRate = $client->getServicePrice('AIRTIME', 1.00);
        $atLive = $at->isLiveConfigured();
        $transactionalSender = $at->resolveSenderId('transactional', $client->sender_id);
        $promotionalSender = $at->resolveSenderId('promotional');

        $smsLogs = SmsLog::query()
            ->where('client_id', $client->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $airtimeLogs = AirtimeLog::query()
            ->where('client_id', $client->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return view('client.services', compact(
            'client',
            'smsRate',
            'airtimeRate',
            'atLive',
            'transactionalSender',
            'promotionalSender',
            'smsLogs',
            'airtimeLogs'
        ));
    }

    public function sendSms(Request $request, AfricasTalkingService $at, LowBalanceNotifier $notifier): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['nullable', 'string', 'max:5000'],
            'recipients_csv' => ['nullable', 'file', 'mimes:csv,txt', 'max:2048'],
            'sms_type' => ['nullable', 'in:transactional,promotional'],
            'message' => ['required', 'string', 'max:1600'],
        ]);

        $rawTo = trim((string) ($data['to'] ?? ''));
        if ($request->hasFile('recipients_csv')) {
            $csvContent = (string) file_get_contents($request->file('recipients_csv')->getRealPath());
            $rawTo .= ($rawTo !== '' ? ',' : '').$csvContent;
        }

        $recipients = $this->parseRecipients($rawTo);
        if (empty($recipients)) {
            return back()->withInput()->withErrors(['to' => 'Provide at least one valid Nigerian or international phone number (e.g. +2348012345678 or 08012345678), or upload a CSV/TXT file.']);
        }

        $client = $request->user()->workspaceOwner();
        $smsType = (string) ($data['sms_type'] ?? 'transactional');
        $resolvedSender = $at->resolveSenderId(
            $smsType,
            $smsType === 'transactional' ? ($client->sender_id ?: null) : null
        );
        $rate = $client->getServicePrice('SMS', 3.50);
        $pages = max(1, (int) ceil(mb_strlen($data['message']) / 160));
        $unitCost = round($pages * $rate, 2);
        $totalCost = round($unitCost * count($recipients), 2);

        $charged = DB::transaction(function () use ($client, $totalCost): bool {
            $locked = Client::query()->whereKey($client->id)->lockForUpdate()->first();
            if (! $locked || (float) $locked->token_balance < $totalCost) {
                return false;
            }

            $locked->decrement('token_balance', $totalCost);

            return true;
        });

        if (! $charged) {
            return back()
                ->withInput()
                ->withErrors(['sms' => "Insufficient token balance. Required: ₦{$totalCost} for ".count($recipients).' recipient(s).']);
        }

        $sent = 0;
        $failed = 0;
        $lastError = null;
        $lastStatus = 'Dispatched';

        foreach ($recipients as $recipient) {
            $result = $at->sendSms($recipient, $data['message'], $resolvedSender, $smsType);
            $effectiveSender = $result['sender_id'] ?? $resolvedSender;

            if (! $result['ok']) {
                $failed++;
                $lastError = $result['message'];
                Client::query()->whereKey($client->id)->increment('token_balance', $unitCost);

                SmsLog::create([
                    'client_id' => $client->id,
                    'sender_id' => $effectiveSender,
                    'sms_type' => $smsType,
                    'phone_number' => $result['to'] ?? $recipient,
                    'message' => $data['message'],
                    'message_id' => $result['message_id'] ?? null,
                    'cost' => 0,
                    'upstream_cost' => (float) ($result['upstream_cost'] ?? 0),
                    'status' => $result['status'] ?: 'Failed',
                    'failure_reason' => $result['failure_reason'] ?? $result['message'],
                    'created_at' => now(),
                ]);

                continue;
            }

            $sent++;
            $lastStatus = $result['status'];
            SmsLog::create([
                'client_id' => $client->id,
                'sender_id' => $effectiveSender,
                'sms_type' => $smsType,
                'phone_number' => $result['to'] ?? $recipient,
                'message' => $data['message'],
                'message_id' => $result['message_id'] ?? null,
                'cost' => $unitCost,
                'upstream_cost' => (float) ($result['upstream_cost'] ?? 0),
                'status' => $result['status'],
                'created_at' => now(),
            ]);
        }

        $client->refresh();
        $notifier->checkAndNotify($client);

        if ($sent === 0) {
            return back()
                ->withInput()
                ->withErrors(['sms' => $lastError ?: 'SMS dispatch failed for all recipients.']);
        }

        $actualCost = round($sent * $unitCost, 2);
        $summary = count($recipients) === 1
            ? "SMS dispatched via {$resolvedSender} ({$lastStatus}). Cost: ₦{$actualCost}."
            : "Bulk SMS finished via {$resolvedSender}: {$sent} sent, {$failed} failed. Total Cost: ₦{$actualCost}.";

        return back()->with('status', $summary);
    }

    /**
     * Extract unique phone numbers (normalized to E.164) from comma/newline input or CSV upload.
     *
     * @return array<int, string>
     */
    protected function parseRecipients(string $raw): array
    {
        $tokens = preg_split('/[\r\n,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $numbers = [];
        foreach ($tokens as $token) {
            $clean = trim($token, " \t\"'");
            if ($clean === '' || strcasecmp($clean, 'phone') === 0 || strcasecmp($clean, 'phone_number') === 0 || strcasecmp($clean, 'msisdn') === 0) {
                continue;
            }
            $normalized = AfricasTalkingService::normalizePhone($clean);
            if ($normalized !== null) {
                $numbers[] = $normalized;
            }
        }

        return array_values(array_unique($numbers));
    }

    public function sendAirtime(Request $request, AfricasTalkingService $at, LowBalanceNotifier $notifier): RedirectResponse
    {
        $data = $request->validate([
            'phone_number' => ['required', 'string', 'max:32'],
            'amount' => ['required', 'numeric', 'min:50', 'max:50000'],
            'network' => ['nullable', 'string', 'max:50'],
        ]);

        $client = $request->user()->workspaceOwner();
        $amount = round((float) $data['amount'], 2);

        $charged = DB::transaction(function () use ($client, $amount): bool {
            $locked = Client::query()->whereKey($client->id)->lockForUpdate()->first();
            if (! $locked || (float) $locked->token_balance < $amount) {
                return false;
            }

            $locked->decrement('token_balance', $amount);

            return true;
        });

        if (! $charged) {
            return back()
                ->withInput()
                ->withErrors(['airtime' => "Insufficient token balance. Required: ₦{$amount}."]);
        }

        $result = $at->sendAirtime($data['phone_number'], $amount);

        if (! $result['ok']) {
            Client::query()->whereKey($client->id)->increment('token_balance', $amount);

            return back()
                ->withInput()
                ->withErrors(['airtime' => $result['message']]);
        }

        AirtimeLog::create([
            'client_id' => $client->id,
            'phone_number' => $data['phone_number'],
            'network' => $data['network'] ?: 'General',
            'amount' => $amount,
            'status' => $result['status'],
            'created_at' => now(),
        ]);

        $client->refresh();
        $notifier->checkAndNotify($client);

        return back()->with('status', "Airtime processed ({$result['status']}) for {$data['phone_number']}.");
    }

    public function exportSms(Request $request): StreamedResponse
    {
        $rows = SmsLog::query()
            ->where('client_id', $request->user()->workspaceOwner()->id)
            ->orderByDesc('id')
            ->limit(5000)
            ->get(['id', 'sender_id', 'sms_type', 'phone_number', 'message', 'message_id', 'cost', 'status', 'failure_reason', 'created_at']);

        return $this->streamCsv('sms_logs', ['ID', 'Sender ID', 'Type', 'Phone', 'Message', 'Gateway ID', 'Cost', 'Status', 'Failure Reason', 'Created At'], $rows);
    }

    public function exportAirtime(Request $request): StreamedResponse
    {
        $rows = AirtimeLog::query()
            ->where('client_id', $request->user()->workspaceOwner()->id)
            ->orderByDesc('id')
            ->limit(5000)
            ->get(['id', 'phone_number', 'network', 'amount', 'status', 'created_at']);

        return $this->streamCsv('airtime_logs', ['ID', 'Phone', 'Network', 'Amount', 'Status', 'Created At'], $rows);
    }

    public function exportUssd(Request $request): StreamedResponse
    {
        $rows = UssdLog::query()
            ->where('client_id', $request->user()->workspaceOwner()->id)
            ->orderByDesc('id')
            ->limit(5000)
            ->get(['id', 'session_id', 'phone_number', 'service_code', 'network_name', 'hops', 'duration_ms', 'session_data', 'cost', 'status', 'created_at']);

        return $this->streamCsv('ussd_logs', ['ID', 'Session ID', 'Phone', 'Service Code', 'Carrier', 'Hops', 'Duration (ms)', 'Input Path', 'Cost', 'Status', 'Created At'], $rows);
    }

    protected function streamCsv(string $prefix, array $headers, $rows): StreamedResponse
    {
        $filename = $prefix.'_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($headers, $rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                fputcsv($out, array_values($row->toArray()));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}
