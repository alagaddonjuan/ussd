<?php

namespace Tests\Feature;

use App\Mail\GatewayAlertMail;
use App\Mail\MonthlyReportMail;
use App\Mail\TeamInviteMail;
use App\Models\AirtimeLog;
use App\Models\ApiKey;
use App\Models\ApiRequestLog;
use App\Models\Client;
use App\Models\PasskeyCredential;
use App\Models\PricingTier;
use App\Models\Role;
use App\Models\ServicePrice;
use App\Models\SmsLog;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\Transaction;
use App\Models\UssdLog;
use App\Models\UssdMenu;
use App\Models\WebhookLog;
use App\Services\AfricasTalkingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class PlatformEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_passkey_webauthn_registration_and_passwordless_login_flow(): void
    {
        $client = Client::create([
            'name' => 'Alice Passkey',
            'business_name' => 'Passkey Telecom Ltd',
            'email' => 'alice@passkeytest.ng',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'token_balance' => 15000,
            'ussd_code' => '*384*77#',
        ]);

        // 1. Begin registration while authenticated
        $regOptRes = $this->actingAs($client)
            ->postJson(route('settings.passkeys.options'))
            ->assertOk()
            ->assertJson(['ok' => true]);

        $regOptions = $regOptRes->json('options');
        $rpId = (string) $regOptions['rp']['id'];
        $challenge = (string) $regOptions['challenge'];
        $origin = 'http://localhost';

        // Generate real asymmetric keypair (prefer P-256 ES256; also supports RSA RS256)
        [$privateKey, $coseMap, $expectedAlg] = $this->generateWebAuthnKeyMaterial();
        $credentialIdRaw = random_bytes(32);
        $credentialIdB64 = $this->b64u($credentialIdRaw);

        $coseBytes = $this->cborEncode($coseMap);
        $rpHash = hash('sha256', $rpId, true);
        $authDataReg = $rpHash
            .chr(0x41) // UP + AT flags
            .pack('N', 1) // signCount = 1
            .str_repeat("\x00", 16) // AAGUID
            .pack('n', strlen($credentialIdRaw))
            .$credentialIdRaw
            .$coseBytes;

        $attestationBytes = $this->cborEncode([
            'fmt' => 'none',
            'attStmt' => [],
            'authData' => $authDataReg,
        ]);

        $clientDataCreate = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $challenge,
            'origin' => $origin,
        ], JSON_THROW_ON_ERROR);

        $storeRes = $this->actingAs($client)
            ->postJson(route('settings.passkeys.store'), [
                'id' => $credentialIdB64,
                'rawId' => $credentialIdB64,
                'device_name' => 'Office MacBook',
                'transports' => ['internal'],
                'response' => [
                    'clientDataJSON' => $this->b64u($clientDataCreate),
                    'attestationObject' => $this->b64u($attestationBytes),
                ],
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'passkey' => ['device_name' => 'Office MacBook'],
            ]);

        $passkeyId = (int) $storeRes->json('passkey.id');
        $this->assertDatabaseHas('passkey_credentials', [
            'id' => $passkeyId,
            'client_id' => $client->id,
            'credential_id' => $credentialIdB64,
            'cose_alg' => $expectedAlg,
            'sign_count' => 1,
            'device_name' => 'Office MacBook',
        ]);

        // Duplicate credential registration must be rejected
        $this->actingAs($client)->postJson(route('settings.passkeys.options'))->assertOk();
        $dupChallenge = (string) session('passkey_reg_challenge.challenge');
        $dupClientData = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $dupChallenge,
            'origin' => $origin,
        ], JSON_THROW_ON_ERROR);

        $this->actingAs($client)
            ->postJson(route('settings.passkeys.store'), [
                'id' => $credentialIdB64,
                'rawId' => $credentialIdB64,
                'response' => [
                    'clientDataJSON' => $this->b64u($dupClientData),
                    'attestationObject' => $this->b64u($attestationBytes),
                ],
            ])
            ->assertStatus(422)
            ->assertJson(['ok' => false]);

        // 2. Logout and sign in passwordlessly with Passkey assertion
        $this->actingAs($client)->post('/logout')->assertRedirect();
        $this->assertGuest();

        $loginOptRes = $this->postJson(route('passkey.login.options'), ['email' => $client->email])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $loginOpts = $loginOptRes->json('options');
        $this->assertSame($credentialIdB64, $loginOpts['allowCredentials'][0]['id']);

        $assertionClientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => (string) $loginOpts['challenge'],
            'origin' => $origin,
        ], JSON_THROW_ON_ERROR);
        $assertionAuthData = $rpHash.chr(0x01).pack('N', 2);
        $signedPayload = $assertionAuthData.hash('sha256', $assertionClientData, true);

        $signature = '';
        $signedOk = openssl_sign($signedPayload, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        $this->assertTrue($signedOk);

        $this->postJson(route('passkey.login.verify'), [
            'id' => $credentialIdB64,
            'rawId' => $credentialIdB64,
            'response' => [
                'clientDataJSON' => $this->b64u($assertionClientData),
                'authenticatorData' => $this->b64u($assertionAuthData),
                'signature' => $this->b64u($signature),
            ],
        ])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertAuthenticatedAs($client);
        $this->assertDatabaseHas('passkey_credentials', [
            'id' => $passkeyId,
            'sign_count' => 2,
        ]);

        // Suspended client cannot sign in with passkey
        $client->update(['status' => 'suspended']);
        $this->post('/logout')->assertRedirect();
        $suspOptRes = $this->postJson(route('passkey.login.options'))->assertOk();
        $suspClientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => (string) $suspOptRes->json('options.challenge'),
            'origin' => $origin,
        ], JSON_THROW_ON_ERROR);
        $suspAuthData = $rpHash.chr(0x01).pack('N', 3);
        $suspSig = '';
        openssl_sign($suspAuthData.hash('sha256', $suspClientData, true), $suspSig, $privateKey, OPENSSL_ALGO_SHA256);

        $this->postJson(route('passkey.login.verify'), [
            'id' => $credentialIdB64,
            'rawId' => $credentialIdB64,
            'response' => [
                'clientDataJSON' => $this->b64u($suspClientData),
                'authenticatorData' => $this->b64u($suspAuthData),
                'signature' => $this->b64u($suspSig),
            ],
        ])
            ->assertStatus(422)
            ->assertJson(['ok' => false]);
        $this->assertGuest();
        $client->update(['status' => 'active']);

        // 3. Anti-replay: stale sign_count (<= 2) must fail
        $replayOptRes = $this->postJson(route('passkey.login.options'))->assertOk();
        $replayClientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => (string) $replayOptRes->json('options.challenge'),
            'origin' => $origin,
        ], JSON_THROW_ON_ERROR);
        $replayAuthData = $rpHash.chr(0x01).pack('N', 2);
        $replaySig = '';
        openssl_sign($replayAuthData.hash('sha256', $replayClientData, true), $replaySig, $privateKey, OPENSSL_ALGO_SHA256);

        $this->postJson(route('passkey.login.verify'), [
            'id' => $credentialIdB64,
            'rawId' => $credentialIdB64,
            'response' => [
                'clientDataJSON' => $this->b64u($replayClientData),
                'authenticatorData' => $this->b64u($replayAuthData),
                'signature' => $this->b64u($replaySig),
            ],
        ])
            ->assertStatus(422)
            ->assertJson(['ok' => false]);
        $this->assertGuest();

        // 4. IDOR delete protection: another user cannot delete Alice's passkey
        $otherClient = Client::create([
            'name' => 'Bob',
            'email' => 'bob@passkeytest.ng',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
        ]);

        $this->actingAs($otherClient)
            ->delete(route('settings.passkeys.destroy', $passkeyId))
            ->assertForbidden();

        $this->actingAs($client)
            ->delete(route('settings.passkeys.destroy', $passkeyId))
            ->assertRedirect();

        $this->assertNull(PasskeyCredential::query()->find($passkeyId));
    }

    public function test_monthly_report_email_command_and_admin_dispatch_include_xlsx_without_at_leakage(): void
    {
        Mail::fake();

        $tier = PricingTier::create(['tier_name' => 'Basic']);
        $admin = Client::create([
            'name' => 'Q4 Admin',
            'email' => 'admin@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        $client = Client::create([
            'name' => 'Modern Lottery',
            'business_name' => 'Modern Lottery Ltd',
            'email' => 'finance@modernlottery.test',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'token_balance' => 105161,
            'ussd_code' => '*347*102#',
            'pricing_tier_id' => $tier->id,
        ]);

        $month = now()->format('Y-m');
        $midMonth = now()->startOfMonth()->addDays(2)->setTime(14, 30);

        Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => 'TOPUP-NOV-800K',
            'amount' => 800000,
            'tokens_purchased' => 800000,
            'status' => 'Success',
            'gateway' => 'bank_transfer',
            'created_at' => $midMonth,
        ]);

        UssdLog::create([
            'client_id' => $client->id,
            'session_id' => 'ATUid_mail_test_001',
            'phone_number' => '+2348011122233',
            'service_code' => '*347*102#',
            'network_name' => 'MTN Nigeria',
            'hops' => 3,
            'duration_ms' => 14000,
            'status' => 'Success',
            'cost' => 30.00,
            'client_price' => 30.00,
            'upstream_cost' => 7.50,
            'final_user_string' => '1*2*5',
            'created_at' => $midMonth,
        ]);

        // Admin one-click email dispatch
        $this->actingAs($admin)
            ->post(route('admin.reports.monthly.email'), [
                'client_id' => $client->id,
                'month' => $month,
            ])
            ->assertRedirect();

        Mail::assertSent(MonthlyReportMail::class, function (MonthlyReportMail $mail) use ($client): bool {
            $html = $mail->render();

            return $mail->hasTo($client->email)
                && str_ends_with($mail->attachmentFilename, '.xlsx')
                && str_contains($html, '800,000.00')
                && ! str_contains($html, "Africa's Talking")
                && ! str_contains($html, 'Upstream Cost');
        });

        // Scheduled artisan command with --email flag persists .xlsx + mails attachment
        Mail::fake();
        $this->artisan('q4:generate-monthly-reports', [
            '--month' => $month,
            '--email' => true,
        ])->assertExitCode(0);

        Mail::assertSent(MonthlyReportMail::class, function (MonthlyReportMail $mail) use ($client): bool {
            return $mail->hasTo($client->email)
                && count($mail->attachments()) === 1
                && is_file($mail->xlsxPath);
        });
    }

    public function test_unified_wallet_ledger_and_csv_export_and_ussd_funnel_analytics(): void
    {
        $client = Client::create([
            'name' => 'Funnel & Ledger Client',
            'email' => 'ledger@q4test.ng',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'token_balance' => 408873,
            'ussd_code' => '*347*102#',
        ]);

        $now = now()->startOfMonth()->addDay()->setTime(11, 0);

        Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => 'CREDIT-800K',
            'amount' => 800000,
            'tokens_purchased' => 800000,
            'status' => 'Success',
            'gateway' => 'paystack',
            'created_at' => $now,
        ]);

        Transaction::create([
            'client_id' => $client->id,
            'type' => 'debit',
            'reference' => 'MAINT-NOV',
            'amount' => 159500,
            'tokens_purchased' => 0,
            'status' => 'Success',
            'gateway' => 'maintenance_fee',
            'notes' => 'Monthly channel maintenance fee',
            'created_at' => $now->copy()->addHour(),
        ]);

        SmsLog::create([
            'client_id' => $client->id,
            'sender_id' => 'Q4ALERT',
            'phone_number' => '+2348099988877',
            'message' => 'Test SMS ledger line',
            'cost' => 4.50,
            'status' => 'Sent',
            'created_at' => $now->copy()->addHours(2),
        ]);

        AirtimeLog::create([
            'client_id' => $client->id,
            'phone_number' => '+2348099988877',
            'network' => 'MTN',
            'amount' => 100.00,
            'status' => 'Sent',
            'created_at' => $now->copy()->addHours(3),
        ]);

        UssdLog::create([
            'client_id' => $client->id,
            'session_id' => 'ATUid_funnel_1',
            'phone_number' => '+2348010000001',
            'service_code' => '*347*102#',
            'network_name' => 'MTN Nigeria',
            'hops' => 1,
            'duration_ms' => 1200,
            'status' => 'Incomplete',
            'cost' => 30.00,
            'client_price' => 30.00,
            'final_user_string' => '1',
            'created_at' => $now->copy()->addHours(4),
        ]);

        UssdLog::create([
            'client_id' => $client->id,
            'session_id' => 'ATUid_funnel_2',
            'phone_number' => '+2348010000002',
            'service_code' => '*347*102#',
            'network_name' => 'GLO Nigeria',
            'hops' => 4,
            'duration_ms' => 19000,
            'status' => 'Success',
            'cost' => 48.00,
            'client_price' => 48.00,
            'final_user_string' => '1*2*3*1',
            'created_at' => $now->copy()->addHours(5),
        ]);

        $this->actingAs($client)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertSee('Unified Wallet Ledger')
            ->assertSee('800,000.00')
            ->assertSee('159,500.00')
            ->assertSee('USSD Traffic');

        $csvRes = $this->actingAs($client)
            ->get(route('billing.ledger.export'))
            ->assertOk();

        $csvContent = $csvRes->streamedContent();
        $this->assertStringContainsString('Date,Category,Direction,Reference,Description,"Amount (NGN)"', $csvContent);
        $this->assertStringContainsString('Wallet Top-Up', $csvContent);
        $this->assertStringContainsString('Maintenance Fee', $csvContent);
        $this->assertStringContainsString('USSD Traffic', $csvContent);
        $this->assertStringContainsString('78.00', $csvContent);
        $this->assertStringContainsString('SMS Dispatch', $csvContent);
        $this->assertStringContainsString('Airtime Vend', $csvContent);

        $this->actingAs($client)
            ->get(route('reports.monthly', ['month' => now()->format('Y-m')]))
            ->assertOk()
            ->assertSee('USSD Session Depth Funnel')
            ->assertSee('1 Hop (Entry)')
            ->assertSee('4+ Hops')
            ->assertSee('Top USSD Menu Paths &amp; Drop-Off Rates', false)
            ->assertSee('1*2*3*1')
            ->assertDontSee("Africa's Talking");
    }

    public function test_health_check_alerts_on_low_at_balance_and_upstream_errors(): void
    {
        Mail::fake();
        Cache::flush();
        config(['services.alerts.admin_email' => 'ops@q4test.ng']);

        $this->mock(AfricasTalkingService::class, function ($mock): void {
            $mock->shouldReceive('getApplicationBalance')
                ->once()
                ->andReturn([
                    'ok' => true,
                    'configured' => true,
                    'balance' => 'NGN 12,500.00',
                ]);
        });

        WebhookLog::create([
            'provider' => 'ussd_client_api',
            'endpoint' => '/ussd',
            'status_code' => 502,
            'latency_ms' => 2500,
            'outcome' => 'upstream_error',
            'payload' => '{"error":"timeout"}',
            'created_at' => now(),
        ]);

        WebhookLog::create([
            'provider' => 'ussd_client_api',
            'endpoint' => '/ussd',
            'status_code' => 500,
            'latency_ms' => 300,
            'outcome' => 'upstream_error',
            'payload' => '{"error":"500"}',
            'created_at' => now(),
        ]);

        $this->artisan('q4:health-check', [
            '--threshold' => 2,
            '--at-min' => 20000,
        ])->assertExitCode(0);

        Mail::assertSent(GatewayAlertMail::class, function (GatewayAlertMail $mail): bool {
            return $mail->hasTo('ops@q4test.ng')
                && $mail->atWalletBalance === 'NGN 12,500.00'
                && $mail->upstreamApiErrors === 2;
        });
    }

    public function test_workspace_role_permissions_and_account_switching(): void
    {
        Role::create(['role_name' => 'Admin']);
        $billingRole = Role::create(['role_name' => 'Billing Manager']);
        $devRole = Role::create(['role_name' => 'Developer']);
        $viewerRole = Role::create(['role_name' => 'Viewer']);

        $owner = Client::create([
            'name' => 'Workspace Owner',
            'business_name' => 'Lotteries Global Corp',
            'email' => 'owner@workspacetest.ng',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'token_balance' => 50000,
            'ussd_code' => '*384*88#',
        ]);

        $collaborator = Client::create([
            'name' => 'Collab User',
            'business_name' => 'Personal Sandbox',
            'email' => 'collab@workspacetest.ng',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'token_balance' => 100,
            'ussd_code' => '*384*11#',
        ]);

        $team = Team::create([
            'client_id' => $owner->id,
            'team_name' => 'Lotteries Team',
        ]);

        $member = TeamMember::create([
            'team_id' => $team->id,
            'client_id' => $collaborator->id,
            'role_id' => $viewerRole->id,
            'status' => 'active',
        ]);

        // Collaborator switches into Owner workspace as Viewer
        $this->actingAs($collaborator)
            ->post(route('team.switch'), ['team_id' => $team->id])
            ->assertRedirect(route('dashboard'));

        $this->actingAs($collaborator)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('*384*88#')
            ->assertSee('50,000.00');

        // Viewer is blocked from all mutating endpoints (403)
        $this->actingAs($collaborator)->post(route('ussd.menus.store'), ['menu_name' => 'Blocked'])->assertForbidden();
        $this->actingAs($collaborator)->post(route('keys.store'), ['key_name' => 'Blocked'])->assertForbidden();
        $this->actingAs($collaborator)->post(route('billing.paystack'), ['amount' => 1000])->assertForbidden();
        $this->actingAs($collaborator)->post(route('services.sms.send'), ['to' => '+2348012345678', 'message' => 'Hi'])->assertForbidden();
        $this->actingAs($collaborator)->post(route('team.invite'), ['name' => 'X', 'email' => 'x@test.ng', 'role_id' => $viewerRole->id])->assertForbidden();

        // Owner promotes collaborator to Developer
        $this->actingAs($owner)
            ->patch(route('team.role', $member), ['role_id' => $devRole->id])
            ->assertRedirect();

        $this->assertSame($devRole->id, $member->fresh()->role_id);

        // Developer can create USSD menus and API keys under workspaceOwner(), still blocked from billing/team
        $this->actingAs($collaborator)
            ->post(route('ussd.menus.store'), ['menu_name' => 'Collab Dev Menu'])
            ->assertRedirect();

        $this->assertDatabaseHas('ussd_menus', [
            'client_id' => $owner->id,
            'menu_name' => 'Collab Dev Menu',
        ]);

        $this->actingAs($collaborator)
            ->post(route('keys.store'), ['key_name' => 'Collab Dev Key', 'scopes' => 'sms'])
            ->assertRedirect();

        $this->assertDatabaseHas('api_keys', [
            'client_id' => $owner->id,
            'key_name' => 'Collab Dev Key',
        ]);

        $this->actingAs($collaborator)->post(route('billing.paystack'), ['amount' => 1000])->assertForbidden();

        // Billing Manager check
        $this->actingAs($owner)
            ->patch(route('team.role', $member), ['role_id' => $billingRole->id])
            ->assertRedirect();
        $this->actingAs($collaborator)->post(route('ussd.menus.store'), ['menu_name' => 'Blocked For Billing'])->assertForbidden();

        // Switch back to personal account
        $this->actingAs($collaborator)
            ->post(route('team.switch'), ['team_id' => 0])
            ->assertRedirect(route('dashboard'));

        $this->actingAs($collaborator)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('*384*11#');
    }

    public function test_api_key_scopes_rate_limiting_and_request_logging(): void
    {
        $tier = PricingTier::create(['tier_name' => 'API Tier']);
        ServicePrice::create(['pricing_tier_id' => $tier->id, 'service_name' => 'SMS', 'price' => 4.00]);
        ServicePrice::create(['pricing_tier_id' => $tier->id, 'service_name' => 'AIRTIME', 'price' => 1.00]);

        $client = Client::create([
            'name' => 'API Security Client',
            'email' => 'apiclient@q4test.ng',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'token_balance' => 5000,
            'pricing_tier_id' => $tier->id,
        ]);

        $key = ApiKey::create([
            'client_id' => $client->id,
            'key_name' => 'SMS Microservice',
            'api_key' => 'live_scope_test_'.bin2hex(random_bytes(8)),
            'scopes' => 'sms',
            'rate_limit_per_min' => 2,
        ]);

        RateLimiter::clear('api-key:'.$key->id);

        // 1. Scope violation: sms-only key calling airtime must return 403 and log
        $this->withHeaders(['X-API-Key' => $key->api_key])
            ->postJson('/api/v1/airtime/vend', [
                'phone_number' => '+2348012345678',
                'amount' => 100,
                'network' => 'MTN',
            ])
            ->assertStatus(403)
            ->assertJson(['ok' => false]);

        $this->assertDatabaseHas('api_request_logs', [
            'client_id' => $client->id,
            'api_key_id' => $key->id,
            'endpoint' => '/api/v1/airtime/vend',
            'status_code' => 403,
        ]);

        // 2. Allowed SMS calls up to rate_limit_per_min = 2
        $this->withHeaders(['X-API-Key' => $key->api_key])
            ->postJson('/api/v1/sms/send', [
                'to' => '+2348012345678',
                'message' => 'Hello 1',
            ])
            ->assertOk();

        $this->withHeaders(['X-API-Key' => $key->api_key])
            ->postJson('/api/v1/sms/send', [
                'to' => '+2348012345678',
                'message' => 'Hello 2',
            ])
            ->assertOk();

        // 3. Third request within 60s hits per-key rate limiter (429 + Retry-After)
        $throttled = $this->withHeaders(['X-API-Key' => $key->api_key])
            ->postJson('/api/v1/sms/send', [
                'to' => '+2348012345678',
                'message' => 'Hello 3',
            ]);

        $throttled->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJson(['ok' => false]);

        $this->assertDatabaseHas('api_request_logs', [
            'client_id' => $client->id,
            'api_key_id' => $key->id,
            'endpoint' => '/api/v1/sms/send',
            'status_code' => 429,
        ]);

        $this->assertNotNull($key->fresh()->last_used_at);
        $this->assertGreaterThanOrEqual(4, ApiRequestLog::query()->where('client_id', $client->id)->count());

        $this->actingAs($client)
            ->get(route('keys.index'))
            ->assertOk()
            ->assertSee('Recent API Request Logs')
            ->assertSee('SMS Microservice')
            ->assertSee('/api/v1/airtime/vend')
            ->assertSee('429');
    }

    public function test_team_invite_handles_subsequent_invites_without_team_name_and_mail_errors(): void
    {
        Mail::fake();

        $devRole = Role::create(['role_name' => 'Developer']);

        $owner = Client::create([
            'name' => 'Q4I Admin',
            'email' => 'admin-invite-test@q4iltd.com',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'is_admin' => true,
        ]);

        // 1. First invite includes team_name
        $this->actingAs($owner)
            ->post(route('team.invite'), [
                'team_name' => 'Q4 Product Team',
                'name' => 'Solomon Akinlade',
                'email' => 'solomon.a@q4iltd.com',
                'role_id' => $devRole->id,
            ])
            ->assertRedirect(route('team.index'))
            ->assertSessionHas('status');

        Mail::assertSent(TeamInviteMail::class, fn ($m) => $m->hasTo('solomon.a@q4iltd.com'));

        // 2. Second invite omits team_name (as the Blade form hides it once $team exists) -> must not 500
        $this->actingAs($owner)
            ->post(route('team.invite'), [
                'name' => 'Second Member',
                'email' => 'member2@q4iltd.com',
                'role_id' => $devRole->id,
            ])
            ->assertRedirect(route('team.index'))
            ->assertSessionHas('status');

        $this->assertDatabaseHas('clients', ['email' => 'member2@q4iltd.com']);
        Mail::assertSent(TeamInviteMail::class, fn ($m) => $m->hasTo('member2@q4iltd.com'));

        // 3. Resend Invite resets temp password & sends email cleanly (with owner IDOR check)
        $solomon = Client::query()->where('email', 'solomon.a@q4iltd.com')->firstOrFail();
        $solomonMember = TeamMember::query()->where('client_id', $solomon->id)->firstOrFail();
        $otherClient = Client::create([
            'name' => 'Other User',
            'email' => 'other-team@q4iltd.com',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
        ]);

        $this->actingAs($otherClient)->post(route('team.resend', $solomonMember))->assertStatus(403);

        $this->actingAs($owner)
            ->post(route('team.resend', $solomonMember))
            ->assertRedirect(route('team.index'))
            ->assertSessionHas('status');

        Mail::assertSent(TeamInviteMail::class, fn ($m) => $m->hasTo('solomon.a@q4iltd.com') && ! empty($m->temporaryPassword));

        // 4. Even if SMTP mail delivery fails, member creation succeeds cleanly with temporary password fallback
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP connection refused'));

        $this->actingAs($owner)
            ->post(route('team.invite'), [
                'name' => 'Third Member',
                'email' => 'member3@q4iltd.com',
                'role_id' => $devRole->id,
            ])
            ->assertRedirect(route('team.index'))
            ->assertSessionHas('status');

        $this->assertDatabaseHas('clients', ['email' => 'member3@q4iltd.com']);
        $this->assertStringContainsString('Temporary password:', (string) session('status'));
    }

    /**
     * Generate an authentic EC P-256 (or RSA-2048 fallback) keypair + COSE map for WebAuthn verification.
     *
     * @return array{0: \OpenSSLAsymmetricKey, 1: array<int, mixed>, 2: int}
     */
    private function generateWebAuthnKeyMaterial(): array
    {
        $tmpCfg = tempnam(sys_get_temp_dir(), 'q4_ossl_');
        $cfgPath = $tmpCfg !== false ? $tmpCfg : sys_get_temp_dir().DIRECTORY_SEPARATOR.'q4_ossl_test.cnf';
        file_put_contents($cfgPath, "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n");

        try {
            $ec = @openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'prime256v1',
                'config' => $cfgPath,
            ]);

            if ($ec !== false) {
                $details = openssl_pkey_get_details($ec);
                if (is_array($details) && isset($details['ec']['x'], $details['ec']['y'])) {
                    $cose = [
                        1 => 2,  // kty = EC2
                        3 => -7, // alg = ES256
                        -1 => 1, // crv = P-256
                        -2 => str_pad((string) $details['ec']['x'], 32, "\x00", STR_PAD_LEFT),
                        -3 => str_pad((string) $details['ec']['y'], 32, "\x00", STR_PAD_LEFT),
                    ];

                    return [$ec, $cose, -7];
                }
            }

            $rsa = @openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'config' => $cfgPath,
            ]);
            $this->assertNotFalse($rsa, 'Unable to generate OpenSSL asymmetric test keypair.');

            $details = openssl_pkey_get_details($rsa);
            $cose = [
                1 => 3,    // kty = RSA
                3 => -257, // alg = RS256
                -1 => (string) $details['rsa']['n'],
                -2 => (string) $details['rsa']['e'],
            ];

            return [$rsa, $cose, -257];
        } finally {
            @unlink($cfgPath);
        }
    }

    private function b64u(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private function cborEncode(mixed $val): string
    {
        if (is_int($val)) {
            if ($val >= 0) {
                return $this->cborHead(0, $val);
            }

            return $this->cborHead(1, -1 - $val);
        }

        if (is_string($val)) {
            // Treat arbitrary binary or ASCII keys consistently: if valid UTF-8 and printable use text string (3), else byte string (2)
            $isText = mb_check_encoding($val, 'UTF-8') && preg_match('/^[\x20-\x7E]*$/', $val) === 1;

            return $this->cborHead($isText ? 3 : 2, strlen($val)).$val;
        }

        if (is_array($val)) {
            if ($val === [] || array_is_list($val)) {
                $out = $this->cborHead(4, count($val));
                foreach ($val as $item) {
                    $out .= $this->cborEncode($item);
                }

                return $out;
            }

            $out = $this->cborHead(5, count($val));
            foreach ($val as $k => $v) {
                $out .= $this->cborEncode($k).$this->cborEncode($v);
            }

            return $out;
        }

        throw new \InvalidArgumentException('Unsupported CBOR test value type.');
    }

    private function cborHead(int $major, int $len): string
    {
        $prefix = $major << 5;
        if ($len < 24) {
            return chr($prefix | $len);
        }
        if ($len < 256) {
            return chr($prefix | 24).chr($len);
        }
        if ($len < 65536) {
            return chr($prefix | 25).pack('n', $len);
        }

        return chr($prefix | 26).pack('N', $len);
    }
}
