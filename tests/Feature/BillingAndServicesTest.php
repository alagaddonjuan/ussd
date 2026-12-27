<?php

namespace Tests\Feature;

use App\Mail\LowBalanceAlertMail;
use App\Mail\MaintenanceReminderMail;
use App\Models\ApiKey;
use App\Models\Client;
use App\Models\PricingTier;
use App\Models\ScheduledSms;
use App\Models\ServicePrice;
use App\Models\SmsLog;
use App\Models\Transaction;
use App\Models\UssdMenu;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BillingAndServicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_paystack_webhook_validates_signature_and_is_idempotent(): void
    {
        config(['services.paystack.secret_key' => 'sk_test_secret_123']);

        $client = Client::create([
            'name' => 'Wallet Client',
            'email' => 'wallet@example.com',
            'password' => Hash::make('Password123!'),
            'token_balance' => 100,
            'status' => 'active',
        ]);

        Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => 'REF-TEST-001',
            'amount' => 5000,
            'tokens_purchased' => 5000,
            'status' => 'Pending',
            'gateway' => 'paystack',
        ]);

        $payload = json_encode([
            'event' => 'charge.success',
            'data' => [
                'reference' => 'REF-TEST-001',
                'amount' => 500000,
                'metadata' => ['client_id' => $client->id],
            ],
        ]);

        // Reject invalid signature
        $this->postJson('/billing/webhook', json_decode($payload, true), [
            'x-paystack-signature' => 'invalid',
        ])->assertStatus(401);

        $sig = hash_hmac('sha512', $payload, 'sk_test_secret_123');

        // First delivery credits 5000
        $this->call('POST', '/billing/webhook', [], [], [], [
            'HTTP_X_PAYSTACK_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();

        $client->refresh();
        $this->assertEquals(5100, $client->token_balance);

        // Second delivery must NOT double-credit
        $this->call('POST', '/billing/webhook', [], [], [], [
            'HTTP_X_PAYSTACK_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();

        $client->refresh();
        $this->assertEquals(5100, $client->token_balance);
    }

    public function test_sms_and_airtime_deduct_balance_and_prevent_idor(): void
    {
        $tier = PricingTier::create(['tier_name' => 'Standard']);
        ServicePrice::create(['pricing_tier_id' => $tier->id, 'service_name' => 'SMS', 'price' => 2.50]);

        $alice = Client::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => Hash::make('Password123!'),
            'token_balance' => 200,
            'status' => 'active',
            'pricing_tier_id' => $tier->id,
        ]);

        $bob = Client::create([
            'name' => 'Bob',
            'email' => 'bob@example.com',
            'password' => Hash::make('Password123!'),
            'token_balance' => 200,
            'status' => 'active',
        ]);

        $bobMenu = UssdMenu::create([
            'client_id' => $bob->id,
            'menu_name' => 'Bob Menu',
            'is_active' => false,
            'is_archived' => false,
        ]);

        $bobKey = ApiKey::create([
            'client_id' => $bob->id,
            'key_name' => 'Bob Key',
            'api_key' => 'live_bob_123',
        ]);

        // Alice sends 1-page SMS (cost 2.50) and 100 NGN airtime
        $this->actingAs($alice)->post('/services/sms', [
            'to' => '+2348099990000',
            'message' => 'Hello world',
        ])->assertSessionHas('status');

        $this->actingAs($alice)->post('/services/airtime', [
            'phone_number' => '+2348099990000',
            'amount' => 100,
            'network' => 'MTN',
        ])->assertSessionHas('status');

        $alice->refresh();
        $this->assertEquals(97.50, $alice->token_balance);

        // Alice cannot mutate Bob's menu or API key (IDOR blocked)
        $this->actingAs($alice)->get("/ussd-menus/{$bobMenu->id}")->assertStatus(403);
        $this->actingAs($alice)->delete("/api-keys/{$bobKey->id}")->assertStatus(403);
    }

    public function test_low_balance_email_alert_triggers_once_within_24h(): void
    {
        Mail::fake();
        $tier = PricingTier::create(['tier_name' => 'Standard']);
        ServicePrice::create(['pricing_tier_id' => $tier->id, 'service_name' => 'SMS', 'price' => 10.00]);

        $client = Client::create([
            'name' => 'Low Wallet Client',
            'email' => 'alerts@q4iltd.com',
            'password' => Hash::make('Password123!'),
            'token_balance' => 105.00,
            'low_balance_threshold' => 100.00,
            'status' => 'active',
            'pricing_tier_id' => $tier->id,
        ]);

        // Drops balance from 105 to 95 (<= 100 threshold) -> triggers alert email once
        $this->actingAs($client)->post('/services/sms', [
            'to' => '+2348099990001',
            'message' => 'Alert threshold trigger test',
        ])->assertSessionHas('status');

        Mail::assertSentTimes(LowBalanceAlertMail::class, 1);

        // Second SMS within 24h should NOT resend duplicate alert email
        $this->actingAs($client)->post('/services/sms', [
            'to' => '+2348099990001',
            'message' => 'Second SMS within 24h',
        ])->assertSessionHas('status');

        Mail::assertSentTimes(LowBalanceAlertMail::class, 1);
    }

    public function test_csv_bulk_sms_rest_api_receipt_kyc_upload_and_maintenance_reminder(): void
    {
        Mail::fake();
        Storage::fake('local');

        $tier = PricingTier::create(['tier_name' => 'Basic Plan']);
        ServicePrice::create(['pricing_tier_id' => $tier->id, 'service_name' => 'SMS', 'price' => 4.00]);

        $client = Client::create([
            'name' => 'Enterprise SMS Co',
            'email' => 'enterprise@q4iltd.com',
            'password' => Hash::make('Password123!'),
            'token_balance' => 500.00,
            'monthly_maintenance_fee' => 159500.00,
            'maintenance_enabled' => true,
            'status' => 'active',
            'pricing_tier_id' => $tier->id,
        ]);

        $other = Client::create([
            'name' => 'Other Co',
            'email' => 'other@q4iltd.com',
            'password' => Hash::make('Password123!'),
            'token_balance' => 100.00,
            'maintenance_enabled' => false,
            'status' => 'active',
        ]);

        ApiKey::create([
            'client_id' => $client->id,
            'key_name' => 'REST Key',
            'api_key' => 'q4_live_key_999',
        ]);

        // 1. Multi-recipient + CSV bulk SMS dispatch
        $csvFile = UploadedFile::fake()->createWithContent('numbers.csv', "phone_number\n+2348011111111\n+2348022222222\n");
        $this->actingAs($client)->post('/services/sms', [
            'to' => '+2348033333333',
            'recipients_csv' => $csvFile,
            'message' => 'Q4 Bulk SMS test',
        ])->assertSessionHas('status');

        $client->refresh();
        // 3 recipients * ₦4.00 = ₦12.00 deducted
        $this->assertEquals(488.00, $client->token_balance);

        // 2. REST API v1 SMS & Airtime with X-API-Key
        $this->postJson('/api/v1/sms/send', [
            'to' => '+2348044444444',
            'message' => 'OTP 1234',
        ], ['X-API-Key' => 'q4_live_key_999'])
            ->assertOk()
            ->assertJson(['ok' => true, 'sent' => 1]);

        $this->postJson('/api/v1/airtime/vend', [
            'phone_number' => '+2348044444444',
            'amount' => 100,
            'network' => 'MTN',
        ], ['X-API-Key' => 'q4_live_key_999'])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $client->refresh();
        $this->assertEquals(384.00, $client->token_balance);

        // 3. Transaction Receipt view + IDOR prevention
        $tx = Transaction::create([
            'client_id' => $client->id,
            'type' => 'debit',
            'reference' => 'MAINT-202611-TEST',
            'amount' => 159500.00,
            'tokens_purchased' => 0,
            'status' => 'success',
            'gateway' => 'maintenance_fee',
            'notes' => 'Monthly Maintenance',
        ]);
        $this->actingAs($client)->get("/billing/transactions/{$tx->id}/receipt")
            ->assertOk()
            ->assertSee('MAINT-202611-TEST')
            ->assertSee('159,500.00');
        $this->actingAs($other)->get("/billing/transactions/{$tx->id}/receipt")
            ->assertStatus(403);

        // 4. KYC Upload
        $kycPdf = UploadedFile::fake()->create('cac-cert.pdf', 120, 'application/pdf');
        $this->actingAs($client)->post('/settings/profile/kyc', [
            'kyc_document' => $kycPdf,
            'kyc_notes' => 'RC 123456',
        ])->assertSessionHas('status');

        $client->refresh();
        $this->assertNotNull($client->kyc_document_path);
        $this->assertSame('pending', $client->kyc_status);
        Storage::disk('local')->assertExists($client->kyc_document_path);

        // 5. 20th-of-month Maintenance Reminder command runs once per month
        $this->artisan('q4:remind-maintenance')->assertExitCode(0);
        Mail::assertSentTimes(MaintenanceReminderMail::class, 1);

        $this->artisan('q4:remind-maintenance')->assertExitCode(0);
        Mail::assertSentTimes(MaintenanceReminderMail::class, 1);
    }

    public function test_rexpay_checkout_initialization_status_polling_and_callback_verification(): void
    {
        config([
            'services.rexpay.base_url' => 'https://pgs.globalaccelerex.com',
            'services.rexpay.cps_base_url' => 'https://cps.globalaccelerex.com',
            'services.rexpay.client_id' => 'michaela_test',
            'services.rexpay.secret_key' => 'secret_test_key',
        ]);

        $client = Client::create([
            'name' => 'RexPay Client',
            'business_name' => 'RexPay Enterprise Ltd',
            'email' => 'rexpay@q4test.ng',
            'password' => Hash::make('Password123!'),
            'token_balance' => 100,
            'status' => 'active',
        ]);

        $this->actingAs($client)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertSee('RexPay')
            ->assertDontSee('Direct Q4 Payment Gateway Integration Pending');

        $verifyApproved = false;
        Http::fake(function ($request) use (&$verifyApproved) {
            if (str_contains($request->url(), '/api/pgs/payment/v2/createPayment')) {
                $this->assertTrue($request->hasHeader('Authorization'));
                $this->assertTrue(ctype_alnum((string) $request['reference']), 'RexPay reference must be strictly alphanumeric.');
                $this->assertTrue(ctype_alnum((string) $request['customerReference']), 'RexPay customerReference must be strictly alphanumeric.');
                $this->assertEquals(5000, $request['amount']);
                $this->assertSame('NGN', $request['currency']);
                $this->assertSame('rexpay@q4test.ng', $request['email']);

                return Http::response([
                    'reference' => $request['reference'],
                    'data' => [
                        'paymentUrl' => 'https://checkout.globalaccelerex.com/pay/session-xyz',
                    ],
                ], 200);
            }

            if (str_contains($request->url(), '/api/cps/v1/getTransactionStatus')) {
                if (! $verifyApproved) {
                    return Http::response([
                        'responseCode' => '09',
                        'responseDescription' => 'PENDING',
                    ], 200);
                }

                return Http::response([
                    'responseCode' => '00',
                    'responseDescription' => 'TRANSACTION SUCCESSFUL',
                    'amount' => '5000.00',
                ], 200);
            }

            return Http::response(['responseMessage' => 'No static resource'], 404);
        });

        // 1. Initialize RexPay checkout (JSON endpoint for new-tab + polling modal AND redirect fallback)
        $jsonInitRes = $this->actingAs($client)
            ->postJson(route('billing.rexpay'), ['amount' => 5000])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $genRef = (string) $jsonInitRes->json('reference');
        $this->assertStringStartsWith('RXPU', $genRef);
        $this->assertSame(16, strlen($genRef));

        $initRes = $this->actingAs($client)
            ->post(route('billing.rexpay'), ['amount' => 5000]);

        $initRes->assertRedirect('https://checkout.globalaccelerex.com/pay/session-xyz');
        $tx = Transaction::query()->where('client_id', $client->id)->where('gateway', 'rexpay')->orderByDesc('id')->first();
        $this->assertNotNull($tx);
        $this->assertSame('Pending', $tx->status);

        // 2. Spoofed redirect ?status=success must NEVER credit when RexPay API says PENDING
        $this->actingAs($client)
            ->get(route('billing.rexpay.callback', ['reference' => $tx->reference, 'status' => 'success']))
            ->assertRedirect(route('billing.index'))
            ->assertSessionHasErrors('billing');

        $this->assertEquals(100, $client->fresh()->token_balance);

        // 3. Once RexPay returns 00 SUCCESSFUL, status polling credits atomically
        $verifyApproved = true;
        $this->actingAs($client)
            ->getJson(route('billing.rexpay.status', ['reference' => $tx->reference]))
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'status' => 'success',
                'balance' => 5100.0,
            ]);

        $this->assertEquals(5100, $client->fresh()->token_balance);
        $this->assertSame('success', $tx->fresh()->status);

        // 4. Subsequent callback must NOT double-credit
        $this->actingAs($client)
            ->get(route('billing.rexpay.callback', ['reference' => $tx->reference]))
            ->assertRedirect(route('billing.index'))
            ->assertSessionHas('status');

        $this->assertEquals(5100, $client->fresh()->token_balance);
    }

    public function test_rexpay_multi_endpoint_fallback_and_partial_payment_guard(): void
    {
        config([
            'services.rexpay.base_url' => 'https://pgs.globalaccelerex.com',
            'services.rexpay.cps_base_url' => 'https://cps.globalaccelerex.com',
            'services.rexpay.client_id' => 'michaela_test',
            'services.rexpay.secret_key' => 'secret_test_key',
        ]);

        $client = Client::create([
            'name' => 'Fallback Client',
            'email' => 'fallback@q4test.ng',
            'password' => Hash::make('Password123!'),
            'token_balance' => 250,
            'status' => 'active',
        ]);

        $partialTx = Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => 'RXP-PARTIAL-01',
            'amount' => 5000,
            'tokens_purchased' => 5000,
            'status' => 'Pending',
            'gateway' => 'rexpay',
        ]);

        $fullTx = Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => 'RXP-FULL-02',
            'amount' => 5000,
            'tokens_purchased' => 5000,
            'status' => 'Pending',
            'gateway' => 'rexpay',
        ]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/api/cps/v1/getTransactionStatus')) {
                return Http::response(['message' => 'Not found'], 404);
            }
            if (str_contains($request->url(), '/api/pgs/payment/v1/getTransactionStatus')) {
                return Http::response(['responseMessage' => 'No static resource api/pgs/payment/v1'], 200);
            }
            if (str_contains($request->url(), '/api/pgs/payment/v2/getTransactionStatus')) {
                $ref = (string) ($request['transactionReference'] ?? $request['reference'] ?? '');

                return Http::response([
                    'data' => [
                        'status' => 'SUCCESS',
                        'amount' => $ref === 'RXP-PARTIAL-01' ? 2000 : 5000,
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        // Underpayment must NOT credit wallet
        $this->actingAs($client)
            ->get(route('billing.rexpay.callback', ['reference' => $partialTx->reference]))
            ->assertRedirect(route('billing.index'))
            ->assertSessionHasErrors('billing');

        $this->assertEquals(250, $client->fresh()->token_balance);
        $this->assertSame('partial', $partialTx->fresh()->status);

        // Full payment via PGS v2 fallback credits cleanly
        $this->actingAs($client)
            ->get(route('billing.rexpay.callback', ['reference' => $fullTx->reference]))
            ->assertRedirect(route('billing.index'))
            ->assertSessionHas('status');

        $this->assertEquals(5250, $client->fresh()->token_balance);
        $this->assertSame('success', $fullTx->fresh()->status);
    }

    public function test_rexpay_webhook_verifies_server_to_server_and_is_idempotent(): void
    {
        config([
            'services.rexpay.base_url' => 'https://pgs.globalaccelerex.com',
            'services.rexpay.cps_base_url' => 'https://cps.globalaccelerex.com',
            'services.rexpay.client_id' => 'michaela_test',
            'services.rexpay.secret_key' => 'secret_test_key',
        ]);

        $client = Client::create([
            'name' => 'Webhook RexPay',
            'email' => 'wh-rexpay@q4test.ng',
            'password' => Hash::make('Password123!'),
            'token_balance' => 300,
            'status' => 'active',
        ]);

        Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => 'RXP-WH-100',
            'amount' => 10000,
            'tokens_purchased' => 10000,
            'status' => 'Pending',
            'gateway' => 'rexpay',
        ]);

        $serverConfirmed = false;
        Http::fake(function ($request) use (&$serverConfirmed) {
            if (str_contains($request->url(), '/api/cps/v1/getTransactionStatus')) {
                return $serverConfirmed
                    ? Http::response(['responseCode' => '00', 'amount' => 10000], 200)
                    : Http::response(['responseCode' => '09', 'status' => 'PENDING'], 200);
            }

            return Http::response([], 404);
        });

        // Unverified webhook event while server says PENDING must NOT credit
        $this->postJson('/billing/webhook/rexpay', [
            'reference' => 'RXP-WH-100',
            'status' => 'SUCCESSFUL',
        ])->assertOk();

        $this->assertEquals(300, $client->fresh()->token_balance);

        // Verified webhook event credits once
        $serverConfirmed = true;
        $this->postJson('/billing/webhook/rexpay', [
            'transactionReference' => 'RXP-WH-100',
            'status' => 'SUCCESS',
        ])->assertOk();

        $this->assertEquals(10300, $client->fresh()->token_balance);
        $this->assertDatabaseHas('webhook_logs', [
            'provider' => 'rexpay',
            'endpoint' => '/billing/webhook/rexpay',
            'outcome' => 'charge.success',
        ]);

        // Duplicate webhook delivery must NOT double-credit
        $this->postJson('/billing/webhook/rexpay', [
            'reference' => 'RXP-WH-100',
        ])->assertOk();

        $this->assertEquals(10300, $client->fresh()->token_balance);

        // Shared-merchant webhook forwarding routes EVNT* & HOST* prefixes when configured
        config([
            'services.rexpay.events_webhook_url' => 'https://eventio.website/api/rexpay/webhook',
            'services.rexpay.hosting_webhook_url' => 'https://q4host.com/modules/gateways/callback/rexpay.php',
        ]);

        Http::fake([
            'https://eventio.website/*' => Http::response(['ok' => true], 200),
            'https://q4host.com/*' => Http::response(['ok' => true], 200),
        ]);

        $this->postJson('/billing/webhook/rexpay', [
            'reference' => 'EVNT20261205ABC',
            'status' => 'SUCCESSFUL',
        ])->assertOk();

        $this->postJson('/billing/webhook/rexpay', [
            'reference' => 'HOST20261205XYZ',
            'status' => 'SUCCESSFUL',
        ])->assertOk();

        Http::assertSent(fn ($req) => $req->url() === 'https://eventio.website/api/rexpay/webhook' && $req['reference'] === 'EVNT20261205ABC');
        Http::assertSent(fn ($req) => $req->url() === 'https://q4host.com/modules/gateways/callback/rexpay.php' && $req['reference'] === 'HOST20261205XYZ');
    }

    public function test_rexpay_transaction_not_successful_stays_pending_and_failed_row_can_reverify(): void
    {
        config([
            'services.rexpay.base_url' => 'https://pgs.globalaccelerex.com',
            'services.rexpay.cps_base_url' => 'https://cps.globalaccelerex.com',
            'services.rexpay.client_id' => 'michaela_test',
            'services.rexpay.secret_key' => 'secret_test_key',
        ]);

        $client = Client::create([
            'name' => 'Failed RexPay Client',
            'email' => 'fail-rexpay@q4test.ng',
            'password' => Hash::make('Password123!'),
            'token_balance' => 1000,
            'status' => 'active',
        ]);

        $pendingTx = Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => 'RXPU5A7A12E1F34C',
            'amount' => 500,
            'tokens_purchased' => 500,
            'status' => 'Pending',
            'gateway' => 'rexpay',
        ]);

        $failedTx = Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => 'RXPUFAILED000123',
            'amount' => 500,
            'tokens_purchased' => 500,
            'status' => 'failed',
            'gateway' => 'rexpay',
        ]);

        $settled = false;
        Http::fake(function () use (&$settled) {
            if (! $settled) {
                return Http::response([
                    'responseCode' => '02',
                    'responseDescription' => 'Transaction not successful',
                    'status' => 'Transaction not successful',
                ], 200);
            }

            return Http::response([
                'responseCode' => '00',
                'responseDescription' => 'TRANSACTION SUCCESSFUL',
                'amount' => 500,
            ], 200);
        });

        // 1. "Transaction not successful" during polling must NOT prematurely fail a pending transfer
        $this->actingAs($client)
            ->getJson(route('billing.rexpay.status', ['reference' => $pendingTx->reference]))
            ->assertOk()
            ->assertJson(['ok' => false, 'status' => 'pending']);

        $this->assertSame('Pending', $pendingTx->fresh()->status);

        // 2. Re-verify link is visible on both /billing and receipt page for failed RexPay rows
        $this->actingAs($client)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertSee('Re-verify');

        $this->actingAs($client)
            ->get(route('billing.receipt', $failedTx))
            ->assertOk()
            ->assertSee('Re-verify with RexPay');

        // 3. Once RexPay settles, re-verifying the previously failed row credits wallet cleanly
        $settled = true;
        $this->actingAs($client)
            ->get(route('billing.rexpay.callback', ['reference' => $failedTx->reference]))
            ->assertRedirect(route('billing.index'))
            ->assertSessionHas('status');

        $this->assertSame('success', $failedTx->fresh()->status);
        $this->assertEquals(1500, $client->fresh()->token_balance);
    }

    public function test_live_at_sms_dispatch_normalization_rejection_refund_and_delivery_report_webhook(): void
    {
        config([
            'services.africastalking.username' => 'q4test',
            'services.africastalking.api_key' => 'at_test_key_123',
            'services.africastalking.sender_id' => 'QFOURI',
            'services.africastalking.promo_sender_id' => 'QFOURIPROMO',
            'services.africastalking.base_url' => 'https://api.africastalking.com',
            'services.africastalking.dry_run' => false,
        ]);

        $tier = PricingTier::create(['tier_name' => 'SMS Pro']);
        ServicePrice::create(['pricing_tier_id' => $tier->id, 'service_name' => 'SMS', 'price' => 8.00]);

        $client = Client::create([
            'name' => 'SMS Live Co',
            'email' => 'smslive@q4iltd.com',
            'password' => Hash::make('Password123!'),
            'token_balance' => 100.00,
            'status' => 'active',
            'pricing_tier_id' => $tier->id,
        ]);

        ApiKey::create([
            'client_id' => $client->id,
            'key_name' => 'SMS Live Key',
            'api_key' => 'q4_sms_live_key',
        ]);

        $capturedRequests = [];
        $mode = 'tx_ok';

        Http::fake(function ($request) use (&$capturedRequests, &$mode) {
            $capturedRequests[] = $request->data();

            if ($mode === 'reject_402') {
                return Http::response([
                    'SMSMessageData' => [
                        'Message' => 'Sent to 0/1 Total Cost: 0',
                        'Recipients' => [
                            [
                                'statusCode' => 402,
                                'number' => '+2348034815618',
                                'status' => 'InvalidSenderId',
                                'cost' => '0',
                                'messageId' => 'None',
                            ],
                        ],
                    ],
                ], 201);
            }

            $msgId = $mode === 'promo_ok' ? 'ATXid_promo_2002' : 'ATXid_tx_1001';

            return Http::response([
                'SMSMessageData' => [
                    'Message' => 'Sent to 1/1 Total Cost: NGN 5.0000',
                    'Recipients' => [
                        [
                            'statusCode' => 101,
                            'number' => $request['to'],
                            'status' => 'Sent',
                            'cost' => 'NGN 5.0000',
                            'messageId' => $msgId,
                        ],
                    ],
                ],
            ], 201);
        });

        // 1. Web Transactional SMS to local Nigerian format 09157362494 -> normalized +2349157362494 with QFOURI
        $this->actingAs($client)->post('/services/sms', [
            'sms_type' => 'transactional',
            'to' => '09157362494',
            'message' => 'Your Q4I OTP code is 841920.',
        ])->assertSessionHas('status');

        $this->assertEquals(92.00, $client->fresh()->token_balance);
        $this->assertSame('QFOURI', $capturedRequests[0]['from']);
        $this->assertSame('+2349157362494', $capturedRequests[0]['to']);

        $txLog = SmsLog::query()->where('message_id', 'ATXid_tx_1001')->firstOrFail();
        $this->assertSame('Sent', $txLog->status);
        $this->assertSame('transactional', $txLog->sms_type);
        $this->assertEquals(5.00, $txLog->upstream_cost);

        // 2. Delivery Reports webhook transitions Sent -> Success + logs carrier & webhook
        $this->post('/sms/delivery-reports', [
            'id' => 'ATXid_tx_1001',
            'status' => 'Success',
            'phoneNumber' => '+2349157362494',
            'networkCode' => '62130',
        ])->assertOk();

        $txLog->refresh();
        $this->assertSame('Success', $txLog->status);
        $this->assertSame('MTN Nigeria', $txLog->network_code);
        $this->assertNotNull($txLog->delivered_at);
        $this->assertDatabaseHas('webhook_logs', [
            'provider' => 'sms_gateway',
            'outcome' => 'Success',
        ]);

        // 3. API Promotional SMS -> QFOURIPROMO default promotional sender
        $mode = 'promo_ok';
        $this->postJson('/api/v1/sms/send', [
            'to' => '2348034815618',
            'sms_type' => 'promotional',
            'message' => 'Q4I Social Commerce is live!',
        ], ['X-API-Key' => 'q4_sms_live_key'])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'sender_id' => 'QFOURIPROMO',
                'sms_type' => 'promotional',
                'sent' => 1,
            ]);

        $this->assertEquals(84.00, $client->fresh()->token_balance);
        $this->assertSame('QFOURIPROMO', $capturedRequests[1]['from']);
        $this->assertSame('+2348034815618', $capturedRequests[1]['to']);

        // 4. AT HTTP 201 with statusCode 402 InvalidSenderId refunds wallet cleanly and records failure reason
        $mode = 'reject_402';
        $this->postJson('/api/v1/sms/send', [
            'to' => '08034815618',
            'sender_id' => 'BAD_SENDER',
            'message' => 'Should be rejected and refunded',
        ], ['X-API-Key' => 'q4_sms_live_key'])
            ->assertStatus(502)
            ->assertJson([
                'ok' => false,
                'sent' => 0,
                'failed' => 1,
            ]);

        $this->assertEquals(84.00, $client->fresh()->token_balance);
        $this->assertDatabaseHas('sms_logs', [
            'client_id' => $client->id,
            'sender_id' => 'BAD_SENDER',
            'status' => 'InvalidSenderId',
            'cost' => 0,
        ]);
    }

    public function test_scheduled_sms_reservation_cron_dispatch_idempotency_cancellation_and_api_scheduling(): void
    {
        config([
            'services.africastalking.username' => 'q4test',
            'services.africastalking.api_key' => 'at_test_key_123',
            'services.africastalking.sender_id' => 'QFOURI',
            'services.africastalking.promo_sender_id' => 'QFOURIPROMO',
            'services.africastalking.base_url' => 'https://api.africastalking.com',
            'services.africastalking.dry_run' => false,
        ]);

        $tier = PricingTier::create(['tier_name' => 'Scheduled Tier']);
        ServicePrice::create(['pricing_tier_id' => $tier->id, 'service_name' => 'SMS', 'price' => 8.00]);

        $client = Client::create([
            'name' => 'Timer Co',
            'email' => 'timer@q4iltd.com',
            'password' => Hash::make('Password123!'),
            'token_balance' => 100.00,
            'status' => 'active',
            'pricing_tier_id' => $tier->id,
        ]);

        $other = Client::create([
            'name' => 'Other Co 2',
            'email' => 'other2@q4iltd.com',
            'password' => Hash::make('Password123!'),
            'token_balance' => 100.00,
            'status' => 'active',
        ]);

        ApiKey::create([
            'client_id' => $client->id,
            'key_name' => 'Scheduled API Key',
            'api_key' => 'q4_sched_key_123',
        ]);

        $dispatchedCount = 0;
        Http::fake(function ($request) use (&$dispatchedCount) {
            $dispatchedCount++;

            return Http::response([
                'SMSMessageData' => [
                    'Message' => 'Sent to 1/1 Total Cost: NGN 5.0000',
                    'Recipients' => [
                        [
                            'statusCode' => 101,
                            'number' => $request['to'],
                            'status' => 'Sent',
                            'cost' => 'NGN 5.0000',
                            'messageId' => 'ATXid_sched_'.$dispatchedCount,
                        ],
                    ],
                ],
            ], 201);
        });

        // 1. Reject past schedule time (>2 min ago)
        $pastLagos = now()->setTimezone('Africa/Lagos')->subHours(2)->format('Y-m-d\TH:i');
        $this->actingAs($client)->post('/services/sms', [
            'send_mode' => 'scheduled',
            'scheduled_at' => $pastLagos,
            'timezone' => 'Africa/Lagos',
            'to' => '08012345678',
            'message' => 'Past test',
        ])->assertSessionHasErrors('scheduled_at');

        // 2. Schedule 2 promotional recipients in Africa/Lagos (+1h ahead) -> reserves ₦16.00 upfront
        $futureLagos = now()->setTimezone('Africa/Lagos')->addHour()->format('Y-m-d\TH:i');
        $this->actingAs($client)->post('/services/sms', [
            'send_mode' => 'scheduled',
            'scheduled_at' => $futureLagos,
            'timezone' => 'Africa/Lagos',
            'sms_type' => 'promotional',
            'to' => '08012345678, +2349157362494',
            'message' => 'Scheduled Q4 Promo Campaign',
        ])->assertSessionHas('status');

        $this->assertEquals(84.00, $client->fresh()->token_balance);
        $this->assertSame(0, $dispatchedCount);

        $webJob = ScheduledSms::query()->where('client_id', $client->id)->firstOrFail();
        $this->assertSame('Scheduled', $webJob->status);
        $this->assertSame('QFOURIPROMO', $webJob->sender_id);
        $this->assertSame(2, $webJob->recipient_count);

        // Cron before due time must not dispatch anything
        $this->artisan('q4:dispatch-scheduled-sms')->assertExitCode(0);
        $this->assertSame(0, $dispatchedCount);

        // 3. IDOR guard on cancel + proper owner cancel & full wallet refund
        $this->actingAs($other)->delete("/services/sms/scheduled/{$webJob->id}")->assertStatus(403);
        $this->actingAs($client)->delete("/services/sms/scheduled/{$webJob->id}")
            ->assertSessionHas('status');

        $this->assertSame('Cancelled', $webJob->fresh()->status);
        $this->assertEquals(100.00, $client->fresh()->token_balance);

        // 4. Schedule via REST API (/api/v1/sms/send -> HTTP 202)
        $apiRes = $this->postJson('/api/v1/sms/send', [
            'to' => '08034815618',
            'sms_type' => 'transactional',
            'message' => 'Scheduled API alert',
            'scheduled_at' => now()->setTimezone('Africa/Lagos')->addMinutes(30)->format('Y-m-d H:i:s'),
            'timezone' => 'Africa/Lagos',
        ], ['X-API-Key' => 'q4_sched_key_123'])
            ->assertStatus(202)
            ->assertJson([
                'ok' => true,
                'scheduled' => true,
                'sender_id' => 'QFOURI',
                'reserved_cost' => 8.0,
            ]);

        $apiJobId = $apiRes->json('scheduled_sms_id');
        $this->assertEquals(92.00, $client->fresh()->token_balance);

        // Move job due & run scheduler twice -> sends exactly once cleanly
        ScheduledSms::query()->whereKey($apiJobId)->update(['scheduled_at' => now()->subMinute()]);

        $this->artisan('q4:dispatch-scheduled-sms')->assertExitCode(0);
        $this->artisan('q4:dispatch-scheduled-sms')->assertExitCode(0);

        $this->assertSame(1, $dispatchedCount);
        $this->assertSame('Sent', ScheduledSms::find($apiJobId)->status);
        $this->assertDatabaseHas('sms_logs', [
            'scheduled_sms_id' => $apiJobId,
            'phone_number' => '+2348034815618',
            'sender_id' => 'QFOURI',
            'status' => 'Sent',
        ]);
    }

    public function test_admin_pays_wholesale_sms_rate_while_customers_pay_ten_percent_markup(): void
    {
        config()->set('services.sms.base_cost', 5.80);
        config()->set('services.sms.markup_percent', 10.0);
        config()->set('services.africastalking.dry_run', false);
        config()->set('services.africastalking.username', 'q4iltd');
        config()->set('services.africastalking.api_key', 'live_test_key_580');
        config()->set('services.africastalking.sender_id', 'QFOURI');
        config()->set('services.africastalking.promo_sender_id', 'QFOURIPROMO');

        $tier = PricingTier::create(['tier_name' => 'Basic Plan']);
        ServicePrice::create(['pricing_tier_id' => $tier->id, 'service_name' => 'SMS', 'price' => 6.38]);

        $customer = Client::create([
            'name' => 'Customer Acct',
            'email' => 'customer-580@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
            'token_balance' => 100.00,
            'pricing_tier_id' => null, // verifies fallback = 5.80 + 10% = 6.38 even without tier
        ]);

        $admin = Client::create([
            'name' => 'Admin Direct Acct',
            'email' => 'admin-580@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
            'token_balance' => 100.00,
            'pricing_tier_id' => $tier->id, // even on a customer tier, admin pays wholesale 5.80
        ]);

        $seq = 0;
        Http::fake(function ($request) use (&$seq) {
            $seq++;

            return Http::response([
                'SMSMessageData' => [
                    'Message' => 'Sent to 1/1 Total Cost: NGN 5.8000',
                    'Recipients' => [
                        [
                            'statusCode' => 101,
                            'number' => $request['to'],
                            'status' => 'Sent',
                            'cost' => 'NGN 5.8000',
                            'messageId' => 'ATXid_rate_'.$seq,
                        ],
                    ],
                ],
            ], 201);
        });

        // Customer sees ₦6.38 and never sees internal AT copy on /services
        $this->actingAs($customer)
            ->get('/services')
            ->assertOk()
            ->assertSee('6.38')
            ->assertDontSee("Africa's Talking");

        // Customer transactional + promotional each charged ₦6.38 (total ₦12.76)
        $this->actingAs($customer)->post('/services/sms', [
            'sms_type' => 'transactional',
            'to' => '07034616262',
            'message' => 'Customer Tx message',
        ])->assertSessionHas('status');

        $this->actingAs($customer)->post('/services/sms', [
            'sms_type' => 'promotional',
            'to' => '08034815618',
            'message' => 'Customer Promo message',
        ])->assertSessionHas('status');

        $this->assertEquals(87.24, round((float) $customer->fresh()->token_balance, 2));
        $this->assertDatabaseHas('sms_logs', [
            'client_id' => $customer->id,
            'sender_id' => 'QFOURI',
            'sms_type' => 'transactional',
            'cost' => 6.38,
        ]);
        $this->assertDatabaseHas('sms_logs', [
            'client_id' => $customer->id,
            'sender_id' => 'QFOURIPROMO',
            'sms_type' => 'promotional',
            'cost' => 6.38,
        ]);

        // Admin sending via /services AND via Admin Direct endpoint pays ₦5.80 (0% markup)
        $this->actingAs($admin)
            ->get('/services')
            ->assertOk()
            ->assertSee('5.80')
            ->assertSee('Admin Base Rate');

        $this->actingAs($admin)->post('/services/sms', [
            'sms_type' => 'transactional',
            'to' => '07034616262',
            'message' => 'Admin Tx via /services',
        ])->assertSessionHas('status');

        $this->actingAs($admin)->post('/admin/sms/direct', [
            'sms_type' => 'promotional',
            'to' => '08034815618',
            'message' => 'Admin Promo via /admin',
        ])->assertSessionHas('status');

        $this->assertEquals(88.40, round((float) $admin->fresh()->token_balance, 2));
        $this->assertDatabaseHas('sms_logs', [
            'client_id' => $admin->id,
            'sender_id' => 'QFOURI',
            'cost' => 5.80,
            'upstream_cost' => 5.80,
        ]);
        $this->assertDatabaseHas('sms_logs', [
            'client_id' => $admin->id,
            'sender_id' => 'QFOURIPROMO',
            'cost' => 5.80,
            'upstream_cost' => 5.80,
        ]);
    }

    public function test_dlr_rejection_webhook_updates_sms_and_surfaces_feedback_on_services_and_admin_logs(): void
    {
        config()->set('services.africastalking.dry_run', false);
        config()->set('services.africastalking.username', 'q4iltd');
        config()->set('services.africastalking.api_key', 'live_test_key_dlr');
        config()->set('services.africastalking.sender_id', 'QFOURI');

        $admin = Client::create([
            'name' => 'Q4 Admin',
            'email' => 'admin-dlr@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
            'token_balance' => 100.00,
        ]);

        Http::fake([
            'https://api.africastalking.com/version1/messaging' => Http::response([
                'SMSMessageData' => [
                    'Message' => 'Sent to 1/1 Total Cost: NGN 5.8000',
                    'Recipients' => [
                        [
                            'statusCode' => 101,
                            'number' => '+2347034616262',
                            'status' => 'Sent',
                            'cost' => 'NGN 5.8000',
                            'messageId' => 'ATXid_rej_703',
                        ],
                    ],
                ],
            ], 201),
        ]);

        $this->actingAs($admin)->post('/admin/sms/direct', [
            'sms_type' => 'transactional',
            'to' => '+2347034616262',
            'message' => 'Dear Michael, Kindly download the Auth or Google Auth to receive further codes.',
        ])->assertSessionHas('status');

        // Async DLR webhook arrives with Rejected status and empty failureReason
        $this->post('/sms/delivery-reports', [
            'id' => 'ATXid_rej_703',
            'phoneNumber' => '+2347034616262',
            'networkCode' => '62130',
            'status' => 'Rejected',
            'failureReason' => '',
            'retryCount' => '0',
            'cost' => 'NGN 5.8000',
        ])->assertOk();

        $sms = SmsLog::query()->where('message_id', 'ATXid_rej_703')->firstOrFail();
        $this->assertSame('Rejected', $sms->status);
        $this->assertSame('MTN Nigeria', $sms->network_code);
        $this->assertEquals(5.80, $sms->upstream_cost);
        $this->assertStringContainsString('Carrier DLR Rejected', (string) $sms->failure_reason);

        $this->assertDatabaseHas('webhook_logs', [
            'provider' => 'sms_gateway',
            'outcome' => 'Rejected',
        ]);

        // /services surfaces the rejection alert while staying white-labeled (no "Africa's Talking")
        $this->actingAs($admin)
            ->get('/services')
            ->assertOk()
            ->assertSee('+2347034616262')
            ->assertSee('Carrier DLR Rejected')
            ->assertDontSee("Africa's Talking");

        // Admin Logs displays DLR report count & 24h SMS Rejected badge
        $this->actingAs($admin)
            ->get('/admin/logs?tab=sms')
            ->assertOk()
            ->assertSee('DLR Reports: 1')
            ->assertSee('24h SMS Rejected/Failed: 1')
            ->assertSee('Carrier DLR Rejected');
    }
}
