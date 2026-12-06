<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RexpayService
{
    public function pgsBaseUrl(): string
    {
        return rtrim((string) (config('services.rexpay.base_url') ?: 'https://pgs.globalaccelerex.com'), '/');
    }

    public function cpsBaseUrl(): string
    {
        $explicit = trim((string) config('services.rexpay.cps_base_url', ''));
        if ($explicit !== '') {
            return rtrim($explicit, '/');
        }

        $isSandbox = str_contains(strtolower($this->pgsBaseUrl()), 'sandbox');

        return $isSandbox
            ? 'https://pgs-sandbox.globalaccelerex.com'
            : 'https://cps.globalaccelerex.com';
    }

    public function isConfigured(): bool
    {
        return $this->clientId() !== '' && $this->secretKey() !== '';
    }

    protected function clientId(): string
    {
        return trim((string) config('services.rexpay.client_id', ''));
    }

    protected function secretKey(): string
    {
        return trim((string) config('services.rexpay.secret_key', ''));
    }

    /**
     * Initialize a RexPay hosted checkout session via Global Accelerex PGS v2.
     *
     * @return array{ok: bool, authorization_url?: string, message?: string, raw?: mixed}
     */
    public function initialize(
        string $email,
        float $amountNgn,
        string $reference,
        string $callbackUrl,
        int $clientId,
        ?string $webhookUrl = null,
        ?string $customerName = null
    ): array {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'message' => 'RexPay client ID and secret key are not configured in .env.'];
        }

        $pgsBase = $this->pgsBaseUrl();
        $amount = round($amountNgn, 2);

        $payload = [
            'reference' => $reference,
            'customerReference' => $reference,
            'userId' => $email,
            'amount' => $amount,
            'currency' => 'NGN',
            'email' => $email,
            'callbackUrl' => $callbackUrl,
            'callback_url' => $callbackUrl,
            'returnUrl' => $callbackUrl,
            'return_url' => $callbackUrl,
            'redirectUrl' => $callbackUrl,
            'redirect_url' => $callbackUrl,
            'metadata' => array_filter([
                'client_id' => (string) $clientId,
                'email' => $email,
                'customerName' => $customerName,
                'reference' => $reference,
            ]),
        ];

        if (! empty($webhookUrl)) {
            $payload['webhookUrl'] = $webhookUrl;
            $payload['notificationUrl'] = $webhookUrl;
        }

        try {
            $response = Http::withBasicAuth($this->clientId(), $this->secretKey())
                ->acceptJson()
                ->asJson()
                ->timeout(20)
                ->post("{$pgsBase}/api/pgs/payment/v2/createPayment", $payload);

            $json = $response->json();

            if (! $response->successful()) {
                Log::error('RexPay init failed (HTTP '.$response->status().')', [
                    'reference' => $reference,
                    'body' => is_array($json) ? $json : mb_substr($response->body(), 0, 500),
                ]);

                $msg = is_array($json)
                    ? (string) ($json['responseDescription'] ?? $json['responseMessage'] ?? $json['message'] ?? 'RexPay initialization failed.')
                    : 'RexPay initialization failed.';

                return ['ok' => false, 'message' => $msg, 'raw' => $json];
            }

            $paymentUrl = $this->extractPaymentUrl(is_array($json) ? $json : []);
            if ($paymentUrl === '') {
                Log::error('RexPay init missing payment URL', ['reference' => $reference, 'body' => $json]);

                return [
                    'ok' => false,
                    'message' => 'RexPay did not return a checkout URL.',
                    'raw' => $json,
                ];
            }

            return [
                'ok' => true,
                'authorization_url' => $paymentUrl,
                'raw' => $json,
            ];
        } catch (\Throwable $e) {
            Log::error('RexPay init exception: '.$e->getMessage(), ['reference' => $reference]);

            return ['ok' => false, 'message' => 'Connection to RexPay payment gateway failed.'];
        }
    }

    /**
     * Verify a RexPay transaction server-to-server across CPS and PGS status endpoints.
     *
     * @return array{ok: bool, status?: string, amount?: float|null, working_url?: string, message?: string, raw?: mixed}
     */
    public function verify(string $reference): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'message' => 'RexPay credentials are not configured.'];
        }

        $pgsBase = $this->pgsBaseUrl();
        $cpsBase = $this->cpsBaseUrl();

        $endpoints = [
            ['method' => 'post', 'base' => $cpsBase, 'path' => '/api/cps/v1/getTransactionStatus', 'payload' => ['transactionReference' => $reference]],
            ['method' => 'post', 'base' => $cpsBase, 'path' => '/api/cps/v1/getTransactionStatus', 'payload' => ['reference' => $reference]],
            ['method' => 'post', 'base' => $pgsBase, 'path' => '/api/pgs/payment/v1/getTransactionStatus', 'payload' => ['transactionReference' => $reference]],
            ['method' => 'post', 'base' => $pgsBase, 'path' => '/api/pgs/payment/v1/getTransactionStatus', 'payload' => ['reference' => $reference]],
            ['method' => 'post', 'base' => $pgsBase, 'path' => '/api/pgs/payment/v2/getTransactionStatus', 'payload' => ['transactionReference' => $reference]],
            ['method' => 'post', 'base' => $pgsBase, 'path' => '/api/pgs/payment/v2/getTransactionStatus', 'payload' => ['reference' => $reference]],
            ['method' => 'get', 'base' => $pgsBase, 'path' => '/api/pgs/payment/v1/getPayments/?reference='.urlencode($reference), 'payload' => []],
        ];

        $lastPayload = null;
        $lastUrl = '';
        $debugAttempts = [];

        foreach ($endpoints as $endpoint) {
            $fullUrl = $endpoint['base'].$endpoint['path'];

            try {
                $http = Http::withBasicAuth($this->clientId(), $this->secretKey())
                    ->acceptJson()
                    ->asJson()
                    ->timeout(15);

                $response = $endpoint['method'] === 'post'
                    ? $http->post($fullUrl, $endpoint['payload'])
                    : $http->get($fullUrl);

                $json = $response->json();
                $debugAttempts[$endpoint['path']] = [
                    'http' => $response->status(),
                    'body' => is_array($json) ? $json : mb_substr($response->body(), 0, 250),
                ];

                if (! $response->successful() || ! is_array($json)) {
                    continue;
                }

                $respMsg = (string) ($json['responseMessage'] ?? '');
                if (str_contains($respMsg, 'No static resource')) {
                    continue;
                }

                if (str_contains($endpoint['path'], 'getPayments')) {
                    $list = $json['data']['content'] ?? ($json['data'] ?? null);
                    if (is_array($list)) {
                        $matched = collect($list)->first(function ($item) use ($reference): bool {
                            if (! is_array($item)) {
                                return false;
                            }

                            return (string) ($item['reference'] ?? $item['transactionReference'] ?? '') === $reference;
                        });

                        if (! is_array($matched)) {
                            continue;
                        }

                        $json = ['data' => $matched];
                    }
                }

                $lastPayload = $json;
                $lastUrl = $endpoint['path'];

                if ($this->isSuccessfulPayload($json)) {
                    Log::info('RexPay verify succeeded', [
                        'reference' => $reference,
                        'working_url' => $endpoint['path'],
                        'status' => $this->extractStatusLabel($json),
                        'amount' => $this->extractAmount($json),
                    ]);

                    return [
                        'ok' => true,
                        'status' => $this->extractStatusLabel($json),
                        'amount' => $this->extractAmount($json),
                        'working_url' => $endpoint['path'],
                        'message' => 'Payment verified via RexPay.',
                        'raw' => $json,
                    ];
                }
            } catch (\Throwable $e) {
                $debugAttempts[$endpoint['path']] = ['error' => $e->getMessage()];
                Log::warning("RexPay verify attempt failed on {$fullUrl}: {$e->getMessage()}");
            }
        }

        $statusLabel = is_array($lastPayload) ? $this->extractStatusLabel($lastPayload) : 'pending';
        $isTerminalFailed = is_array($lastPayload) && $this->isFailedPayload($lastPayload);
        $message = is_array($lastPayload)
            ? $this->extractReasonMessage($lastPayload, $isTerminalFailed ? 'RexPay declined or failed this transaction.' : 'Payment not yet confirmed by RexPay.')
            : 'Payment not yet confirmed by RexPay.';

        Log::info('RexPay verify did not confirm payment', [
            'reference' => $reference,
            'status' => $statusLabel,
            'terminal_failed' => $isTerminalFailed,
            'attempts' => $debugAttempts,
        ]);

        return [
            'ok' => false,
            'terminal_failed' => $isTerminalFailed,
            'status' => $statusLabel,
            'amount' => is_array($lastPayload) ? $this->extractAmount($lastPayload) : null,
            'working_url' => $lastUrl,
            'message' => $message,
            'raw' => $lastPayload,
        ];
    }

    /**
     * Atomically credit a pending RexPay transaction once server verification succeeds.
     *
     * @param  array<string, mixed>  $verifyResult
     * @return array{settled: bool, already_settled: bool, partial?: bool, credited?: int, message: string}
     */
    public function settleTransaction(Transaction $transaction, array $verifyResult): array
    {
        if (empty($verifyResult['ok'])) {
            return [
                'settled' => false,
                'already_settled' => false,
                'message' => (string) ($verifyResult['message'] ?? 'Payment verification failed.'),
            ];
        }

        return DB::transaction(function () use ($transaction, $verifyResult): array {
            $lockedTx = Transaction::query()->whereKey($transaction->id)->lockForUpdate()->first();
            if (! $lockedTx) {
                return [
                    'settled' => false,
                    'already_settled' => false,
                    'message' => 'Transaction record not found.',
                ];
            }

            if (strtolower((string) $lockedTx->status) === 'success') {
                return [
                    'settled' => false,
                    'already_settled' => true,
                    'credited' => (int) $lockedTx->tokens_purchased,
                    'message' => 'Payment already verified and credited.',
                ];
            }

            $verifiedAmount = $verifyResult['amount'] ?? null;
            if (is_numeric($verifiedAmount) && (float) $verifiedAmount > 0) {
                $paid = round((float) $verifiedAmount, 2);
                $expected = round((float) $lockedTx->amount, 2);

                if ($paid + 0.01 < $expected) {
                    $lockedTx->update([
                        'status' => 'partial',
                        'notes' => trim(($lockedTx->notes ? $lockedTx->notes.' | ' : '')."Partial RexPay payment: paid ₦{$paid} vs expected ₦{$expected}"),
                    ]);

                    return [
                        'settled' => false,
                        'already_settled' => false,
                        'partial' => true,
                        'message' => 'Partial RexPay payment detected (₦'.number_format($paid, 2).' received vs ₦'.number_format($expected, 2).' expected). Please contact support.',
                    ];
                }

                $creditAmount = (int) round($paid);
            } else {
                $creditAmount = (int) round((float) $lockedTx->amount);
            }

            $lockedTx->update([
                'status' => 'success',
                'tokens_purchased' => $creditAmount,
            ]);

            if ($lockedTx->client_id) {
                Client::query()->whereKey($lockedTx->client_id)->increment('token_balance', $creditAmount);
            }

            return [
                'settled' => true,
                'already_settled' => false,
                'credited' => $creditAmount,
                'message' => "Wallet credited with ₦{$creditAmount} via RexPay successfully.",
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $json
     */
    public function isSuccessfulPayload(array $json): bool
    {
        $successLabels = ['successful', 'success', 'payment successful', 'paid', 'approved', 'completed', 'done', 'transaction successful'];
        $successCodes = ['00', '0'];

        $statusCandidates = [
            $json['data']['status'] ?? null,
            $json['status'] ?? null,
            $json['data']['paymentStatus'] ?? null,
            $json['paymentStatus'] ?? null,
            $json['data']['paymentState'] ?? null,
            $json['paymentState'] ?? null,
            $json['data']['transactionStatus'] ?? null,
            $json['transactionStatus'] ?? null,
            $json['data']['responseDescription'] ?? null,
            $json['responseDescription'] ?? null,
        ];

        foreach ($statusCandidates as $candidate) {
            if (! is_scalar($candidate)) {
                continue;
            }
            $normalized = strtolower(trim((string) $candidate));
            if ($normalized !== '' && in_array($normalized, $successLabels, true)) {
                return true;
            }
        }

        $codeCandidates = [
            $json['responseCode'] ?? null,
            $json['data']['responseCode'] ?? null,
        ];

        foreach ($codeCandidates as $code) {
            if (! is_scalar($code)) {
                continue;
            }
            $normalized = trim((string) $code);
            if ($normalized !== '' && in_array($normalized, $successCodes, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    public function isFailedPayload(array $json): bool
    {
        // Note: Global Accelerex returns "Transaction not successful" (code 02) while a bank transfer
        // is still awaiting settlement, so only explicit irreversible states are treated as terminal.
        $failedLabels = [
            'declined',
            'cancelled',
            'canceled',
            'expired',
            'reversed',
        ];

        $statusCandidates = [
            $json['data']['status'] ?? null,
            $json['status'] ?? null,
            $json['data']['paymentStatus'] ?? null,
            $json['paymentStatus'] ?? null,
            $json['data']['transactionStatus'] ?? null,
            $json['transactionStatus'] ?? null,
            $json['data']['responseDescription'] ?? null,
            $json['responseDescription'] ?? null,
        ];

        foreach ($statusCandidates as $candidate) {
            if (! is_scalar($candidate)) {
                continue;
            }
            $normalized = strtolower(trim((string) $candidate));
            if ($normalized !== '' && in_array($normalized, $failedLabels, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    protected function extractReasonMessage(array $json, string $fallback): string
    {
        $candidates = [
            $json['data']['responseDescription'] ?? null,
            $json['responseDescription'] ?? null,
            $json['data']['responseMessage'] ?? null,
            $json['responseMessage'] ?? null,
            $json['data']['message'] ?? null,
            $json['message'] ?? null,
        ];

        foreach ($candidates as $val) {
            if (is_scalar($val) && trim((string) $val) !== '') {
                return trim((string) $val);
            }
        }

        return $fallback;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    protected function extractPaymentUrl(array $json): string
    {
        $candidates = [
            $json['data']['paymentUrl'] ?? null,
            $json['paymentUrl'] ?? null,
            $json['data']['authorizeUrl'] ?? null,
            $json['authorizeUrl'] ?? null,
            $json['data']['checkoutUrl'] ?? null,
            $json['checkoutUrl'] ?? null,
        ];

        foreach ($candidates as $url) {
            if (is_string($url) && trim($url) !== '') {
                return trim($url);
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $json
     */
    protected function extractStatusLabel(array $json): string
    {
        $candidates = [
            $json['data']['status'] ?? null,
            $json['status'] ?? null,
            $json['data']['responseDescription'] ?? null,
            $json['responseDescription'] ?? null,
            $json['data']['responseCode'] ?? null,
            $json['responseCode'] ?? null,
        ];

        foreach ($candidates as $val) {
            if (is_scalar($val) && trim((string) $val) !== '') {
                return trim((string) $val);
            }
        }

        return 'pending';
    }

    /**
     * @param  array<string, mixed>  $json
     */
    protected function extractAmount(array $json): ?float
    {
        $candidates = [
            $json['data']['amount'] ?? null,
            $json['amount'] ?? null,
            $json['data']['amountPaid'] ?? null,
            $json['amountPaid'] ?? null,
            $json['data']['settledAmount'] ?? null,
        ];

        foreach ($candidates as $val) {
            if (is_numeric($val)) {
                return round((float) $val, 2);
            }
        }

        return null;
    }

    /**
     * Probe RexPay checkout web host and Global Accelerex status API for admin health monitoring.
     *
     * @return array{
     *   ok: bool,
     *   overall: string,
     *   checked_at: string,
     *   checks: array{
     *     checkout: array{up: bool, http_status: int|null, latency_ms: int, message: string},
     *     api: array{up: bool, http_status: int|null, latency_ms: int, message: string}
     *   }
     * }
     */
    public function healthCheck(): array
    {
        $checkoutUrl = str_contains(strtolower($this->pgsBaseUrl()), 'sandbox')
            ? 'https://checkout-sandbox.myrexpay.ng'
            : 'https://checkout.myrexpay.ng';

        $checkoutStart = microtime(true);
        try {
            $res = Http::timeout(5)->get($checkoutUrl);
            $latency = (int) round((microtime(true) - $checkoutStart) * 1000);
            $up = $res->status() < 500;
            $checkoutCheck = [
                'up' => $up,
                'http_status' => $res->status(),
                'latency_ms' => $latency,
                'message' => $up ? "Reachable (HTTP {$res->status()}, {$latency}ms)" : "Server error (HTTP {$res->status()})",
            ];
        } catch (\Throwable $e) {
            $latency = (int) round((microtime(true) - $checkoutStart) * 1000);
            $checkoutCheck = [
                'up' => false,
                'http_status' => null,
                'latency_ms' => $latency,
                'message' => 'Unreachable: '.mb_substr($e->getMessage(), 0, 120),
            ];
        }

        $apiStart = microtime(true);
        try {
            $http = $this->isConfigured()
                ? Http::withBasicAuth($this->clientId(), $this->secretKey())
                : Http::withHeaders([]);

            $res = $http->acceptJson()
                ->asJson()
                ->timeout(5)
                ->post("{$this->cpsBaseUrl()}/api/cps/v1/getTransactionStatus", [
                    'transactionReference' => 'HEALTHCHECKPING',
                ]);
            $latency = (int) round((microtime(true) - $apiStart) * 1000);
            $up = $res->status() < 500;
            $apiCheck = [
                'up' => $up,
                'http_status' => $res->status(),
                'latency_ms' => $latency,
                'message' => $up ? "API responding (HTTP {$res->status()}, {$latency}ms)" : "API error (HTTP {$res->status()})",
            ];
        } catch (\Throwable $e) {
            $latency = (int) round((microtime(true) - $apiStart) * 1000);
            $apiCheck = [
                'up' => false,
                'http_status' => null,
                'latency_ms' => $latency,
                'message' => 'API unreachable: '.mb_substr($e->getMessage(), 0, 120),
            ];
        }

        $overall = match (true) {
            $checkoutCheck['up'] && $apiCheck['up'] => 'up',
            $checkoutCheck['up'] || $apiCheck['up'] => 'degraded',
            default => 'down',
        };

        return [
            'ok' => $overall === 'up',
            'overall' => $overall,
            'checked_at' => now()->format('Y-m-d H:i:s'),
            'checks' => [
                'checkout' => $checkoutCheck,
                'api' => $apiCheck,
            ],
        ];
    }
}
