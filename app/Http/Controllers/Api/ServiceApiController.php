<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AirtimeLog;
use App\Models\ApiKey;
use App\Models\Client;
use App\Services\AfricasTalkingService;
use App\Services\LowBalanceNotifier;
use App\Services\SmsDispatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ServiceApiController extends Controller
{
    protected ?ApiKey $resolvedApiKey = null;

    public function sendSms(Request $request, AfricasTalkingService $at, SmsDispatchService $dispatcher): JsonResponse
    {
        return $this->handledApiCall($request, '/api/v1/sms/send', fn () => $this->processSms($request, $at, $dispatcher));
    }

    protected function processSms(Request $request, AfricasTalkingService $at, SmsDispatchService $dispatcher): JsonResponse
    {
        $client = $this->authenticateApiClient($request, 'sms');
        if ($client instanceof JsonResponse) {
            return $client;
        }

        $data = $request->validate([
            'to' => ['required'],
            'message' => ['required', 'string', 'max:1600'],
            'sender_id' => ['nullable', 'string', 'max:20'],
            'sms_type' => ['nullable', 'in:transactional,promotional'],
            'scheduled_at' => ['nullable', 'date'],
            'timezone' => ['nullable', 'timezone'],
        ]);

        $recipients = $dispatcher->parseRecipients($data['to']);
        if (empty($recipients)) {
            return response()->json(['ok' => false, 'message' => 'No valid recipient numbers supplied.'], 422);
        }

        $smsType = (string) ($data['sms_type'] ?? 'transactional');
        $resolvedSender = $at->resolveSenderId(
            $smsType,
            trim((string) ($data['sender_id'] ?? ($smsType === 'transactional' ? ($client->sender_id ?? '') : '')))
        );

        if (! empty($data['scheduled_at'])) {
            $timezone = (string) ($data['timezone'] ?? 'Africa/Lagos');
            $scheduledUtc = Carbon::parse((string) $data['scheduled_at'], $timezone)->setTimezone('UTC');
            if ($scheduledUtc->lt(now()->subMinutes(2))) {
                return response()->json(['ok' => false, 'message' => 'scheduled_at must be in the future.'], 422);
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
                $client->id
            );

            if (! $scheduled['ok']) {
                return response()->json(['ok' => false, 'message' => $scheduled['error']], 402);
            }

            $job = $scheduled['scheduled'];

            return response()->json([
                'ok' => true,
                'scheduled' => true,
                'scheduled_sms_id' => $job->id,
                'sender_id' => $resolvedSender,
                'sms_type' => $smsType,
                'recipient_count' => $job->recipient_count,
                'reserved_cost' => $scheduled['required_cost'],
                'scheduled_at_utc' => $job->scheduled_at->toIso8601String(),
                'timezone' => $timezone,
                'balance' => $scheduled['balance'],
            ], 202);
        }

        $outcome = $dispatcher->sendBatch($client, $recipients, $data['message'], $resolvedSender, $smsType);
        if (! empty($outcome['insufficient_balance'])) {
            return response()->json(['ok' => false, 'message' => $outcome['last_error']], 402);
        }

        return response()->json([
            'ok' => $outcome['ok'],
            'sender_id' => $resolvedSender,
            'sms_type' => $smsType,
            'sent' => $outcome['sent'],
            'failed' => $outcome['failed'],
            'total_cost' => $outcome['total_cost'],
            'balance' => $outcome['balance'],
            'results' => $outcome['results'],
        ], $outcome['sent'] > 0 ? 200 : 502);
    }

    public function sendAirtime(Request $request, AfricasTalkingService $at, LowBalanceNotifier $notifier): JsonResponse
    {
        return $this->handledApiCall($request, '/api/v1/airtime/vend', fn () => $this->processAirtime($request, $at, $notifier));
    }

    protected function processAirtime(Request $request, AfricasTalkingService $at, LowBalanceNotifier $notifier): JsonResponse
    {
        $client = $this->authenticateApiClient($request, 'airtime');
        if ($client instanceof JsonResponse) {
            return $client;
        }

        $data = $request->validate([
            'phone_number' => ['required', 'string', 'max:32'],
            'amount' => ['required', 'numeric', 'min:50', 'max:50000'],
            'network' => ['nullable', 'string', 'max:50'],
        ]);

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
            return response()->json(['ok' => false, 'message' => "Insufficient wallet balance. Required: ₦{$amount}."], 402);
        }

        $result = $at->sendAirtime($data['phone_number'], $amount);
        if (! $result['ok']) {
            Client::query()->whereKey($client->id)->increment('token_balance', $amount);

            return response()->json(['ok' => false, 'message' => $result['message']], 502);
        }

        AirtimeLog::create([
            'client_id' => $client->id,
            'phone_number' => $data['phone_number'],
            'network' => $data['network'] ?? 'Nigeria',
            'amount' => $amount,
            'status' => $result['status'],
            'created_at' => now(),
        ]);

        $client->refresh();
        $notifier->checkAndNotify($client);

        return response()->json([
            'ok' => true,
            'status' => $result['status'],
            'amount' => $amount,
            'balance' => (float) $client->token_balance,
        ]);
    }

    protected function handledApiCall(Request $request, string $endpoint, \Closure $callback): JsonResponse
    {
        $this->resolvedApiKey = null;

        try {
            $response = $callback();
            $this->recordApiLog($request, $endpoint, $response->getStatusCode());

            return $response;
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->recordApiLog($request, $endpoint, 422);
            throw $e;
        }
    }

    protected function recordApiLog(Request $request, string $endpoint, int $statusCode): void
    {
        if (! $this->resolvedApiKey || ! $this->resolvedApiKey->client_id) {
            return;
        }

        \App\Models\ApiRequestLog::create([
            'client_id' => $this->resolvedApiKey->client_id,
            'api_key_id' => $this->resolvedApiKey->id,
            'endpoint' => '/' . ltrim($request->path() ?: $endpoint, '/'),
            'ip_address' => $request->ip(),
            'status_code' => $statusCode,
            'created_at' => now(),
        ]);
    }

    protected function authenticateApiClient(Request $request, ?string $requiredScope = null): Client|JsonResponse
    {
        $rawKey = trim((string) ($request->header('X-API-Key') ?: $request->bearerToken() ?: $request->input('api_key', '')));
        if ($rawKey === '') {
            return response()->json(['ok' => false, 'message' => 'Missing X-API-Key header.'], 401);
        }

        $keyRecord = ApiKey::query()->with('client')->where('api_key', $rawKey)->first();
        if (! $keyRecord || ! $keyRecord->client) {
            return response()->json(['ok' => false, 'message' => 'Invalid or inactive API key.'], 401);
        }

        $this->resolvedApiKey = $keyRecord;

        if ($keyRecord->client->status !== 'active') {
            return response()->json(['ok' => false, 'message' => 'Invalid or inactive API key.'], 401);
        }

        $whitelist = trim((string) ($keyRecord->whitelisted_ips ?? ''));
        if ($whitelist !== '') {
            $allowed = array_filter(array_map('trim', explode(',', $whitelist)));
            if (! in_array($request->ip(), $allowed, true)) {
                return response()->json(['ok' => false, 'message' => 'Client IP is not whitelisted for this API key.'], 403);
            }
        }

        if ($requiredScope !== null && ! $keyRecord->allowsScope($requiredScope)) {
            return response()->json([
                'ok' => false,
                'message' => "API key scope does not permit '{$requiredScope}'.",
            ], 403);
        }

        $limit = max(1, (int) ($keyRecord->rate_limit_per_min ?: 60));
        $rateKey = 'api-key:' . $keyRecord->id;
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($rateKey, $limit)) {
            $retryAfter = max(1, \Illuminate\Support\Facades\RateLimiter::availableIn($rateKey));

            return response()->json([
                'ok' => false,
                'message' => 'API key rate limit exceeded.',
                'retry_after_seconds' => $retryAfter,
            ], 429, ['Retry-After' => (string) $retryAfter]);
        }

        \Illuminate\Support\Facades\RateLimiter::hit($rateKey, 60);

        $keyRecord->update([
            'last_used_at' => now(),
            'last_used_ip' => $request->ip(),
        ]);

        return $keyRecord->client;
    }

    /**
     * @param  mixed  $rawTo
     * @return array<int, string>
     */
    protected function normalizeRecipients(mixed $rawTo): array
    {
        $items = is_array($rawTo) ? $rawTo : preg_split('/[\s,;]+/', (string) $rawTo, -1, PREG_SPLIT_NO_EMPTY);
        $numbers = [];
        foreach ($items ?: [] as $value) {
            $normalized = AfricasTalkingService::normalizePhone((string) $value);
            if ($normalized !== null) {
                $numbers[] = $normalized;
            }
        }

        return array_values(array_unique($numbers));
    }
}
