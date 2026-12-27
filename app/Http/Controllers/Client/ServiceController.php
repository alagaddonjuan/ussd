<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\AirtimeLog;
use App\Models\Client;
use App\Models\ScheduledSms;
use App\Models\SmsLog;
use App\Models\UssdLog;
use App\Services\AfricasTalkingService;
use App\Services\LowBalanceNotifier;
use App\Services\SmsDispatchService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ServiceController extends Controller
{
    public function index(Request $request, AfricasTalkingService $at): View
    {
        $client = $request->user()->workspaceOwner();
        $smsRate = $client->getEffectiveSmsRate();
        $airtimeRate = $client->getServicePrice('AIRTIME', 1.00);
        $atLive = $at->isLiveConfigured();
        $transactionalSender = $at->resolveSenderId('transactional', $client->sender_id);
        $promotionalSender = $at->resolveSenderId('promotional');

        $smsLogs = SmsLog::query()
            ->where('client_id', $client->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $scheduledSms = ScheduledSms::query()
            ->where('client_id', $client->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $airtimeLogs = AirtimeLog::query()
            ->where('client_id', $client->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $recentRejectedSms = SmsLog::query()
            ->where('client_id', $client->id)
            ->whereRaw("LOWER(COALESCE(status, '')) IN ('rejected', 'failed', 'deliveryfailure', 'expired', 'invalid', 'undelivered')")
            ->where('created_at', '>=', now()->subDay())
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return view('client.services', compact(
            'client',
            'smsRate',
            'airtimeRate',
            'atLive',
            'transactionalSender',
            'promotionalSender',
            'smsLogs',
            'scheduledSms',
            'airtimeLogs',
            'recentRejectedSms'
        ));
    }

    public function sendSms(Request $request, AfricasTalkingService $at, SmsDispatchService $dispatcher): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['nullable', 'string', 'max:5000'],
            'recipients_csv' => ['nullable', 'file', 'mimes:csv,txt', 'max:2048'],
            'sms_type' => ['nullable', 'in:transactional,promotional'],
            'send_mode' => ['nullable', 'in:now,scheduled'],
            'scheduled_at' => ['nullable', 'required_if:send_mode,scheduled', 'date'],
            'timezone' => ['nullable', 'timezone'],
            'message' => ['required', 'string', 'max:1600'],
        ]);

        $rawTo = trim((string) ($data['to'] ?? ''));
        if ($request->hasFile('recipients_csv')) {
            $csvContent = (string) file_get_contents($request->file('recipients_csv')->getRealPath());
            $rawTo .= ($rawTo !== '' ? ',' : '').$csvContent;
        }

        $recipients = $dispatcher->parseRecipients($rawTo);
        if (empty($recipients)) {
            return back()->withInput()->withErrors(['to' => 'Provide at least one valid Nigerian or international phone number (e.g. +2348012345678 or 08012345678), or upload a CSV/TXT file.']);
        }

        $client = $request->user()->workspaceOwner();
        $smsType = (string) ($data['sms_type'] ?? 'transactional');
        $resolvedSender = $at->resolveSenderId(
            $smsType,
            $smsType === 'transactional' ? ($client->sender_id ?: null) : null
        );

        $sendMode = (string) ($data['send_mode'] ?? 'now');
        if ($sendMode === 'scheduled') {
            $timezone = (string) ($data['timezone'] ?: 'Africa/Lagos');
            $scheduledUtc = Carbon::parse((string) $data['scheduled_at'], $timezone)->setTimezone('UTC');
            if ($scheduledUtc->lt(now()->subMinutes(2))) {
                return back()->withInput()->withErrors(['scheduled_at' => 'Scheduled date and time must be in the future.']);
            }
            if ($scheduledUtc->lt(now())) {
                $scheduledUtc = now();
            }

            $scheduled = $dispatcher->scheduleBatch(
                $client,
                $recipients,
                $data['message'],
                $resolvedSender,
                $smsType,
                $scheduledUtc,
                $timezone,
                $request->user()->id
            );

            if (! $scheduled['ok']) {
                return back()->withInput()->withErrors(['sms' => $scheduled['error'] ?? 'Could not schedule SMS.']);
            }

            $displayTime = $scheduledUtc->copy()->setTimezone($timezone)->format('M d, Y g:i A');

            return back()->with('status', 'SMS scheduled via '.$resolvedSender.' for '.count($recipients)." recipient(s) on {$displayTime} ({$timezone}). Reserved cost: ₦".number_format($scheduled['required_cost'], 2).'.');
        }

        $outcome = $dispatcher->sendBatch($client, $recipients, $data['message'], $resolvedSender, $smsType);
        if (! empty($outcome['insufficient_balance'])) {
            return back()->withInput()->withErrors(['sms' => $outcome['last_error']]);
        }

        if ((int) $outcome['sent'] === 0) {
            return back()
                ->withInput()
                ->withErrors(['sms' => $outcome['last_error'] ?: 'SMS dispatch failed for all recipients.']);
        }

        $summary = count($recipients) === 1
            ? "SMS dispatched via {$resolvedSender} ({$outcome['last_status']}). Cost: ₦{$outcome['total_cost']}."
            : "Bulk SMS finished via {$resolvedSender}: {$outcome['sent']} sent, {$outcome['failed']} failed. Total Cost: ₦{$outcome['total_cost']}.";

        return back()->with('status', $summary);
    }

    public function cancelScheduledSms(Request $request, ScheduledSms $scheduledSms, SmsDispatchService $dispatcher): RedirectResponse
    {
        $owner = $request->user()->workspaceOwner();
        if (! $request->user()->isAdmin() && (int) $scheduledSms->client_id !== (int) $owner->id) {
            abort(403, 'You do not have permission to cancel this scheduled SMS.');
        }

        $result = $dispatcher->cancelCampaign($scheduledSms);
        if (! $result['ok']) {
            return back()->withErrors(['sms' => $result['message']]);
        }

        return back()->with('status', $result['message']);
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
