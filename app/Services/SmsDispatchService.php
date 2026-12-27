<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ScheduledSms;
use App\Models\SmsLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SmsDispatchService
{
    public function __construct(
        protected AfricasTalkingService $at,
        protected LowBalanceNotifier $notifier
    ) {}

    /**
     * Extract unique normalized E.164 phone numbers from string or array inputs.
     *
     * @param  string|array<int, string>  $rawInput
     * @return array<int, string>
     */
    public function parseRecipients(string|array $rawInput): array
    {
        $tokens = is_array($rawInput)
            ? $rawInput
            : (preg_split('/[\r\n,;]+/', $rawInput, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        $numbers = [];
        foreach ($tokens as $token) {
            $clean = trim((string) $token, " \t\"'");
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

    public function calculateUnitCost(Client $client, string $message): float
    {
        $rate = $client->getServicePrice('SMS', 3.50);
        $pages = max(1, (int) ceil(mb_strlen($message) / 160));

        return round($pages * $rate, 2);
    }

    /**
     * Send an SMS batch immediately (charging wallet upfront unless already reserved by a scheduled job).
     *
     * @param  array<int, string>  $recipients
     * @return array{
     *     ok: bool,
     *     insufficient_balance?: bool,
     *     required_cost?: float,
     *     sender_id: string,
     *     sms_type: string,
     *     sent: int,
     *     failed: int,
     *     total_cost: float,
     *     last_status: string,
     *     last_error: string|null,
     *     balance: float,
     *     results: array<int, array<string, mixed>>
     * }
     */
    public function sendBatch(
        Client $client,
        array $recipients,
        string $message,
        string $senderId,
        string $smsType = 'transactional',
        ?int $scheduledSmsId = null,
        bool $alreadyReserved = false
    ): array {
        $unitCost = $this->calculateUnitCost($client, $message);
        $totalCost = round($unitCost * count($recipients), 2);

        if (! $alreadyReserved) {
            $charged = DB::transaction(function () use ($client, $totalCost): bool {
                $locked = Client::query()->whereKey($client->id)->lockForUpdate()->first();
                if (! $locked || (float) $locked->token_balance < $totalCost) {
                    return false;
                }
                $locked->decrement('token_balance', $totalCost);

                return true;
            });

            if (! $charged) {
                $client->refresh();

                return [
                    'ok' => false,
                    'insufficient_balance' => true,
                    'required_cost' => $totalCost,
                    'sender_id' => $senderId,
                    'sms_type' => $smsType,
                    'sent' => 0,
                    'failed' => count($recipients),
                    'total_cost' => 0.0,
                    'last_status' => 'InsufficientBalance',
                    'last_error' => "Insufficient token balance. Required: ₦{$totalCost} for ".count($recipients).' recipient(s).',
                    'balance' => (float) $client->token_balance,
                    'results' => [],
                ];
            }
        }

        $sent = 0;
        $failed = 0;
        $lastError = null;
        $lastStatus = 'Dispatched';
        $results = [];

        foreach ($recipients as $recipient) {
            $result = $this->at->sendSms($recipient, $message, $senderId, $smsType);
            $effectiveSender = (string) ($result['sender_id'] ?? $senderId);
            $effectivePhone = (string) ($result['to'] ?? $recipient);

            if (empty($result['ok'])) {
                $failed++;
                $reason = (string) ($result['failure_reason'] ?? ($result['message'] ?? 'Rejected'));
                $lastError = (string) ($result['message'] ?? $reason);
                Client::query()->whereKey($client->id)->increment('token_balance', $unitCost);

                SmsLog::create([
                    'client_id' => $client->id,
                    'scheduled_sms_id' => $scheduledSmsId,
                    'sender_id' => $effectiveSender,
                    'sms_type' => $smsType,
                    'phone_number' => $effectivePhone,
                    'message' => $message,
                    'message_id' => $result['message_id'] ?? null,
                    'cost' => 0,
                    'upstream_cost' => (float) ($result['upstream_cost'] ?? 0),
                    'status' => (string) ($result['status'] ?: 'Failed'),
                    'failure_reason' => mb_substr($reason, 0, 250),
                    'created_at' => now(),
                ]);

                $results[] = [
                    'to' => $effectivePhone,
                    'status' => (string) ($result['status'] ?: 'Failed'),
                    'error' => $reason,
                ];

                continue;
            }

            $sent++;
            $lastStatus = (string) ($result['status'] ?? 'Sent');
            SmsLog::create([
                'client_id' => $client->id,
                'scheduled_sms_id' => $scheduledSmsId,
                'sender_id' => $effectiveSender,
                'sms_type' => $smsType,
                'phone_number' => $effectivePhone,
                'message' => $message,
                'message_id' => $result['message_id'] ?? null,
                'cost' => $unitCost,
                'upstream_cost' => (float) ($result['upstream_cost'] ?? 0),
                'status' => $lastStatus,
                'created_at' => now(),
            ]);

            $results[] = [
                'to' => $effectivePhone,
                'status' => $lastStatus,
                'message_id' => $result['message_id'] ?? null,
            ];
        }

        $client->refresh();
        $this->notifier->checkAndNotify($client);

        return [
            'ok' => $sent > 0,
            'sender_id' => $senderId,
            'sms_type' => $smsType,
            'sent' => $sent,
            'failed' => $failed,
            'total_cost' => round($sent * $unitCost, 2),
            'last_status' => $lastStatus,
            'last_error' => $lastError,
            'balance' => (float) $client->token_balance,
            'results' => $results,
        ];
    }

    /**
     * Reserve wallet tokens upfront and queue an SMS campaign for future dispatch.
     *
     * @param  array<int, string>  $recipients
     * @return array{ok: bool, scheduled?: ScheduledSms, required_cost: float, balance: float, error?: string}
     */
    public function scheduleBatch(
        Client $client,
        array $recipients,
        string $message,
        string $senderId,
        string $smsType,
        Carbon $scheduledAtUtc,
        string $timezone = 'Africa/Lagos',
        ?int $actorId = null
    ): array {
        $unitCost = $this->calculateUnitCost($client, $message);
        $reservedCost = round($unitCost * count($recipients), 2);

        $job = DB::transaction(function () use ($client, $recipients, $message, $senderId, $smsType, $unitCost, $reservedCost, $scheduledAtUtc, $timezone, $actorId): ?ScheduledSms {
            $locked = Client::query()->whereKey($client->id)->lockForUpdate()->first();
            if (! $locked || (float) $locked->token_balance < $reservedCost) {
                return null;
            }

            $locked->decrement('token_balance', $reservedCost);

            return ScheduledSms::create([
                'client_id' => $locked->id,
                'created_by' => $actorId ?? $locked->id,
                'sender_id' => $senderId,
                'sms_type' => $smsType,
                'recipients_json' => array_values($recipients),
                'recipient_count' => count($recipients),
                'message' => $message,
                'unit_cost' => $unitCost,
                'reserved_cost' => $reservedCost,
                'timezone' => $timezone,
                'scheduled_at' => $scheduledAtUtc,
                'status' => 'Scheduled',
                'created_at' => now(),
            ]);
        });

        $client->refresh();
        if (! $job) {
            return [
                'ok' => false,
                'required_cost' => $reservedCost,
                'balance' => (float) $client->token_balance,
                'error' => "Insufficient token balance. Required: ₦{$reservedCost} for ".count($recipients).' recipient(s).',
            ];
        }

        return [
            'ok' => true,
            'scheduled' => $job,
            'required_cost' => $reservedCost,
            'balance' => (float) $client->token_balance,
        ];
    }

    /**
     * Atomically dispatch all due scheduled SMS jobs (or a specific due job ID).
     *
     * @return array{processed: int, sent: int, failed: int}
     */
    public function dispatchDueCampaigns(?int $onlyJobId = null): array
    {
        $ids = ScheduledSms::query()
            ->where('status', 'Scheduled')
            ->where('scheduled_at', '<=', now())
            ->when($onlyJobId !== null, fn ($q) => $q->where('id', $onlyJobId))
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->pluck('id');

        $summary = ['processed' => 0, 'sent' => 0, 'failed' => 0];

        foreach ($ids as $jobId) {
            $claimed = DB::transaction(function () use ($jobId): ?ScheduledSms {
                $row = ScheduledSms::query()->whereKey($jobId)->lockForUpdate()->first();
                if (! $row || $row->status !== 'Scheduled' || ($row->scheduled_at && $row->scheduled_at->gt(now()))) {
                    return null;
                }

                $row->update(['status' => 'Processing']);

                return $row->fresh();
            });

            if (! $claimed) {
                continue;
            }

            $client = Client::find($claimed->client_id);
            $recipients = is_array($claimed->recipients_json) ? $claimed->recipients_json : [];

            if (! $client || $client->status !== 'active' || empty($recipients)) {
                DB::transaction(function () use ($claimed, $client): void {
                    if ($client && (float) $claimed->reserved_cost > 0) {
                        $client->increment('token_balance', (float) $claimed->reserved_cost);
                    }
                    $claimed->update([
                        'status' => 'Failed',
                        'failed_count' => $claimed->recipient_count,
                        'error_summary' => ! $client || $client->status !== 'active' ? 'Client inactive at dispatch time (refunded)' : 'No recipients in schedule',
                        'dispatched_at' => now(),
                    ]);
                });
                $summary['processed']++;
                $summary['failed'] += (int) $claimed->recipient_count;

                continue;
            }

            $outcome = $this->sendBatch(
                $client,
                $recipients,
                (string) $claimed->message,
                (string) $claimed->sender_id,
                (string) ($claimed->sms_type ?: 'transactional'),
                $claimed->id,
                true
            );

            $finalStatus = $outcome['sent'] > 0
                ? ($outcome['failed'] > 0 ? 'Partial' : 'Sent')
                : 'Failed';

            $claimed->update([
                'status' => $finalStatus,
                'sent_count' => $outcome['sent'],
                'failed_count' => $outcome['failed'],
                'error_summary' => $outcome['last_error'] ? mb_substr((string) $outcome['last_error'], 0, 250) : null,
                'dispatched_at' => now(),
            ]);

            $summary['processed']++;
            $summary['sent'] += $outcome['sent'];
            $summary['failed'] += $outcome['failed'];
        }

        return $summary;
    }

    /**
     * Cancel a pending scheduled SMS and refund its reserved balance atomically.
     *
     * @return array{ok: bool, refunded: float, message: string}
     */
    public function cancelCampaign(ScheduledSms $scheduledSms): array
    {
        return DB::transaction(function () use ($scheduledSms): array {
            $locked = ScheduledSms::query()->whereKey($scheduledSms->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'Scheduled') {
                return [
                    'ok' => false,
                    'refunded' => 0.0,
                    'message' => 'Only pending scheduled messages can be cancelled.',
                ];
            }

            $refund = round((float) $locked->reserved_cost, 2);
            if ($refund > 0) {
                Client::query()->whereKey($locked->client_id)->increment('token_balance', $refund);
            }

            $locked->update([
                'status' => 'Cancelled',
                'dispatched_at' => now(),
            ]);

            return [
                'ok' => true,
                'refunded' => $refund,
                'message' => "Scheduled SMS cancelled and ₦".number_format($refund, 2)." refunded to wallet.",
            ];
        });
    }
}
