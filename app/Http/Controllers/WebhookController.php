<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ScheduledSms;
use App\Models\SmsLog;
use App\Models\Transaction;
use App\Models\WebhookLog;
use App\Services\AfricasTalkingService;
use App\Services\PaystackService;
use App\Services\RexpayService;
use App\Services\UssdEngineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    public function paystack(Request $request, PaystackService $paystack): Response
    {
        $rawBody = $request->getContent();
        $signature = $request->header('x-paystack-signature');

        if (! $paystack->verifyWebhookSignature($rawBody, $signature)) {
            WebhookLog::create([
                'provider' => 'paystack',
                'endpoint' => '/billing/webhook',
                'status_code' => 401,
                'outcome' => 'invalid_signature',
                'payload' => mb_substr($rawBody, 0, 500),
                'created_at' => now(),
            ]);

            return response('Invalid Signature', 401);
        }

        $event = $request->json()->all();

        if (($event['event'] ?? null) === 'charge.success') {
            $data = $event['data'] ?? [];
            $reference = (string) ($data['reference'] ?? '');
            $amountKobo = (int) ($data['amount'] ?? 0);
            $clientId = $data['metadata']['client_id'] ?? null;
            $tokenAmount = (int) round($amountKobo / 100);

            if ($reference !== '' && $clientId && $tokenAmount > 0) {
                DB::transaction(function () use ($reference, $clientId, $tokenAmount): void {
                    $tx = Transaction::query()->where('reference', $reference)->lockForUpdate()->first();

                    if ($tx && strtolower((string) $tx->status) === 'success') {
                        return;
                    }

                    if ($tx) {
                        $tx->update([
                            'status' => 'success',
                            'tokens_purchased' => $tokenAmount,
                        ]);
                    } else {
                        Transaction::create([
                            'client_id' => $clientId,
                            'type' => 'credit',
                            'reference' => $reference,
                            'amount' => $tokenAmount,
                            'tokens_purchased' => $tokenAmount,
                            'status' => 'success',
                            'gateway' => 'paystack',
                            'created_at' => now(),
                        ]);
                    }

                    Client::query()->whereKey($clientId)->increment('token_balance', $tokenAmount);
                });

                Log::info('Paystack webhook credited client', [
                    'client_id' => $clientId,
                    'reference' => $reference,
                    'tokens' => $tokenAmount,
                ]);
            }
        }

        WebhookLog::create([
            'provider' => 'paystack',
            'endpoint' => '/billing/webhook',
            'status_code' => 200,
            'outcome' => ($event['event'] ?? 'ok'),
            'payload' => mb_substr($rawBody, 0, 500),
            'created_at' => now(),
        ]);

        return response('OK', 200);
    }

    public function rexpay(Request $request, RexpayService $rexpay): JsonResponse
    {
        $rawBody = $request->getContent();
        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            $payload = $request->all();
        }

        $reference = trim((string) (
            $payload['reference']
            ?? $payload['transactionReference']
            ?? data_get($payload, 'data.reference')
            ?? data_get($payload, 'data.transactionReference')
            ?? ''
        ));

        if ($reference === '') {
            WebhookLog::create([
                'provider' => 'rexpay',
                'endpoint' => '/billing/webhook/rexpay',
                'status_code' => 400,
                'outcome' => 'missing_reference',
                'payload' => mb_substr($rawBody, 0, 500),
                'created_at' => now(),
            ]);

            return response()->json(['status' => 'error', 'message' => 'Missing Reference'], 400);
        }

        // Route shared-merchant RexPay webhooks cleanly to sibling sites when configured
        $upperRef = strtoupper($reference);
        if (! str_starts_with($upperRef, 'RXP')) {
            $forwardTarget = match (true) {
                str_starts_with($upperRef, 'EVNT'), str_starts_with($upperRef, 'EVT') => trim((string) config('services.rexpay.events_webhook_url', '')),
                str_starts_with($upperRef, 'HOST'), str_starts_with($upperRef, 'WHMCS') => trim((string) config('services.rexpay.hosting_webhook_url', '')),
                default => '',
            };

            if ($forwardTarget !== '') {
                try {
                    Http::timeout(8)->asJson()->post($forwardTarget, $payload);
                } catch (\Throwable $e) {
                    Log::warning('RexPay shared webhook forward failed', [
                        'reference' => $reference,
                        'target' => $forwardTarget,
                        'error' => $e->getMessage(),
                    ]);
                }

                WebhookLog::create([
                    'provider' => 'rexpay',
                    'endpoint' => '/billing/webhook/rexpay',
                    'status_code' => 200,
                    'outcome' => 'ok',
                    'payload' => mb_substr($rawBody, 0, 500),
                    'created_at' => now(),
                ]);

                return response()->json(['status' => 'success', 'message' => 'Forwarded'], 200);
            }
        }

        $verifyResult = $rexpay->verify($reference);
        if (empty($verifyResult['ok'])) {
            WebhookLog::create([
                'provider' => 'rexpay',
                'endpoint' => '/billing/webhook/rexpay',
                'status_code' => 200,
                'outcome' => 'ok',
                'payload' => mb_substr($rawBody, 0, 500),
                'created_at' => now(),
            ]);

            return response()->json(['status' => 'acknowledged', 'message' => 'Pending verification'], 200);
        }

        $tx = Transaction::query()
            ->where('reference', $reference)
            ->where('gateway', 'rexpay')
            ->first();

        $outcome = 'charge.success';
        if ($tx) {
            $settled = $rexpay->settleTransaction($tx, $verifyResult);
            if (! empty($settled['partial'])) {
                $outcome = 'partial_payment';
            }
            if (! empty($settled['settled'])) {
                Log::info('RexPay webhook credited client', [
                    'client_id' => $tx->client_id,
                    'reference' => $reference,
                    'tokens' => $settled['credited'] ?? $tx->amount,
                ]);
            }
        } else {
            $clientId = (int) (
                data_get($payload, 'metadata.client_id')
                ?? data_get($payload, 'data.metadata.client_id')
                ?? data_get($verifyResult, 'raw.data.metadata.client_id')
                ?? data_get($verifyResult, 'raw.metadata.client_id')
                ?? 0
            );
            $verifiedAmount = (float) ($verifyResult['amount'] ?? 0);

            if ($clientId > 0 && $verifiedAmount > 0 && Client::query()->whereKey($clientId)->exists()) {
                $tokenAmount = (int) round($verifiedAmount);
                DB::transaction(function () use ($reference, $clientId, $tokenAmount): void {
                    if (Transaction::query()->where('reference', $reference)->lockForUpdate()->exists()) {
                        return;
                    }

                    Transaction::create([
                        'client_id' => $clientId,
                        'type' => 'credit',
                        'reference' => $reference,
                        'amount' => $tokenAmount,
                        'tokens_purchased' => $tokenAmount,
                        'status' => 'success',
                        'gateway' => 'rexpay',
                        'notes' => 'Wallet top-up via RexPay webhook',
                        'created_at' => now(),
                    ]);

                    Client::query()->whereKey($clientId)->increment('token_balance', $tokenAmount);
                });

                Log::info('RexPay webhook created and credited transaction', [
                    'client_id' => $clientId,
                    'reference' => $reference,
                    'tokens' => $tokenAmount,
                ]);
            }
        }

        WebhookLog::create([
            'provider' => 'rexpay',
            'endpoint' => '/billing/webhook/rexpay',
            'status_code' => 200,
            'outcome' => $outcome,
            'payload' => mb_substr($rawBody, 0, 500),
            'created_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'message' => 'State processed cleanly.'], 200);
    }

    public function smsDelivery(Request $request, UssdEngineService $engine): Response
    {
        $start = microtime(true);

        $messageId = trim((string) ($request->input('id') ?? $request->input('messageId') ?? $request->input('msgId') ?? ''));
        $status = trim((string) ($request->input('status') ?? $request->input('deliveryStatus') ?? ''));
        $rawPhone = trim((string) ($request->input('phoneNumber') ?? $request->input('to') ?? ''));
        $phone = AfricasTalkingService::normalizePhone($rawPhone) ?? $rawPhone;
        $networkCode = trim((string) ($request->input('networkCode') ?? ''));
        $failureReason = trim((string) (
            $request->input('failureReason')
            ?? $request->input('errorMessage')
            ?? $request->input('description')
            ?? $request->input('reason')
            ?? ''
        ));
        $retryCount = $request->input('retryCount');
        $atCost = AfricasTalkingService::parseCostAmount($request->input('cost'));

        $smsLog = null;
        if ($messageId !== '') {
            $smsLog = SmsLog::query()->where('message_id', $messageId)->orderByDesc('id')->first();
        }
        if (! $smsLog && $phone !== '') {
            $smsLog = SmsLog::query()
                ->where('phone_number', $phone)
                ->where('created_at', '>=', now()->subHours(48))
                ->orderByDesc('id')
                ->first();
        }

        $normalizedStatus = strtolower($status);
        $isFailure = in_array($normalizedStatus, ['rejected', 'failed', 'deliveryfailure', 'expired', 'invalid', 'undelivered'], true);

        if ($smsLog) {
            if ($isFailure && $failureReason === '') {
                $resolvedNetwork = $networkCode !== ''
                    ? $engine->resolveNetworkName($networkCode, $phone)
                    : ($smsLog->network_code ?: 'carrier route');
                $retryNote = ($retryCount !== null && $retryCount !== '') ? ", retries: {$retryCount}" : '';
                $failureReason = sprintf(
                    'Carrier DLR %s (%s — check DND or sender ID route%s)',
                    $status !== '' ? $status : 'Rejected',
                    $resolvedNetwork,
                    $retryNote
                );
            }

            $updates = [];
            if ($status !== '') {
                $updates['status'] = $status;
            }
            if ($networkCode !== '') {
                $updates['network_code'] = $engine->resolveNetworkName($networkCode, $phone);
            }
            if ($failureReason !== '') {
                $updates['failure_reason'] = mb_substr($failureReason, 0, 250);
            }
            if ($atCost !== null) {
                $updates['upstream_cost'] = $atCost;
            }
            if ($messageId !== '' && empty($smsLog->message_id)) {
                $updates['message_id'] = $messageId;
            }
            if ($isFailure || in_array($normalizedStatus, ['success', 'sent', 'delivered'], true)) {
                $updates['delivered_at'] = now();
            }

            if (! empty($updates)) {
                $smsLog->update($updates);
            }

            if ($isFailure && $smsLog->scheduled_sms_id) {
                $scheduled = ScheduledSms::query()->find($smsLog->scheduled_sms_id);
                if ($scheduled) {
                    $note = sprintf('DLR %s (%s): %s', $status !== '' ? $status : 'Rejected', $phone, $failureReason);
                    $existing = trim((string) $scheduled->error_summary);
                    $combined = $existing === '' ? $note : ($existing.'; '.$note);
                    $scheduled->update([
                        'error_summary' => mb_substr($combined, 0, 250),
                    ]);
                }
            }
        }

        $outcome = $status !== '' ? $status : 'ok';
        try {
            WebhookLog::create([
                'provider' => 'sms_gateway',
                'endpoint' => '/'.ltrim($request->path(), '/'),
                'status_code' => 200,
                'latency_ms' => (int) round((microtime(true) - $start) * 1000),
                'outcome' => $outcome,
                'payload' => mb_substr(json_encode([
                    'id' => $messageId,
                    'phoneNumber' => $phone,
                    'networkCode' => $networkCode,
                    'status' => $status,
                    'failureReason' => $failureReason,
                    'retryCount' => $retryCount,
                    'cost' => $request->input('cost'),
                ]) ?: '', 0, 480),
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
        }

        return response('OK', 200)->header('Content-Type', 'text/plain; charset=UTF-8');
    }
}
