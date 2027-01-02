<?php

namespace Tests\Feature;

use App\Mail\AnnouncementMail;
use App\Mail\GatewayAlertMail;
use App\Models\AdminAuditLog;
use App\Models\Client;
use App\Models\PricingTier;
use App\Models\ServicePrice;
use App\Models\SmsLog;
use App\Models\Transaction;
use App\Models\UssdLog;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_cannot_access_admin_routes(): void
    {
        $client = Client::create([
            'name' => 'Regular Client',
            'email' => 'user@example.com',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
        ]);

        $this->actingAs($client)->get('/admin/dashboard')->assertStatus(403);
    }

    public function test_admin_can_manage_clients_tiers_and_broadcasts(): void
    {
        Mail::fake();

        $admin = Client::create([
            'name' => 'Super Admin',
            'email' => 'admin@example.com',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        $target = Client::create([
            'name' => 'Target Client',
            'email' => 'target@example.com',
            'password' => Hash::make('Password123!'),
            'token_balance' => 50,
            'status' => 'active',
        ]);

        $this->actingAs($admin)->get('/admin/dashboard')->assertOk();

        // Create pricing tier
        $this->actingAs($admin)->post('/admin/pricing-tiers', [
            'tier_name' => 'Enterprise',
            'sms_price' => 1.50,
            'ussd_price' => 2.50,
            'airtime_price' => 0.90,
        ])->assertSessionHas('status');

        // Credit client wallet
        $this->actingAs($admin)->post("/admin/clients/{$target->id}/transaction", [
            'type' => 'credit',
            'amount' => 1000,
        ])->assertSessionHas('status');

        $target->refresh();
        $this->assertEquals(1050, $target->token_balance);

        // Broadcast announcement
        $this->actingAs($admin)->post('/admin/announcements', [
            'subject' => 'Maintenance Notice',
            'message' => 'All systems upgraded.',
        ])->assertSessionHas('status');

        Mail::assertSent(AnnouncementMail::class);
    }

    public function test_admin_maintenance_billing_kyc_and_audit_trail(): void
    {
        $admin = Client::create([
            'name' => 'Super Admin',
            'email' => 'admin2@example.com',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        $client = Client::create([
            'name' => 'Funded Merchant',
            'email' => 'merchant@example.com',
            'password' => Hash::make('Password123!'),
            'token_balance' => 200000.00,
            'monthly_maintenance_fee' => 159500.00,
            'maintenance_enabled' => true,
            'kyc_status' => 'pending',
            'status' => 'active',
        ]);

        // Update KYC to approved + record audit trail
        $this->actingAs($admin)->put("/admin/clients/{$client->id}", [
            'status' => 'active',
            'kyc_status' => 'approved',
            'kyc_notes' => 'CAC verified',
            'maintenance_enabled_present' => '1',
            'maintenance_enabled' => '1',
            'monthly_maintenance_fee' => 159500.00,
        ])->assertSessionHas('status');

        $client->refresh();
        $this->assertSame('approved', $client->kyc_status);
        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $admin->id,
            'target_client_id' => $client->id,
            'action' => 'client.updated',
        ]);

        // Bill monthly maintenance
        $this->actingAs($admin)->post('/admin/clients/bill-maintenance')
            ->assertSessionHas('status');

        $client->refresh();
        $this->assertEquals(40500.00, $client->token_balance);
        $this->assertNotNull($client->last_maintenance_billed_at);
        $this->assertDatabaseHas('transactions', [
            'client_id' => $client->id,
            'type' => 'debit',
            'gateway' => 'maintenance_fee',
            'amount' => 159500.00,
        ]);

        // Second run in same month skips already-billed client
        $this->actingAs($admin)->post('/admin/clients/bill-maintenance')
            ->assertSessionHas('status');
        $client->refresh();
        $this->assertEquals(40500.00, $client->token_balance);
    }

    public function test_admin_can_download_kyc_sync_perfex_invoice_replay_webhook_and_alert(): void
    {
        Mail::fake();
        Storage::fake('local');

        $admin = Client::create([
            'name' => 'Super Admin',
            'email' => 'admin3@example.com',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        $kycPath = 'kyc/99/cac-doc.pdf';
        Storage::disk('local')->put($kycPath, '%PDF-1.4 fake');

        $client = Client::create([
            'name' => 'KYC Client',
            'email' => 'kyc@example.com',
            'password' => Hash::make('Password123!'),
            'ussd_code' => '*384*88#',
            'token_balance' => 100.00,
            'monthly_maintenance_fee' => 159500.00,
            'kyc_status' => 'pending',
            'kyc_document_path' => $kycPath,
            'perfex_client_id' => 42,
            'status' => 'active',
        ]);

        // Download KYC document
        $this->actingAs($admin)->get("/admin/clients/{$client->id}/kyc")
            ->assertOk();

        // Sync Perfex CRM Invoice (mocked Perfex REST API)
        config([
            'services.perfex.url' => 'https://crm.q4iltd.com',
            'services.perfex.api_token' => 'perfex_token_123',
        ]);
        Http::fake([
            'crm.q4iltd.com/api/invoices' => Http::response(['status' => true, 'id' => 701], 200),
        ]);

        $this->actingAs($admin)->post("/admin/clients/{$client->id}/perfex-invoice")
            ->assertSessionHas('status');

        // Webhook Replay for ussd_gateway
        $wh = WebhookLog::create([
            'provider' => 'ussd_gateway',
            'endpoint' => '/ussd',
            'status_code' => 200,
            'latency_ms' => 12,
            'outcome' => 'rejected',
            'payload' => json_encode([
                'sessionId' => 'REPLAY-1',
                'serviceCode' => '*999#',
                'phoneNumber' => '+2348000000000',
            ]),
            'created_at' => now(),
        ]);

        $this->actingAs($admin)->post("/admin/webhooks/{$wh->id}/replay")
            ->assertSessionHas('status');

        $this->assertDatabaseHas('webhook_logs', [
            'provider' => 'ussd_gateway',
            'outcome' => 'replayed:rejected',
        ]);

        // Health anomaly alert triggers at threshold=1
        config(['services.alerts.admin_email' => 'ops@q4iltd.com']);
        $this->artisan('q4:health-check --threshold=1')->assertExitCode(0);
        Mail::assertSent(GatewayAlertMail::class);
    }

    public function test_admin_live_logs_and_at_csv_reconciliation(): void
    {
        $admin = Client::create([
            'name' => 'Super Admin',
            'email' => 'admin-rec@example.com',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        $tier = PricingTier::create(['tier_name' => 'Basic Plan']);
        $client = Client::create([
            'name' => 'Modern Lottery',
            'email' => 'ml-rec@example.com',
            'password' => Hash::make('Password123!'),
            'ussd_code' => '*347*102#',
            'token_balance' => 500.00,
            'status' => 'active',
            'pricing_tier_id' => $tier->id,
        ]);

        // Existing unreconciled 0.00 session
        $unreconciled = UssdLog::create([
            'client_id' => $client->id,
            'phone_number' => '+2348034202984',
            'session_id' => 'AT-UNREC-1',
            'service_code' => '*347*102#',
            'session_data' => '1*2',
            'cost' => 0,
            'client_price' => 0,
            'upstream_cost' => 0,
            'hops' => 4,
            'status' => 'In Progress',
            'created_at' => '2026-11-27 11:02:00',
            'logged_at' => '2026-11-27 11:02:00',
        ]);

        // Live AJAX endpoint returns JSON payload without full page reload
        $this->actingAs($admin)->getJson('/admin/logs/live?tab=ussd')
            ->assertOk()
            ->assertJsonStructure(['html', 'summary', 'counts', 'updated_at']);

        // Single-session manual reconcile
        $this->actingAs($admin)->post("/admin/logs/{$unreconciled->id}/reconcile", [
            'at_cost' => 7.50,
            'status' => 'Success',
            'duration_s' => 18,
        ])->assertSessionHas('status');

        $client->refresh();
        $this->assertEquals(470.00, $client->token_balance); // 7.50 * 4 = 30.00

        // CSV preview & apply reconciliation against AT export (supports both quoted and unquoted AT dates)
        $csv = implode("\n", [
            'Date,Service Code,Phone Number,Hops,Duration,Cost,Status',
            '"November 27, 2026 11:02 AM",*347*102#,+2348034202984,4,21s,NGN 15.0000,Success',
            'November 27, 2026 9:56 AM,*347*102#,+2349039955683,6,44s,NGN 22.5000,Success',
        ]);

        $previewRes = $this->actingAs($admin)->post('/admin/logs/reconcile', [
            'csv_text' => $csv,
            'action' => 'preview',
        ]);
        $previewRes->assertSessionHas('at_reconcile_preview');
        $preview = session('at_reconcile_preview');
        $this->assertSame(1, $preview['totals']['mismatch']);
        $this->assertSame(1, $preview['totals']['missing_local']);
        $this->assertSame(0, $preview['totals']['unknown_client']);

        $this->actingAs($admin)->post('/admin/logs/reconcile', [
            'csv_text' => $csv,
            'action' => 'apply',
        ])->assertSessionHas('status');

        // Row 1 delta: 60.00 - 30.00 = 30.00; Row 2 missing_local: 22.50 * 4 = 90.00 -> total 120.00 deducted
        $client->refresh();
        $this->assertEquals(350.00, $client->token_balance);
        $this->assertSame(2, UssdLog::query()->where('client_id', $client->id)->count());

        // Re-applying identical CSV stays idempotent
        $this->actingAs($admin)->post('/admin/logs/reconcile', [
            'csv_text' => $csv,
            'action' => 'apply',
        ])->assertSessionHas('status');
        $client->refresh();
        $this->assertEquals(350.00, $client->token_balance);
    }

    public function test_admin_can_delete_test_clients_and_fetch_perfex_invoices(): void
    {
        $admin = Client::create([
            'name' => 'Super Admin',
            'email' => 'admin-del@example.com',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        $modernLottery = Client::create([
            'name' => 'Modern Lottery',
            'email' => 'ml-keep@example.com',
            'password' => Hash::make('Password123!'),
            'ussd_code' => '*347*102#',
            'status' => 'active',
            'perfex_client_id' => 12,
        ]);

        $testA = Client::create([
            'name' => 'Test Staff A',
            'email' => 'test-a@example.com',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
        ]);

        $testB = Client::create([
            'name' => 'Test Client B',
            'email' => 'test-b@example.com',
            'password' => Hash::make('Password123!'),
            'status' => 'pending',
        ]);

        $testC = Client::create([
            'name' => 'Test Client C',
            'email' => 'test-c@example.com',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
        ]);

        Transaction::create([
            'client_id' => $testA->id,
            'type' => 'credit',
            'reference' => 'TEST-TX-A',
            'amount' => 100,
            'tokens_purchased' => 100,
            'status' => 'success',
            'gateway' => 'admin_manual',
        ]);

        // Cannot delete admin
        $this->actingAs($admin)->delete("/admin/clients/{$admin->id}")
            ->assertSessionHasErrors('client');
        $this->assertDatabaseHas('clients', ['id' => $admin->id]);

        // Single delete removes test client and its transactions
        $this->actingAs($admin)->delete("/admin/clients/{$testA->id}")
            ->assertSessionHas('status');
        $this->assertDatabaseMissing('clients', ['id' => $testA->id]);
        $this->assertDatabaseMissing('transactions', ['reference' => 'TEST-TX-A']);

        // Bulk delete removes testB & testC while preserving admin (even if submitted) and Modern Lottery
        $this->actingAs($admin)->post('/admin/clients/bulk-delete', [
            'client_ids' => [$admin->id, $testB->id, $testC->id],
        ])->assertSessionHas('status');

        $this->assertDatabaseMissing('clients', ['id' => $testB->id]);
        $this->assertDatabaseMissing('clients', ['id' => $testC->id]);
        $this->assertDatabaseHas('clients', ['id' => $admin->id]);
        $this->assertDatabaseHas('clients', ['id' => $modernLottery->id]);

        // Perfex CRM invoice & customer listing endpoint
        config([
            'services.perfex.url' => 'https://crm.q4iltd.com',
            'services.perfex.api_token' => 'perfex_token_123',
        ]);
        Http::fake([
            'crm.q4iltd.com/api/invoices' => Http::response([
                [
                    'id' => 55,
                    'prefix' => 'INV-',
                    'number' => '000055',
                    'clientid' => 12,
                    'company' => 'Modern Lottery',
                    'date' => '2026-11-27',
                    'duedate' => '2026-12-04',
                    'total' => '159500.00',
                    'status' => '1',
                ],
            ], 200),
            'crm.q4iltd.com/api/customers' => Http::response([
                ['userid' => 12, 'company' => 'Modern Lottery'],
            ], 200),
        ]);

        $this->actingAs($admin)->getJson('/admin/perfex/invoices')
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'invoices_ok' => true,
                'customers_ok' => true,
            ])
            ->assertJsonPath('invoices.0.number', 'INV-000055')
            ->assertJsonPath('invoices.0.status', 'Unpaid')
            ->assertJsonPath('customers.0.userid', 12);
    }

    public function test_admin_can_view_ussd_log_details_and_perfex_falls_back_to_q4i_api_bridge(): void
    {
        $admin = Client::create([
            'name' => 'Admin Q4',
            'email' => 'admin-q4-bridge@example.com',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        $client = Client::create([
            'name' => 'Modern Lottery Ltd',
            'email' => 'lottery-bridge@example.com',
            'password' => Hash::make('Password123!'),
            'ussd_code' => '*347*888#',
            'token_balance' => 1000,
            'monthly_maintenance_fee' => 159500,
            'status' => 'active',
        ]);

        $log = \App\Models\UssdLog::create([
            'client_id' => $client->id,
            'phone_number' => '+2348099998888',
            'session_id' => 'ATUid_admin_detail_1',
            'service_code' => '*347*888#',
            'network_name' => 'MTN Nigeria',
            'hops' => 2,
            'duration_ms' => 14000,
            'cost' => 30.00,
            'client_price' => 30.00,
            'upstream_cost' => 7.50,
            'status' => 'Success',
            'hops_trace' => [
                [
                    'hop' => 1,
                    'display_time' => '2026-11-28 02:00:00',
                    'input' => 'Dialed *347*888#',
                    'app_response' => 'CON Main Menu',
                    'error_message' => null,
                    'status' => 'In Progress',
                ],
                [
                    'hop' => 2,
                    'display_time' => '2026-11-28 02:00:14',
                    'input' => '1',
                    'app_response' => 'END Done',
                    'error_message' => null,
                    'status' => 'Success',
                ],
            ],
            'created_at' => now(),
            'reconciled_at' => now(),
        ]);

        $this->actingAs($admin)->getJson("/admin/logs/{$log->id}/details")
            ->assertOk()
            ->assertJson([
                'id' => $log->id,
                'is_admin' => true,
                'client_name' => 'Modern Lottery Ltd',
                'session_id' => 'ATUid_admin_detail_1',
                'billed' => '₦30.00',
                'upstream' => '₦7.50',
                'margin' => '₦22.50',
                'reconciled' => true,
            ])
            ->assertJsonCount(2, 'hops_trace');

        // Perfex CRM without PERFEX_API_PREFIX set falls back on 404 from /api/* to /q4i_api/api/*
        config([
            'services.perfex.url' => 'https://crm.q4iltd.com',
            'services.perfex.api_token' => 'q4i_bridge_token',
            'services.perfex.api_prefix' => '',
        ]);

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();

            if (str_contains($url, 'crm.q4iltd.com/api/')) {
                return Http::response('404 Page Not Found', 404);
            }

            if (str_contains($url, 'crm.q4iltd.com/q4i_api/api/contacts_search/')) {
                return Http::response([
                    ['userid' => 42, 'company' => 'Modern Lottery Ltd', 'email' => 'lottery-bridge@example.com'],
                ], 200);
            }

            if (str_contains($url, 'crm.q4iltd.com/q4i_api/api/customers')) {
                return Http::response([
                    ['userid' => 42, 'company' => 'Modern Lottery Ltd', 'active' => '1'],
                ], 200);
            }

            if (str_contains($url, 'crm.q4iltd.com/q4i_api/api/invoices')) {
                if (strtoupper($request->method()) === 'POST') {
                    return Http::response([
                        'status' => true,
                        'id' => 901,
                        'message' => 'Invoice added successfully.',
                    ], 200);
                }

                return Http::response([
                    [
                        'id' => 901,
                        'prefix' => 'INV-',
                        'number' => '000901',
                        'clientid' => 42,
                        'company' => 'Modern Lottery Ltd',
                        'total' => '159500.00',
                        'status' => 1,
                        'date' => '2026-11-28',
                        'duedate' => '2026-12-05',
                        'hash' => 'q4ihash901',
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        $this->actingAs($admin)->getJson('/admin/perfex/invoices')
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'invoices_ok' => true,
                'customers_ok' => true,
            ])
            ->assertJsonPath('invoices.0.number', 'INV-000901')
            ->assertJsonPath('customers.0.userid', 42);

        $this->actingAs($admin)->post("/admin/clients/{$client->id}/perfex-invoice")
            ->assertSessionHas('status');

        $this->assertSame(42, (int) $client->fresh()->perfex_client_id);

        Http::assertSent(fn (\Illuminate\Http\Client\Request $request) => str_contains($request->url(), 'crm.q4iltd.com/q4i_api/api/contacts_search/'));
        Http::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->method() === 'POST' && str_contains($request->url(), 'crm.q4iltd.com/q4i_api/api/invoices'));
    }

    public function test_admin_deletes_client_with_nested_menu_and_filtered_logs_pagination_and_csv_and_archived_menu_cleanup(): void
    {
        $admin = Client::create([
            'name' => 'Root Admin',
            'email' => 'root-admin-clean@example.com',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        // Recreate AOCOSA-like client with nested parent->child USSD menu items, versions, audit trail, teams, logs, and API keys
        $makeFullClient = function (string $name, string $email, string $code) use ($admin): array {
            $c = Client::create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make('Password123!'),
                'ussd_code' => $code,
                'token_balance' => 100,
                'status' => 'active',
            ]);

            $menu = \App\Models\UssdMenu::create([
                'client_id' => $c->id,
                'menu_name' => 'Archived Menu',
                'is_active' => false,
                'is_archived' => true,
            ]);

            $rootItem = \App\Models\UssdMenuItem::create([
                'menu_id' => $menu->id,
                'parent_item_id' => null,
                'option_trigger' => 'ROOT',
                'response_type' => 'CON',
                'response_text' => 'Welcome',
            ]);

            $childItem = \App\Models\UssdMenuItem::create([
                'menu_id' => $menu->id,
                'parent_item_id' => $rootItem->id,
                'option_trigger' => '1',
                'response_type' => 'END',
                'response_text' => 'Done',
            ]);

            \App\Models\UssdMenuVersion::create([
                'menu_id' => $menu->id,
                'version_number' => 1,
                'label' => 'Backup',
                'outline_text' => 'Welcome',
                'snapshot_json' => '[]',
                'created_by' => $c->id,
                'created_at' => now(),
            ]);

            \Illuminate\Support\Facades\DB::table('api_keys')->insert([
                'client_id' => $c->id,
                'key_name' => 'Primary',
                'api_key' => 'key_'.uniqid(),
            ]);

            $teamId = \Illuminate\Support\Facades\DB::table('teams')->insertGetId([
                'client_id' => $c->id,
                'team_name' => 'Ops',
            ]);

            $roleId = \Illuminate\Support\Facades\DB::table('roles')->insertGetId([
                'role_name' => 'Viewer '.$c->id,
            ]);

            \Illuminate\Support\Facades\DB::table('team_members')->insert([
                'team_id' => $teamId,
                'client_id' => $c->id,
                'role_id' => $roleId,
                'status' => 'active',
            ]);

            \App\Models\UssdLog::create([
                'client_id' => $c->id,
                'phone_number' => '+2348011112222',
                'session_id' => 'DEL-SESS-'.$c->id,
                'service_code' => $code,
                'status' => 'Success',
                'created_at' => now(),
            ]);

            Transaction::create([
                'client_id' => $c->id,
                'type' => 'credit',
                'reference' => 'DEL-TX-'.$c->id,
                'amount' => 100,
                'tokens_purchased' => 100,
                'status' => 'success',
                'gateway' => 'admin_manual',
            ]);

            \App\Models\AdminAuditLog::create([
                'actor_id' => $admin->id,
                'target_client_id' => $c->id,
                'action' => 'client.updated',
                'details' => 'Pre-delete audit row',
                'created_at' => now(),
            ]);

            return [$c, $menu, $childItem];
        };

        [$aocosa, $aocosaMenu, $aocosaChild] = $makeFullClient('AOCOSA', 'aocosa06set@gmail.com', '*384*239#');
        [$bulkOne] = $makeFullClient('Bulk Target', 'bulk1@example.com', '*384*240#');

        $this->actingAs($admin)->delete("/admin/clients/{$aocosa->id}")
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('clients', ['id' => $aocosa->id]);
        $this->assertDatabaseMissing('ussd_menus', ['id' => $aocosaMenu->id]);
        $this->assertDatabaseMissing('ussd_menu_items', ['id' => $aocosaChild->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'client.updated', 'target_client_id' => null]);

        $this->actingAs($admin)->post('/admin/clients/bulk-delete', [
            'client_ids' => [$bulkOne->id],
        ])->assertSessionHas('status');

        $this->assertDatabaseMissing('clients', ['id' => $bulkOne->id]);

        // Archived menu cleanup (client + admin) and active menu protection
        $clientOwner = Client::create([
            'name' => 'Menu Owner',
            'email' => 'menu-owner@example.com',
            'password' => Hash::make('Password123!'),
            'ussd_code' => '*347*555#',
            'status' => 'active',
        ]);

        $otherClient = Client::create([
            'name' => 'Other Menu Client',
            'email' => 'menu-other@example.com',
            'password' => Hash::make('Password123!'),
            'ussd_code' => '*347*556#',
            'status' => 'active',
        ]);

        $activeMenu = \App\Models\UssdMenu::create([
            'client_id' => $clientOwner->id,
            'menu_name' => 'Live Menu',
            'is_active' => true,
            'is_archived' => false,
        ]);

        $archivedMenuA = \App\Models\UssdMenu::create([
            'client_id' => $clientOwner->id,
            'menu_name' => 'Old Archived A',
            'is_active' => false,
            'is_archived' => true,
        ]);

        $archivedMenuB = \App\Models\UssdMenu::create([
            'client_id' => $clientOwner->id,
            'menu_name' => 'Old Archived B',
            'is_active' => false,
            'is_archived' => true,
        ]);

        \App\Models\UssdMenuItem::create([
            'menu_id' => $archivedMenuA->id,
            'parent_item_id' => null,
            'option_trigger' => 'ROOT',
            'response_type' => 'CON',
            'response_text' => 'Old',
        ]);

        // Active menu cannot be deleted by admin or client
        $this->actingAs($admin)->delete("/admin/ussd-menus/{$activeMenu->id}")
            ->assertSessionHasErrors('menu');
        $this->assertDatabaseHas('ussd_menus', ['id' => $activeMenu->id]);

        // Other client cannot delete someone else's archived menu
        $this->actingAs($otherClient)->delete("/ussd-menus/{$archivedMenuA->id}/destroy")
            ->assertForbidden();

        // Owner deletes archivedMenuA permanently
        $this->actingAs($clientOwner)->delete("/ussd-menus/{$archivedMenuA->id}/destroy")
            ->assertSessionHas('status');
        $this->assertDatabaseMissing('ussd_menus', ['id' => $archivedMenuA->id]);

        // Admin bulk-deletes remaining archived menus without touching activeMenu
        $this->actingAs($admin)->delete('/admin/ussd-menus-archived')
            ->assertSessionHas('status');
        $this->assertDatabaseMissing('ussd_menus', ['id' => $archivedMenuB->id]);
        $this->assertDatabaseHas('ussd_menus', ['id' => $activeMenu->id]);

        // Filtered CSV & live pagination URL fix (/admin/logs?page=2 instead of /admin/logs/live?page=2)
        for ($i = 1; $i <= 34; $i++) {
            \App\Models\UssdLog::create([
                'client_id' => $clientOwner->id,
                'phone_number' => '+234803420'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'session_id' => "AT-UNREC-{$i}",
                'service_code' => '*347*555#',
                'network_name' => 'MTN Nigeria',
                'hops' => 2,
                'duration_ms' => 5000,
                'cost' => 0,
                'client_price' => 0,
                'upstream_cost' => 0,
                'status' => 'Success',
                'hops_trace' => [['hop' => 1, 'input' => 'Dialed *347*555#', 'app_response' => 'CON Hi', 'status' => 'Success']],
                'created_at' => now(),
                'reconciled_at' => null,
            ]);
        }

        \App\Models\UssdLog::create([
            'client_id' => $clientOwner->id,
            'phone_number' => '+2348099990001',
            'session_id' => 'AT-RECONCILED-ONLY',
            'service_code' => '*347*555#',
            'network_name' => 'MTN Nigeria',
            'hops' => 1,
            'duration_ms' => 4000,
            'cost' => 30.00,
            'client_price' => 30.00,
            'upstream_cost' => 7.50,
            'status' => 'Success',
            'hops_trace' => [['hop' => 1, 'input' => 'Dialed *347*555#', 'app_response' => 'END Ok', 'status' => 'Success']],
            'created_at' => now(),
            'reconciled_at' => now(),
        ]);

        // AJAX poll returns pagination links pointing to /admin/logs?..., NOT /admin/logs/live?...
        $liveRes = $this->actingAs($admin)->getJson('/admin/logs/live?status=unreconciled')
            ->assertOk();
        $html = (string) $liveRes->json('html');
        $this->assertStringContainsString('/admin/logs?', $html);
        $this->assertStringNotContainsString('/admin/logs/live?', $html);

        // Direct non-AJAX visit to /admin/logs/live redirects cleanly to /admin/logs
        $this->actingAs($admin)->get('/admin/logs/live?page=2')
            ->assertRedirect(route('admin.logs', ['page' => 2]));

        // Filtered CSV exports only unreconciled logs and avoids Array to string errors on hops_trace
        $csvRes = $this->actingAs($admin)->get('/admin/reports/ussd?status=unreconciled')
            ->assertOk();
        $csvBody = $csvRes->streamedContent();
        $this->assertStringContainsString('AT-UNREC-34', $csvBody);
        $this->assertStringNotContainsString('AT-RECONCILED-ONLY', $csvBody);

        // Perfex nextInvoiceNumber skips 1000000001 outlier numbers and increments from 209 -> 210
        config([
            'services.perfex.url' => 'https://crm.q4iltd.com',
            'services.perfex.api_token' => 'perfex_token_123',
            'services.perfex.api_prefix' => '',
            'services.perfex.payment_mode' => '',
        ]);

        Http::fake([
            'crm.q4iltd.com/api/invoices' => Http::response([
                ['id' => 10, 'number' => 1000000001, 'clientid' => 9, 'total' => '500.00', 'status' => 1],
                ['id' => 9, 'number' => 209, 'clientid' => 9, 'total' => '294281.25', 'status' => 1],
            ], 200),
        ]);

        $clientOwner->update(['perfex_client_id' => 9, 'monthly_maintenance_fee' => 294300]);
        $this->actingAs($admin)->post("/admin/clients/{$clientOwner->id}/perfex-invoice")
            ->assertSessionHas('status');

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            return $request->method() === 'POST'
                && str_contains($request->url(), 'crm.q4iltd.com/api/invoices')
                && (int) ($request['number'] ?? 0) === 210
                && (int) ($request['apply_vat'] ?? 0) === 1;
        });
    }

    public function test_large_batch_reconciliation_handles_beyond_2000_logs_blank_cost_guard_and_chunk_endpoint(): void
    {
        $admin = Client::create([
            'name' => 'Reconcile Admin',
            'email' => 'reconcile-admin-bulk@example.com',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        $tier = PricingTier::create(['tier_name' => 'Basic Plan']);
        $client = Client::create([
            'name' => 'Bulk Scale Client',
            'email' => 'bulk-scale@example.com',
            'password' => Hash::make('Password123!'),
            'ussd_code' => '*347*777#',
            'token_balance' => 100000.00,
            'status' => 'active',
            'pricing_tier_id' => $tier->id,
        ]);

        // Bulk insert 2,150 logs so old unreconciled rows sit beyond the legacy 2000-row cap
        $oldTs = now()->subDays(3);
        $insertRows = [];
        for ($i = 1; $i <= 2150; $i++) {
            $insertRows[] = [
                'client_id' => $client->id,
                'phone_number' => '+234803000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'session_id' => "AT-OLD-BULK-{$i}",
                'service_code' => '*347*777#',
                'session_data' => 'Main Menu',
                'cost' => 0,
                'client_price' => 0,
                'upstream_cost' => 0,
                'hops' => 1,
                'status' => 'Success',
                'created_at' => $oldTs,
                'logged_at' => $oldTs,
            ];
            if (count($insertRows) === 500) {
                \Illuminate\Support\Facades\DB::table('ussd_logs')->insert($insertRows);
                $insertRows = [];
            }
        }
        if ($insertRows !== []) {
            \Illuminate\Support\Facades\DB::table('ussd_logs')->insert($insertRows);
        }

        // Also seed an accidentally zero-stamped row (simulating earlier blank-Cost upload)
        $zeroStamped = UssdLog::create([
            'client_id' => $client->id,
            'phone_number' => '+2348039990000',
            'session_id' => 'AT-ZERO-STAMPED-1',
            'service_code' => '*347*777#',
            'network_name' => 'MTN Nigeria',
            'cost' => 0,
            'client_price' => 0,
            'upstream_cost' => 0,
            'hops' => 1,
            'status' => 'Success',
            'reconciled_at' => now(),
            'created_at' => now(),
        ]);

        // 1) Uploading blank Cost CSV without use_estimated_cost does NOT stamp reconciled_at = now() at 0.00
        $blankCsv = implode("\n", [
            'Date,Session Id,Service Code,Phone Number,Network,Hops,Duration,Billed (NGN),Cost,Estimated AT Cost (NGN),Status',
            $oldTs->format('Y-m-d H:i:s').',AT-OLD-BULK-1,*347*777#,+2348030000001,MTN Nigeria,1,5s,0.00,,7.50,Success',
        ]);

        $this->actingAs($admin)->post('/admin/logs/reconcile', [
            'csv_text' => $blankCsv,
            'action' => 'apply',
        ])->assertSessionHas('status');

        $oldRow1 = UssdLog::query()->where('session_id', 'AT-OLD-BULK-1')->firstOrFail();
        $this->assertNull($oldRow1->reconciled_at);
        $this->assertEquals(0.00, (float) $oldRow1->client_price);

        // 2) Uploading same Filtered CSV WITH use_estimated_cost=1 & reprocess_zero=1 bills both AT-OLD-BULK-1 and AT-ZERO-STAMPED-1
        $mixedBlankCsv = implode("\n", [
            'Date,Session Id,Service Code,Phone Number,Network,Hops,Duration,Billed (NGN),Cost,Estimated AT Cost (NGN),Status',
            $oldTs->format('Y-m-d H:i:s').',AT-OLD-BULK-1,*347*777#,+2348030000001,MTN Nigeria,1,5s,0.00,,7.50,Success',
            now()->format('Y-m-d H:i:s').',AT-ZERO-STAMPED-1,*347*777#,+2348039990000,MTN Nigeria,1,5s,0.00,,7.50,Success',
        ]);

        $this->actingAs($admin)->postJson('/admin/logs/reconcile-batch', [
            'csv_chunk' => $mixedBlankCsv,
            'use_estimated_cost' => 1,
            'reprocess_zero' => 1,
            'finalize' => 1,
            'total_created' => 0,
            'total_updated' => 0,
            'total_skipped' => 0,
            'total_missing_cost' => 0,
            'total_charged' => 0,
        ])->assertOk()
            ->assertJson([
                'ok' => true,
                'updated' => 2,
                'created' => 0,
            ]);

        $oldRow1->refresh();
        $zeroStamped->refresh();
        $this->assertNotNull($oldRow1->reconciled_at);
        $this->assertEquals(30.00, (float) $oldRow1->client_price);
        $this->assertEquals(7.50, (float) $oldRow1->upstream_cost);
        $this->assertEquals(30.00, (float) $zeroStamped->client_price);

        // 3) Cost (NGN) header variant on row #2 (beyond 2000 oldest) updates without creating duplicates
        $ngnHeaderCsv = implode("\n", [
            'Date,SessionId,Service Code,Phone Number,Hops,Duration,Cost (NGN),Status',
            $oldTs->format('Y-m-d H:i:s').',AT-OLD-BULK-2,*347*777#,+2348030000002,2,12s,NGN 7.5000,Success',
        ]);

        $this->actingAs($admin)->post('/admin/logs/reconcile', [
            'csv_text' => $ngnHeaderCsv,
            'action' => 'apply',
        ])->assertSessionHas('status');

        $this->assertSame(2151, UssdLog::query()->where('client_id', $client->id)->count());
        $oldRow2 = UssdLog::query()->where('session_id', 'AT-OLD-BULK-2')->firstOrFail();
        $this->assertNotNull($oldRow2->reconciled_at);
        $this->assertEquals(30.00, (float) $oldRow2->client_price);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'ussd.reconcile_csv']);
    }

    public function test_silent_opening_balance_adjustment_ngn_nan_reconciliation_settle_unreconciled_and_monthly_xlsx_reports(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');

        $admin = Client::create([
            'name' => 'Finance Admin',
            'email' => 'finance-admin@example.com',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        // Client with negative -303,712.00 after backlog billing who previously had 408,873.00 opening balance
        $client = Client::create([
            'name' => 'Modern Lottery Report',
            'email' => 'ml-report@example.com',
            'password' => Hash::make('Password123!'),
            'ussd_code' => '*347*102#',
            'token_balance' => -303712.00,
            'status' => 'active',
        ]);

        // 1) Silent opening balance adjustment adds 408,873 -> remaining balance 105,161.00 without creating a Top-Up transaction
        $this->actingAs($admin)->post("/admin/clients/{$client->id}/transaction", [
            'type' => 'opening_credit',
            'amount' => 408873.00,
            'notes' => 'Prior balance carried forward',
        ])->assertSessionHas('status');

        $client->refresh();
        $this->assertEquals(105161.00, (float) $client->token_balance);
        $this->assertSame(0, Transaction::query()->where('client_id', $client->id)->count());
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'client.opening_balance',
            'target_client_id' => $client->id,
        ]);

        // Verify Client Billing & Admin Overview show remaining 105,161.00 without inflating Top-Ups
        $this->actingAs($client)->get('/billing')
            ->assertOk()
            ->assertSee('105,161.00')
            ->assertSee('No transactions yet.');

        // 2) Session logs for Monthly Report + NGN nan reconciliation + Settle Unreconciled action
        $monthStart = now()->startOfMonth()->addHours(10);
        $nanLog = UssdLog::create([
            'client_id' => $client->id,
            'phone_number' => '+2348034713403',
            'session_id' => 'ATUid_nan_1',
            'service_code' => '*347*102#',
            'network_name' => 'MTN Nigeria',
            'hops' => 1,
            'duration_ms' => 1000,
            'cost' => 0,
            'client_price' => 0,
            'upstream_cost' => 0,
            'status' => 'Incomplete',
            'created_at' => $monthStart,
        ]);

        $unrecToSettle = UssdLog::create([
            'client_id' => $client->id,
            'phone_number' => '+2348060260553',
            'session_id' => 'ATUid_old_settle_1',
            'service_code' => '*347*102#',
            'network_name' => 'MTN Nigeria',
            'hops' => 1,
            'duration_ms' => 2000,
            'cost' => 0,
            'client_price' => 0,
            'upstream_cost' => 0,
            'status' => 'Success',
            'created_at' => $monthStart->copy()->addMinutes(5),
        ]);

        UssdLog::create([
            'client_id' => $client->id,
            'phone_number' => '+2348034713403',
            'session_id' => 'ATUid_paid_rpt_1',
            'service_code' => '*347*102#',
            'network_name' => 'MTN Nigeria',
            'hops' => 3,
            'duration_ms' => 24000,
            'cost' => 60.00,
            'client_price' => 60.00,
            'upstream_cost' => 15.00,
            'status' => 'Success',
            'final_user_string' => '1*2',
            'reconciled_at' => now(),
            'created_at' => $monthStart->copy()->addMinutes(10),
        ]);

        // Reconcile explicit "NGN nan" incomplete AT row -> marks reconciled_at cleanly without missing_cost block
        $nanCsv = implode("\n", [
            'Date,SessionId,Service Code,Phone Number,Hops,Duration,Cost,Status',
            $monthStart->format('F j, Y g:i A').',ATUid_nan_1,*347*102#,+2348034713403,1,1s,NGN nan,Incomplete',
        ]);
        $this->actingAs($admin)->post('/admin/logs/reconcile', [
            'csv_text' => $nanCsv,
            'action' => 'apply',
        ])->assertSessionHas('status');
        $this->assertNotNull($nanLog->fresh()->reconciled_at);

        // Admin explicitly settles remaining filtered unreconciled row
        $this->actingAs($admin)->post('/admin/logs/settle-unreconciled', [
            'q' => 'ATUid_old_settle_1',
        ])->assertSessionHas('status');
        $this->assertNotNull($unrecToSettle->fresh()->reconciled_at);

        // 3) Client dashboard & monthly report view + XLSX workbook download
        $currentMonth = now()->format('Y-m');
        $this->actingAs($client)->get('/dashboard')
            ->assertOk()
            ->assertSee('105,161.00')
            ->assertSee('Usage &amp; Cost Statement', false)
            ->assertDontSee("Africa's Talking");

        $this->actingAs($client)->get("/reports/monthly?month={$currentMonth}")
            ->assertOk()
            ->assertSee('2348034713403')
            ->assertSee('NGN 60.00')
            ->assertDontSee("Africa's Talking")
            ->assertDontSee('Admin Only');

        $clientXlsxRes = $this->actingAs($client)->get("/reports/monthly/download?month={$currentMonth}")
            ->assertOk();
        $xlsxPath = $clientXlsxRes->baseResponse->getFile()->getPathname();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($xlsxPath) === true);
        $workbookXml = (string) $zip->getFromName('xl/workbook.xml');
        $sheet1Xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $sheet2Xml = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
        $zip->close();
        @unlink($xlsxPath);

        $this->assertStringContainsString('Dashboard Summary', $workbookXml);
        $this->assertStringContainsString('Session Data', $workbookXml);
        $this->assertStringContainsString('USSD Traffic &amp; Cost Dashboard', $sheet1Xml);
        $this->assertStringContainsString('Top 5 Most Active Phone Numbers', $sheet1Xml);
        $this->assertStringContainsString('2348034713403', $sheet1Xml);
        $this->assertStringContainsString('105,161.00', $sheet1Xml);
        $this->assertStringContainsString('SessionId', $sheet2Xml);
        $this->assertStringContainsString('ATUid_paid_rpt_1', $sheet2Xml);
        $this->assertStringContainsString('NGN 60.0000', $sheet2Xml);
        $this->assertStringNotContainsString("Africa's Talking", $sheet1Xml);

        // 4) Admin monthly report view + XLSX download + artisan archive command
        $this->actingAs($admin)->get("/admin/reports-monthly?client_id={$client->id}&month={$currentMonth}")
            ->assertOk()
            ->assertSee('Modern Lottery Report')
            ->assertSee('₦15.00');

        $adminXlsxRes = $this->actingAs($admin)->get("/admin/reports-monthly/download?client_id={$client->id}&month={$currentMonth}")
            ->assertOk();
        $adminXlsxPath = $adminXlsxRes->baseResponse->getFile()->getPathname();
        $this->assertFileExists($adminXlsxPath);
        @unlink($adminXlsxPath);

        $this->artisan("q4:generate-monthly-reports --month={$currentMonth}")
            ->assertExitCode(0);
    }

    public function test_xlsx_writer_uses_app_storage_and_pure_php_zip_fallback(): void
    {
        $admin = Client::create([
            'name' => 'Admin Portal',
            'email' => 'admin-xlsx@example.test',
            'password' => bcrypt('secret123'),
            'api_key' => 'adm_xlsx_123',
            'is_admin' => true,
            'status' => 'active',
        ]);

        $client = Client::create([
            'name' => 'Lottery Custom Dates',
            'email' => 'lottery-xlsx@example.test',
            'password' => bcrypt('secret123'),
            'api_key' => 'cli_xlsx_123',
            'ussd_code' => '*347*999#',
            'token_balance' => 1500,
            'is_admin' => false,
            'status' => 'active',
        ]);

        \App\Models\UssdLog::create([
            'client_id' => $client->id,
            'session_id' => 'ATUid_xlsx_ctrl_1',
            'service_code' => '*347*999#',
            'phone_number' => '+2348091112233',
            'network_name' => 'MTN Nigeria',
            'hops' => 2,
            'duration_ms' => 4200,
            'session_data' => '1*2',
            'final_user_string' => "1*\x00Bad&<Input>\xFF",
            'client_price' => 30.00,
            'cost' => 30.00,
            'status' => 'Success',
            'created_at' => now(),
        ]);

        // Download temp path must live inside storage_path('app/monthly_reports_tmp'), never /tmp, and handle single-sided date_from.
        $res = $this->actingAs($admin)->get('/admin/reports-monthly/download?client_id='.$client->id.'&date_from='.now()->format('Y-m-01').'&date_to=')
            ->assertOk();

        $downloadPath = $res->baseResponse->getFile()->getPathname();
        $expectedRoot = realpath(storage_path('app/monthly_reports_tmp')) ?: storage_path('app/monthly_reports_tmp');
        $actualDir = realpath(dirname($downloadPath)) ?: dirname($downloadPath);
        $this->assertSame($expectedRoot, $actualDir);
        @unlink($downloadPath);

        // Verify pure-PHP ZIP fallback writes a valid OOXML package readable by ZipArchive and valid UTF-8 XML.
        $writer = app(\App\Services\XlsxReportWriter::class);
        $fallbackPath = storage_path('app/monthly_reports_tmp/test_pure_php_fallback.xlsx');
        @unlink($fallbackPath);

        $rows = [];
        for ($i = 1; $i <= 400; $i++) {
            $rows[] = [
                ['value' => 'November 28, 2026 1:00 AM'],
                ['value' => "ATUid_row_{$i}"],
                ['value' => '*347*999#'],
                ['value' => '2348091112233'],
                ['value' => 2, 'type' => 'n'],
                ['value' => 'MTN Nigeria'],
                ['value' => '4s'],
                ['value' => 'NGN 30.0000'],
                ['value' => 'Success'],
                ['value' => $i === 1 ? "1*\x00Ctrl&<Tag>\xFF" : ' 1*2 '],
            ];
        }

        $writer->writeWorkbook(
            $fallbackPath,
            [
                [['value' => 'Title & Summary', 'style' => 1]],
                [['value' => 'Total Sessions', 'style' => 4], ['value' => 400, 'type' => 'n', 'style' => 6]],
            ],
            [30, 20],
            ['Date', 'SessionId', 'Service Code', 'Phone Number', 'Hops', 'Hops Metadata', 'Duration', 'Cost', 'Status', 'Input'],
            $rows,
            [24, 30, 14, 16, 8, 16, 10, 16, 12, 20],
            forcePurePhpZip: true
        );

        $this->assertFileExists($fallbackPath);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($fallbackPath) === true);

        foreach ([
            '[Content_Types].xml',
            '_rels/.rels',
            'xl/workbook.xml',
            'xl/_rels/workbook.xml.rels',
            'xl/styles.xml',
            'xl/worksheets/sheet1.xml',
            'xl/worksheets/sheet2.xml',
        ] as $entry) {
            $xml = $zip->getFromName($entry);
            $this->assertIsString($xml, "Missing ZIP entry: {$entry}");
            $parsed = @simplexml_load_string($xml);
            $this->assertNotFalse($parsed, "Invalid XML in pure-PHP XLSX entry: {$entry}");
        }

        $sheet2 = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
        $zip->close();
        @unlink($fallbackPath);

        $this->assertStringContainsString('ATUid_row_400', $sheet2);
        $this->assertStringContainsString('Ctrl&amp;&lt;Tag&gt;', $sheet2);
        $this->assertStringContainsString('xml:space="preserve"', $sheet2);
    }

    public function test_monthly_report_includes_logged_at_dates_nonzero_cost_fallback_reconciled_charges_and_all_dates(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(20));

        $tier = PricingTier::create([
            'tier_name' => 'Basic',
            'description' => '4x rate',
        ]);

        $admin = Client::create([
            'name' => 'Billing Admin',
            'email' => 'admin-dates@example.test',
            'password' => bcrypt('secret123'),
            'api_key' => 'adm_dates_123',
            'is_admin' => true,
            'status' => 'active',
        ]);

        $client = Client::create([
            'name' => 'Lottery Reconciliation Fixed',
            'email' => 'lottery-dates@example.test',
            'password' => bcrypt('secret123'),
            'api_key' => 'cli_dates_123',
            'ussd_code' => '*347*888#',
            'token_balance' => 105161.00,
            'pricing_tier_id' => $tier->id,
            'is_admin' => false,
            'status' => 'active',
        ]);

        $monthStart = now()->startOfMonth();
        $currentYm = $monthStart->format('Y-m');
        $prevMonthTs = $monthStart->copy()->subMonthNoOverflow()->addDays(9)->setTime(11, 30);

        // 1) Legacy row with NULL created_at, logged_at inside current month, and client_price=0.00 default masking cost=48.00
        \Illuminate\Support\Facades\DB::table('ussd_logs')->insert([
            'client_id' => $client->id,
            'phone_number' => '+2348077574263',
            'session_id' => 'ATUid_legacy_null_created',
            'service_code' => '*347*888#',
            'session_data' => '1',
            'cost' => 48.00,
            'client_price' => 0.00,
            'upstream_cost' => 12.00,
            'hops' => 2,
            'network_name' => 'Glo Nigeria',
            'status' => 'Success',
            'created_at' => null,
            'logged_at' => $monthStart->copy()->addDays(2)->setTime(9, 15),
            'reconciled_at' => now(),
        ]);

        // 2) Migration-skewed row where created_at was stamped today but real session date in logged_at is Day 4 of current month
        $day4Ts = $monthStart->copy()->addDays(3)->setTime(16, 40);
        \Illuminate\Support\Facades\DB::table('ussd_logs')->insert([
            'client_id' => $client->id,
            'phone_number' => '+2348061283319',
            'session_id' => 'ATUid_skewed_created',
            'service_code' => '*347*888#',
            'session_data' => '1*2',
            'cost' => 30.00,
            'client_price' => 30.00,
            'upstream_cost' => 7.50,
            'hops' => 1,
            'network_name' => 'MTN Nigeria',
            'status' => 'Success',
            'created_at' => now(),
            'logged_at' => $day4Ts,
            'reconciled_at' => now(),
        ]);

        // 3) Reconciled session from prior month (deducted from wallet balance earlier/backlog)
        \Illuminate\Support\Facades\DB::table('ussd_logs')->insert([
            'client_id' => $client->id,
            'phone_number' => '+2348034202984',
            'session_id' => 'ATUid_prior_backlog_1',
            'service_code' => '*347*888#',
            'session_data' => '1',
            'cost' => 60.00,
            'client_price' => 60.00,
            'upstream_cost' => 15.00,
            'hops' => 2,
            'network_name' => 'MTN Nigeria',
            'status' => 'Success',
            'created_at' => $prevMonthTs,
            'logged_at' => $prevMonthTs,
            'reconciled_at' => now(),
        ]);

        // 4) Monthly maintenance fee using gateway='maintenance_fee'
        Transaction::create([
            'client_id' => $client->id,
            'type' => 'debit',
            'reference' => 'MAINT-TEST-1',
            'amount' => 159500.00,
            'tokens_purchased' => 0,
            'status' => 'success',
            'gateway' => 'maintenance_fee',
            'notes' => 'Monthly Maintenance Fee',
            'created_at' => $monthStart->copy()->addDay(),
        ]);

        // 5) Reconcile DD/MM/YYYY CSV rows (must keep Day 5 and Day 15 in the target month rather than flipping m/d or falling back to now())
        $slashCsv = implode("\n", [
            'Date,SessionId,Service Code,Phone Number,Hops,Duration,Cost,Status',
            '05/'.$monthStart->format('m/Y').' 10:20,ATUid_dmy_day5,*347*888#,+2348108109371,1,5s,NGN 7.5000,Success',
            '15/'.$monthStart->format('m/Y').' 14:25,ATUid_dmy_day15,*347*888#,+2348108109371,2,12s,NGN 7.5000,Success',
        ]);
        $this->actingAs($admin)->post('/admin/logs/reconcile', [
            'csv_text' => $slashCsv,
            'action' => 'apply',
        ])->assertSessionHas('status');

        $day5Row = UssdLog::query()->where('session_id', 'ATUid_dmy_day5')->firstOrFail();
        $day15Row = UssdLog::query()->where('session_id', 'ATUid_dmy_day15')->firstOrFail();
        $this->assertSame($monthStart->format('Y-m').'-05', $day5Row->effectiveTimestamp()->format('Y-m-d'));
        $this->assertSame($monthStart->format('Y-m').'-15', $day15Row->effectiveTimestamp()->format('Y-m-d'));

        // Current-month report includes legacy NULL created_at (48) + skewed logged_at (30) + DMY day5 (30) + DMY day15 (30) = 138.00
        // and transparently shows maintenance fee (159,500) + outside-period backlog (60.00).
        $viewRes = $this->actingAs($client)->get("/reports/monthly?month={$currentYm}")
            ->assertOk()
            ->assertSee('NGN 138.00')
            ->assertSee('159,500.00')
            ->assertSee('outside-period session(s)')
            ->assertSee($monthStart->format('Y-m').'-03')
            ->assertSee($day4Ts->format('Y-m-d'))
            ->assertSee($monthStart->format('Y-m').'-05')
            ->assertSee($monthStart->format('Y-m').'-15');

        $monthXlsx = $this->actingAs($client)->get("/reports/monthly/download?month={$currentYm}")
            ->assertOk();
        $monthPath = $monthXlsx->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($monthPath) === true);
        $s1 = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $s2 = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
        $zip->close();
        @unlink($monthPath);

        $this->assertStringContainsString('NGN 138.00', $s1);
        $this->assertStringContainsString('AT-Verified / Reconciled Charges', $s1);
        $this->assertStringContainsString('Monthly Maintenance Fee (Period)', $s1);
        $this->assertStringContainsString('Outside-Period USSD Charges (In Balance)', $s1);
        $this->assertStringContainsString('ATUid_legacy_null_created', $s2);
        $this->assertStringContainsString('NGN 48.0000', $s2);
        $this->assertStringContainsString('ATUid_dmy_day5', $s2);
        $this->assertStringContainsString('ATUid_dmy_day15', $s2);

        // Full statement ("month=all") combines current month + prior backlog = 198.00 across 5 sessions
        $allXlsx = $this->actingAs($admin)->get("/admin/reports-monthly/download?client_id={$client->id}&month=all")
            ->assertOk();
        $allPath = $allXlsx->baseResponse->getFile()->getPathname();
        $zipAll = new \ZipArchive();
        $this->assertTrue($zipAll->open($allPath) === true);
        $allS1 = (string) $zipAll->getFromName('xl/worksheets/sheet1.xml');
        $allS2 = (string) $zipAll->getFromName('xl/worksheets/sheet2.xml');
        $zipAll->close();
        @unlink($allPath);

        $this->assertStringContainsString('NGN 198.00', $allS1);
        $this->assertStringContainsString('ATUid_prior_backlog_1', $allS2);
        $this->assertStringContainsString('ATUid_legacy_null_created', $allS2);

        // 6) Verify wallet credit calculation prefers actual tokens_purchased when gross amount includes fees/VAT,
        // and clearly separates Last Top-Up vs Period Top-Ups Breakdown when multiple credits exist.
        Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => 'TOPUP-EARLIER-50K',
            'amount' => 50000.00,
            'tokens_purchased' => 50000,
            'status' => 'success',
            'gateway' => 'paystack',
            'created_at' => $monthStart->copy()->addHours(2),
        ]);

        Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => 'TOPUP-LAST-800K',
            'amount' => 943715.00,
            'tokens_purchased' => 800000,
            'status' => 'success',
            'gateway' => 'paystack',
            'created_at' => $monthStart->copy()->addDays(4)->setTime(12, 0),
        ]);

        $this->actingAs($client)->get("/reports/monthly?month={$currentYm}")
            ->assertOk()
            ->assertSee('Period Top-Ups (2): ₦850,000.00')
            ->assertSee('Last Top-Up: ₦800,000.00')
            ->assertSee('TOPUP-LAST-800K')
            ->assertSee('TOPUP-EARLIER-50K')
            ->assertDontSee('943,715.00');

        $topupXlsx = $this->actingAs($client)->get("/reports/monthly/download?month={$currentYm}")
            ->assertOk();
        $topupPath = $topupXlsx->baseResponse->getFile()->getPathname();
        $zipTopup = new \ZipArchive();
        $this->assertTrue($zipTopup->open($topupPath) === true);
        $topupS1 = (string) $zipTopup->getFromName('xl/worksheets/sheet1.xml');
        $zipTopup->close();
        @unlink($topupPath);

        $this->assertStringContainsString('Top-Ups Credited in Period (2 tx)', $topupS1);
        $this->assertStringContainsString('NGN 850,000.00', $topupS1);
        $this->assertStringContainsString('Last Top-Up Recorded', $topupS1);
        $this->assertStringContainsString('NGN 800,000.00', $topupS1);
        $this->assertStringContainsString('Period Top-Ups Breakdown', $topupS1);
        $this->assertStringNotContainsString('943,715', $topupS1);
    }

    public function test_perfex_paid_invoice_sync_reactivates_suspended_client_idempotently(): void
    {
        config([
            'services.perfex.url' => 'https://crm.q4iltd.com',
            'services.perfex.api_token' => 'test-perfex-token',
            'services.perfex.api_prefix' => 'q4i_api/api',
        ]);

        $admin = Client::create([
            'name' => 'Q4 Admin',
            'email' => 'admin-perfex@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        $suspended = Client::create([
            'name' => 'Modern Lottery',
            'email' => 'lottery-perfex@q4test.ng',
            'password' => Hash::make('Password123!'),
            'status' => 'suspended',
            'perfex_client_id' => 2,
            'token_balance' => 102267,
        ]);

        Http::fake([
            'https://crm.q4iltd.com/q4i_api/api/invoices*' => Http::response([
                [
                    'id' => 2,
                    'number' => 2,
                    'formatted_number' => 'Q4-INV-000002',
                    'clientid' => 2,
                    'company' => 'Modern Lottery',
                    'status' => '2', // Paid in Perfex
                    'total' => '294300.00',
                ],
            ], 200),
        ]);

        // 1. Admin clicks Sync Paid Invoices & Reactivate -> reactivates Modern Lottery
        $this->actingAs($admin)
            ->post(route('admin.perfex.sync-paid'))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame('active', $suspended->fresh()->status);

        // 2. If admin manually suspends later, old Invoice #2 must NOT auto-undo the new suspension
        $suspended->refresh();
        $suspended->update(['status' => 'suspended']);
        $this->artisan('q4:sync-perfex-paid')->assertExitCode(0);
        $this->assertSame('suspended', $suspended->fresh()->status);
    }

    public function test_admin_can_ping_rexpay_server_status_and_clients_cannot(): void
    {
        $admin = Client::create([
            'name' => 'Q4 Admin',
            'email' => 'admin-rexpay-health@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        $client = Client::create([
            'name' => 'Regular Client',
            'email' => 'client-rexpay-health@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
            'token_balance' => 1000,
        ]);

        // Non-admin client must not be allowed to access admin RexPay health check
        $this->actingAs($client)
            ->getJson(route('admin.rexpay.health'))
            ->assertStatus(403);

        // Admin dashboard shows RexPay Server Status widget
        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('RexPay Server Status')
            ->assertSee('Ping RexPay Now');

        // When both checkout.myrexpay.ng and cps.globalaccelerex.com respond < 500, status is 'up'
        Http::fake([
            'https://checkout.myrexpay.ng' => Http::response('<html>RexPay</html>', 200),
            'https://checkout.myrexpay.ng/*' => Http::response('<html>RexPay</html>', 200),
            'https://cps.globalaccelerex.com/api/cps/v1/getTransactionStatus' => Http::response([
                'responseCode' => '02',
                'responseMessage' => 'Transaction not successful',
            ], 200),
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.rexpay.health'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('overall', 'up')
            ->assertJsonPath('checks.checkout.up', true)
            ->assertJsonPath('checks.api.up', true);
    }

    public function test_admin_can_send_direct_sms_at_base_cost_and_regularize_all_customer_tiers(): void
    {
        config()->set('services.sms.base_cost', 5.80);
        config()->set('services.sms.markup_percent', 10.0);
        config()->set('services.africastalking.dry_run', true);

        $tierA = PricingTier::create(['tier_name' => 'Basic Plan']);
        ServicePrice::create(['pricing_tier_id' => $tierA->id, 'service_name' => 'SMS', 'price' => 2.50]);

        $tierB = PricingTier::create(['tier_name' => 'Max Plan']);
        ServicePrice::create(['pricing_tier_id' => $tierB->id, 'service_name' => 'SMS', 'price' => 4.00]);

        $admin = Client::create([
            'name' => 'Q4 Admin',
            'email' => 'admin-direct-test@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
            'token_balance' => 100.00,
            'pricing_tier_id' => $tierA->id,
        ]);

        $client = Client::create([
            'name' => 'Tier Client',
            'email' => 'tier-client@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
            'token_balance' => 100.00,
            'pricing_tier_id' => $tierA->id,
        ]);

        // Clients cannot call admin direct SMS or bulk tier regularization
        $this->actingAs($client)->post('/admin/pricing-tiers/regularize-sms')->assertStatus(403);
        $this->actingAs($client)->post('/admin/sms/direct', [
            'to' => '08012345678',
            'message' => 'Unauthorized',
        ])->assertStatus(403);

        // Regularize all tiers to ₦6.38 (5.80 + 10%)
        $this->actingAs($admin)
            ->post('/admin/pricing-tiers/regularize-sms')
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertEquals(6.38, round($client->fresh()->getEffectiveSmsRate(), 2));
        $this->assertDatabaseHas('service_prices', [
            'pricing_tier_id' => $tierA->id,
            'service_name' => 'SMS',
            'price' => 6.38,
        ]);
        $this->assertDatabaseHas('service_prices', [
            'pricing_tier_id' => $tierB->id,
            'service_name' => 'SMS',
            'price' => 6.38,
        ]);

        // Admin views Direct SMS & Broadcast UI and sends transactional + promotional SMS at ₦5.80 base cost
        $this->actingAs($admin)
            ->get('/admin/announcements')
            ->assertOk()
            ->assertSee('Admin Direct SMS Dispatch')
            ->assertSee('5.80')
            ->assertSee('6.38');

        $this->actingAs($admin)->post('/admin/sms/direct', [
            'sms_type' => 'transactional',
            'to' => '08012345678',
            'message' => 'Direct Admin Transactional SMS',
        ])->assertSessionHas('status');

        $this->actingAs($admin)->post('/admin/sms/direct', [
            'sms_type' => 'promotional',
            'to' => '08098765432',
            'message' => 'Direct Admin Promo SMS',
        ])->assertSessionHas('status');

        $this->assertEquals(88.40, round((float) $admin->fresh()->token_balance, 2));
        $this->assertSame(2, SmsLog::query()->where('client_id', $admin->id)->where('cost', 5.80)->count());
        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'sms.admin_direct',
        ]);

        // Public landing page shows regularized ₦6.38 rate without mentioning AT or markup internals
        $this->get('/')
            ->assertOk()
            ->assertSee('6.38')
            ->assertDontSee("Africa's Talking")
            ->assertDontSee('10%');
    }

    public function test_team_members_and_managers_are_excluded_from_customer_lists_and_can_receive_ussd_admin_access(): void
    {
        Mail::fake();
        \App\Models\Role::firstOrCreate(['role_name' => 'Admin']);

        $admin = Client::create([
            'name' => 'Q4 Admin',
            'email' => 'admin-sep@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'account_type' => 'admin',
            'status' => 'active',
        ]);

        $payingCustomer = Client::create([
            'name' => 'Modern Lottery Customer',
            'email' => 'customer-sep@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
            'ussd_code' => '*347*102#',
            'token_balance' => 250000.00,
            'monthly_maintenance_fee' => 159500.00,
            'maintenance_enabled' => true,
        ]);

        $adminRoleId = \App\Models\Role::query()->where('role_name', 'Admin')->firstOrFail()->id;

        // 1. Admin invites Solomon as a non-admin Team Member first -> must NOT appear in Customer list, Commissions, or Monthly Reports
        $this->actingAs($admin)->post('/team/invite', [
            'name' => 'Solomon Manager',
            'email' => 'solomon-sep@q4test.ng',
            'role_id' => $adminRoleId,
        ])->assertRedirect(route('team.index'));

        $solomon = Client::query()->where('email', 'solomon-sep@q4test.ng')->firstOrFail();
        $this->assertSame('team_member', $solomon->account_type);
        $this->assertFalse((bool) $solomon->maintenance_enabled);
        $this->assertEquals(0.00, (float) $solomon->monthly_maintenance_fee);

        $customersResponse = $this->actingAs($admin)
            ->get('/admin/clients')
            ->assertOk()
            ->assertSee('Modern Lottery Customer')
            ->assertDontSee('Solomon Manager');

        $customerEmails = $customersResponse->viewData('clients')->pluck('email')->all();
        $this->assertContains('customer-sep@q4test.ng', $customerEmails);
        $this->assertNotContains('solomon-sep@q4test.ng', $customerEmails);
        $this->assertNotContains('admin-sep@q4test.ng', $customerEmails);

        $this->actingAs($admin)
            ->get('/admin/clients?view=staff')
            ->assertOk()
            ->assertSee('Solomon Manager')
            ->assertSee('Grant USSD Admin Access')
            ->assertDontSee('Modern Lottery Customer');

        $this->actingAs($admin)
            ->get('/admin/commissions')
            ->assertOk()
            ->assertSee('Modern Lottery Customer')
            ->assertDontSee('Solomon Manager');

        $this->actingAs($admin)
            ->get('/admin/reports-monthly')
            ->assertOk()
            ->assertDontSee('Solomon Manager');

        // 2. Grant Solomon USSD Admin Portal Access via /admin/clients/{id}/toggle-admin (non-admin blocked)
        $this->actingAs($payingCustomer)->post("/admin/clients/{$solomon->id}/toggle-admin")->assertStatus(403);
        $this->actingAs($admin)->post("/admin/clients/{$solomon->id}/toggle-admin")->assertSessionHas('status');

        $solomon->refresh();
        $this->assertTrue($solomon->isAdmin());
        $this->assertSame('admin', $solomon->account_type);
        $this->actingAs($solomon)->get('/admin/dashboard')->assertOk();

        // 3. Admin can invite directly with grant_admin_access=1; regular client cannot elevate anyone
        $this->actingAs($admin)->post('/team/invite', [
            'name' => 'Second USSD Manager',
            'email' => 'mgr2-sep@q4test.ng',
            'role_id' => $adminRoleId,
            'grant_admin_access' => '1',
        ])->assertRedirect(route('team.index'));

        $mgr2 = Client::query()->where('email', 'mgr2-sep@q4test.ng')->firstOrFail();
        $this->assertTrue($mgr2->isAdmin());
        $this->assertSame('admin', $mgr2->account_type);

        $this->actingAs($payingCustomer)->post('/team/invite', [
            'name' => 'Collab Guy',
            'email' => 'collab-sep@q4test.ng',
            'role_id' => $adminRoleId,
            'grant_admin_access' => '1',
        ])->assertRedirect(route('team.index'));

        $collab = Client::query()->where('email', 'collab-sep@q4test.ng')->firstOrFail();
        $this->assertFalse($collab->isAdmin());
        $this->assertSame('team_member', $collab->account_type);
    }
}
