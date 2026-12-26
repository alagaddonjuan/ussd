<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AfricasTalkingService
{
    public const ACCEPTED_SMS_CODES = [100, 101, 102];

    public const REJECTED_SMS_STATUSES = [
        'InvalidSenderId',
        'InvalidPhoneNumber',
        'InsufficientBalance',
        'UserInBlackList',
        'UserInBlacklist',
        'RiskHold',
        'Rejected',
        'Failed',
        'DoNotDisturbRejection',
        'InvalidRequest',
        'InternalServerError',
    ];

    public function isLiveConfigured(): bool
    {
        $apiKey = trim((string) config('services.africastalking.api_key', ''));
        $username = trim((string) config('services.africastalking.username', ''));
        $dryRun = filter_var(config('services.africastalking.dry_run', true), FILTER_VALIDATE_BOOLEAN);

        return ! $dryRun && $apiKey !== '' && $username !== '';
    }

    public function resolveSenderId(string $smsType = 'transactional', ?string $preferredSenderId = null): string
    {
        $preferred = trim((string) ($preferredSenderId ?? ''));
        if ($preferred !== '') {
            return $preferred;
        }

        if (strtolower(trim($smsType)) === 'promotional') {
            return trim((string) config('services.africastalking.promo_sender_id', 'QFOURIPROMO')) ?: 'QFOURIPROMO';
        }

        return trim((string) config('services.africastalking.sender_id', 'QFOURI')) ?: 'QFOURI';
    }

    /**
     * Normalize Nigerian local/national phone inputs (e.g., 0803..., 234803...) into E.164 (+234...).
     */
    public static function normalizePhone(string $rawPhone): ?string
    {
        $clean = preg_replace('/[\s\-\(\)]+/', '', trim($rawPhone)) ?? '';
        if ($clean === '') {
            return null;
        }

        if (preg_match('/^\+[1-9]\d{6,14}$/', $clean) === 1) {
            return $clean;
        }

        if (preg_match('/^0([789][01]\d{8}|[1-9]\d{9})$/', $clean) === 1) {
            return '+234'.substr($clean, 1);
        }

        if (preg_match('/^234\d{10}$/', $clean) === 1) {
            return '+'.$clean;
        }

        if (preg_match('/^[789]\d{9}$/', $clean) === 1) {
            return '+234'.$clean;
        }

        if (preg_match('/^[1-9]\d{7,14}$/', $clean) === 1) {
            return '+'.$clean;
        }

        return null;
    }

    public static function parseCostAmount(mixed $rawCost): ?float
    {
        if ($rawCost === null || $rawCost === '') {
            return null;
        }

        if (is_numeric($rawCost)) {
            return max(0.0, round((float) $rawCost, 4));
        }

        if (preg_match('/(\d+(?:,\d{3})*(?:\.\d+)?)/', (string) $rawCost, $matches) === 1) {
            return max(0.0, round((float) str_replace(',', '', $matches[1]), 4));
        }

        return null;
    }

    /**
     * Fetch the configured Africa's Talking application wallet balance (read-only).
     *
     * @return array{ok: bool, configured: bool, balance?: string|null, raw?: mixed, message?: string}
     */
    public function getApplicationBalance(): array
    {
        $apiKey = trim((string) config('services.africastalking.api_key', ''));
        $username = trim((string) config('services.africastalking.username', ''));

        if (! $this->isLiveConfigured()) {
            return [
                'ok' => false,
                'configured' => false,
                'message' => 'AT live credentials not configured (dry-run mode).',
            ];
        }

        $baseUrl = rtrim((string) config('services.africastalking.base_url'), '/');

        try {
            $response = Http::withHeaders([
                'apiKey' => $apiKey,
                'Accept' => 'application/json',
            ])->timeout(10)->get("{$baseUrl}/version1/user", [
                'username' => $username,
            ]);

            if (! $response->successful()) {
                return [
                    'ok' => false,
                    'configured' => true,
                    'message' => 'AT User API returned HTTP '.$response->status(),
                ];
            }

            $data = $response->json();
            $balance = $data['UserData']['balance'] ?? null;

            return [
                'ok' => $balance !== null,
                'configured' => true,
                'balance' => $balance ? (string) $balance : null,
                'raw' => $data,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'configured' => true,
                'message' => 'AT API unreachable: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Send an SMS via Africa's Talking (or simulate when dry_run/no key).
     *
     * @return array{
     *     ok: bool,
     *     dry_run?: bool,
     *     status: string,
     *     sender_id?: string,
     *     to?: string,
     *     message_id?: string|null,
     *     upstream_cost?: float,
     *     failure_reason?: string|null,
     *     message: string,
     *     raw?: mixed
     * }
     */
    public function sendSms(string $to, string $message, ?string $senderId = null, string $smsType = 'transactional'): array
    {
        $normalizedTo = self::normalizePhone($to);
        $from = $this->resolveSenderId($smsType, $senderId);

        if ($normalizedTo === null) {
            return [
                'ok' => false,
                'status' => 'InvalidPhoneNumber',
                'sender_id' => $from,
                'to' => trim($to),
                'failure_reason' => 'Invalid recipient phone number format',
                'message' => "Invalid phone number: {$to}. Expected E.164 (e.g. +2348012345678) or 11-digit Nigerian format (e.g. 08012345678).",
            ];
        }

        $apiKey = trim((string) config('services.africastalking.api_key', ''));
        $username = trim((string) config('services.africastalking.username', ''));

        if (! $this->isLiveConfigured()) {
            return [
                'ok' => true,
                'dry_run' => true,
                'status' => 'Simulated',
                'sender_id' => $from,
                'to' => $normalizedTo,
                'message_id' => null,
                'upstream_cost' => 0.0,
                'failure_reason' => null,
                'message' => 'SMS queued in sandbox/dry-run mode.',
            ];
        }

        $baseUrl = rtrim((string) config('services.africastalking.base_url'), '/');
        $payload = [
            'username' => $username,
            'to' => $normalizedTo,
            'message' => $message,
            'from' => $from,
        ];

        try {
            $response = Http::withHeaders([
                'apiKey' => $apiKey,
                'Accept' => 'application/json',
            ])->asForm()->timeout(15)->post("{$baseUrl}/version1/messaging", $payload);
        } catch (\Throwable $e) {
            Log::warning('Africa\'s Talking SMS connection error', [
                'to' => $normalizedTo,
                'sender' => $from,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => 'Failed',
                'sender_id' => $from,
                'to' => $normalizedTo,
                'failure_reason' => $e->getMessage(),
                'message' => 'SMS gateway connection error: '.$e->getMessage(),
            ];
        }

        $rawBody = trim((string) $response->body());
        $data = $response->json();

        if (! $response->successful()) {
            $detail = is_array($data)
                ? (string) ($data['SMSMessageData']['Message'] ?? ($data['message'] ?? $rawBody))
                : $rawBody;
            $reason = trim("HTTP {$response->status()} {$detail}");

            Log::warning('Africa\'s Talking SMS HTTP failure', [
                'status' => $response->status(),
                'sender' => $from,
                'to' => $normalizedTo,
                'body' => mb_substr($rawBody, 0, 500),
            ]);

            return [
                'ok' => false,
                'status' => 'Failed',
                'sender_id' => $from,
                'to' => $normalizedTo,
                'failure_reason' => mb_substr($reason, 0, 250),
                'message' => 'SMS gateway API error: '.($detail !== '' ? $detail : 'HTTP '.$response->status()),
                'raw' => $data,
            ];
        }

        $smsData = is_array($data) ? ($data['SMSMessageData'] ?? []) : [];
        $summaryMsg = trim((string) ($smsData['Message'] ?? ''));
        $recipients = $smsData['Recipients'] ?? [];

        if (! is_array($recipients) || empty($recipients)) {
            $reason = $summaryMsg !== '' ? $summaryMsg : 'Gateway returned no recipient entries';

            return [
                'ok' => false,
                'status' => 'Rejected',
                'sender_id' => $from,
                'to' => $normalizedTo,
                'failure_reason' => mb_substr($reason, 0, 250),
                'message' => "SMS rejected by gateway: {$reason}",
                'raw' => $data,
            ];
        }

        $first = $recipients[0];
        $recipientStatus = trim((string) ($first['status'] ?? 'Sent'));
        $statusCode = isset($first['statusCode']) && is_numeric($first['statusCode'])
            ? (int) $first['statusCode']
            : null;
        $messageId = (! empty($first['messageId']) && $first['messageId'] !== 'None')
            ? (string) $first['messageId']
            : null;
        $upstreamCost = self::parseCostAmount($first['cost'] ?? null) ?? 0.0;

        $rejectedByCode = $statusCode !== null && ! in_array($statusCode, self::ACCEPTED_SMS_CODES, true);
        $rejectedByText = in_array($recipientStatus, self::REJECTED_SMS_STATUSES, true);

        if ($rejectedByCode || $rejectedByText) {
            $reason = $recipientStatus.($statusCode !== null ? " (code {$statusCode})" : '');

            Log::warning('Africa\'s Talking SMS recipient rejected', [
                'sender' => $from,
                'to' => $normalizedTo,
                'status' => $recipientStatus,
                'statusCode' => $statusCode,
                'summary' => $summaryMsg,
            ]);

            return [
                'ok' => false,
                'dry_run' => false,
                'status' => $recipientStatus ?: 'Rejected',
                'sender_id' => $from,
                'to' => $normalizedTo,
                'message_id' => $messageId,
                'upstream_cost' => $upstreamCost,
                'failure_reason' => mb_substr($reason, 0, 250),
                'message' => "SMS rejected by gateway: {$reason}".($summaryMsg !== '' ? " ({$summaryMsg})" : ''),
                'raw' => $data,
            ];
        }

        return [
            'ok' => true,
            'dry_run' => false,
            'status' => $recipientStatus ?: 'Sent',
            'sender_id' => $from,
            'to' => $normalizedTo,
            'message_id' => $messageId,
            'upstream_cost' => $upstreamCost,
            'failure_reason' => null,
            'message' => 'SMS dispatched successfully.',
            'raw' => $data,
        ];
    }

    /**
     * Send Airtime via Africa's Talking (or simulate when dry_run/no key).
     *
     * @return array{ok: bool, status: string, message: string, raw?: mixed}
     */
    public function sendAirtime(string $phoneNumber, float $amount, string $currencyCode = 'NGN'): array
    {
        $normalizedPhone = self::normalizePhone($phoneNumber) ?? trim($phoneNumber);
        $apiKey = trim((string) config('services.africastalking.api_key', ''));
        $username = trim((string) config('services.africastalking.username', ''));

        if (! $this->isLiveConfigured()) {
            return [
                'ok' => true,
                'status' => 'Simulated',
                'message' => 'Airtime request recorded in sandbox/dry-run mode.',
            ];
        }

        $baseUrl = rtrim((string) config('services.africastalking.base_url'), '/');
        $recipients = json_encode([[
            'phoneNumber' => $normalizedPhone,
            'amount' => "{$currencyCode} {$amount}",
        ]]);

        try {
            $response = Http::withHeaders([
                'apiKey' => $apiKey,
                'Accept' => 'application/json',
            ])->asForm()->timeout(15)->post("{$baseUrl}/version1/airtime/send", [
                'username' => $username,
                'recipients' => $recipients,
            ]);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'status' => 'Failed',
                'message' => 'Africa\'s Talking Airtime connection error: '.$e->getMessage(),
            ];
        }

        if (! $response->successful()) {
            return [
                'ok' => false,
                'status' => 'Failed',
                'message' => 'Africa\'s Talking Airtime error: HTTP '.$response->status(),
                'raw' => $response->json(),
            ];
        }

        $data = $response->json();
        $status = (string) ($data['responses'][0]['status'] ?? 'Sent');
        if (strtolower($status) === 'failed' || strtolower($status) === 'invalidrequest') {
            return [
                'ok' => false,
                'status' => $status,
                'message' => 'Airtime rejected: '.($data['responses'][0]['errorMessage'] ?? $status),
                'raw' => $data,
            ];
        }

        return [
            'ok' => true,
            'status' => $status,
            'message' => 'Airtime dispatched successfully.',
            'raw' => $data,
        ];
    }
}
