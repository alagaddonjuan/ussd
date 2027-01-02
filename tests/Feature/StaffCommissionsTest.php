<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\CommissionPayout;
use App\Models\PricingTier;
use App\Models\ServicePrice;
use App\Models\SmsLog;
use App\Models\StaffMember;
use App\Models\Transaction;
use App\Models\UssdLog;
use App\Services\WalletLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StaffCommissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_cannot_access_staff_commissions_endpoints(): void
    {
        $client = Client::create([
            'name' => 'Non Admin Client',
            'email' => 'nonadmin-comm@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
        ]);

        $this->actingAs($client)->get('/admin/commissions')->assertStatus(403);
        $this->actingAs($client)->get('/admin/commissions/hr-brief')->assertStatus(403);
        $this->actingAs($client)->get('/admin/commissions/export')->assertStatus(403);
        $this->actingAs($client)->post('/admin/commissions/staff', ['name' => 'X', 'role' => 'sales_rep'])->assertStatus(403);
        $this->actingAs($client)->post('/admin/commissions/payouts')->assertStatus(403);
    }

    public function test_product_manager_and_sales_rep_commission_calculations_and_hr_payout_workflow(): void
    {
        $basicTier = PricingTier::create(['tier_name' => 'Basic Plan']);
        ServicePrice::create(['pricing_tier_id' => $basicTier->id, 'service_name' => 'SMS', 'price' => 6.38]);

        $admin = Client::create([
            'name' => 'Q4 House Admin',
            'email' => 'admin-comm@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
            'pricing_tier_id' => $basicTier->id,
        ]);

        // House/Admin traffic must be ignored in commission calculations
        UssdLog::create([
            'client_id' => $admin->id,
            'phone_number' => '+2348000000001',
            'session_id' => 'HOUSE-1',
            'service_code' => '*347*999#',
            'cost' => 3000.00,
            'client_price' => 3000.00,
            'upstream_cost' => 750.00,
            'status' => 'Success',
            'created_at' => now(),
        ]);

        // Create Product Manager and Sales Rep via admin endpoints
        $this->actingAs($admin)->post('/admin/commissions/staff', [
            'name' => 'Chidi Product Lead',
            'email' => 'chidi@q4iltd.com',
            'role' => 'product_manager',
            'base_salary' => 150000,
        ])->assertRedirect()->assertSessionHas('status');

        $this->actingAs($admin)->post('/admin/commissions/staff', [
            'name' => 'Tunde Sales Rep',
            'email' => 'tunde@q4iltd.com',
            'role' => 'sales_rep',
            'base_salary' => 50000,
        ])->assertRedirect()->assertSessionHas('status');

        $pm = StaffMember::query()->where('role', StaffMember::ROLE_PRODUCT_MANAGER)->firstOrFail();
        $rep = StaffMember::query()->where('role', StaffMember::ROLE_SALES_REP)->firstOrFail();

        $monthStr = now()->format('Y-m');
        $prevMonthDate = now()->copy()->startOfMonth()->subDays(5);

        // Client 1: Month 1 Activation + USSD + SMS -> 15% M1 Maint + 8% USSD margin + 5% SMS margin
        $client1 = Client::create([
            'name' => 'Alpha Lotto',
            'email' => 'alpha@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
            'ussd_code' => '*347*101#',
            'pricing_tier_id' => $basicTier->id,
            'sales_rep_id' => $rep->id,
            'go_live_at' => now()->startOfMonth()->addDay(),
        ]);

        Transaction::create([
            'client_id' => $client1->id,
            'type' => 'debit',
            'reference' => 'MAINT-C1-M1',
            'amount' => 159500.00,
            'tokens_purchased' => 0,
            'status' => 'success',
            'gateway' => 'maintenance_fee',
            'created_at' => now()->startOfMonth()->addHours(2),
        ]);

        UssdLog::create([
            'client_id' => $client1->id,
            'phone_number' => '+2348011111111',
            'session_id' => 'C1-USSD-1',
            'service_code' => '*347*101#',
            'cost' => 3000.00,
            'client_price' => 3000.00,
            'upstream_cost' => 750.00, // Net margin = 2250.00
            'status' => 'Success',
            'created_at' => now(),
            'reconciled_at' => now(),
        ]);

        SmsLog::create([
            'client_id' => $client1->id,
            'sender_id' => 'QFOURI',
            'sms_type' => 'transactional',
            'phone_number' => '+2348011111111',
            'message' => 'Test SMS margin',
            'cost' => 63.80,
            'upstream_cost' => 58.00, // Net SMS margin = 5.80
            'status' => 'Sent',
            'created_at' => now(),
        ]);

        // Client 2: Recurring Month 2+ client (paid prior month, plus Perfex external maint this month) + USSD
        $client2 = Client::create([
            'name' => 'Beta Pay',
            'email' => 'beta@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
            'ussd_code' => '*347*102#',
            'pricing_tier_id' => $basicTier->id,
            'sales_rep_id' => $rep->id,
            'go_live_at' => $prevMonthDate,
        ]);

        // Prior month maintenance payment makes current month recurring M2 Trail (5%)
        $priorTx = Transaction::create([
            'client_id' => $client2->id,
            'type' => 'debit',
            'reference' => 'MAINT-C2-M1',
            'amount' => 159500.00,
            'tokens_purchased' => 0,
            'status' => 'success',
            'gateway' => 'maintenance_fee',
        ]);
        Transaction::query()->whereKey($priorTx->id)->update(['created_at' => $prevMonthDate]);

        // Current month settled via Perfex bank transfer (must NOT add wallet debit to WalletLedgerService!)
        $this->actingAs($admin)->post('/admin/commissions/maintenance-payment', [
            'client_id' => $client2->id,
            'period_month' => $monthStr,
            'amount' => 159500.00,
            'source' => 'perfex',
            'reference' => 'Q4-INV-2027-02',
            'paid_at' => now()->format('Y-m-d H:i:s'),
        ])->assertRedirect()->assertSessionHas('status');

        $ledger = app(WalletLedgerService::class)->buildLedger($client2, now()->copy()->startOfMonth(), now()->copy()->endOfMonth());
        $this->assertEquals(0.00, $ledger['total_debits']);

        UssdLog::create([
            'client_id' => $client2->id,
            'phone_number' => '+2348022222222',
            'session_id' => 'C2-USSD-1',
            'service_code' => '*347*102#',
            'cost' => 100000.00,
            'client_price' => 100000.00,
            'upstream_cost' => 25000.00, // Net margin = 75000.00
            'status' => 'Success',
            'created_at' => now(),
            'reconciled_at' => now(),
        ]);

        // Client 3 & Client 4 launched this quarter so Rep reaches 3 active quarter launches -> ₦50,000 bonus
        $client3 = Client::create([
            'name' => 'Gamma Microfinance',
            'email' => 'gamma@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
            'pricing_tier_id' => $basicTier->id,
            'sales_rep_id' => $rep->id,
            'go_live_at' => now()->startOfMonth()->addDays(2),
        ]);

        $client4 = Client::create([
            'name' => 'Delta Utility',
            'email' => 'delta@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
            'pricing_tier_id' => $basicTier->id,
        ]);

        // Assign Client 4 to Rep via /admin/commissions/assign-clients
        $this->actingAs($admin)->post('/admin/commissions/assign-clients', [
            'client_id' => $client4->id,
            'sales_rep_id' => $rep->id,
            'go_live_at' => now()->startOfMonth()->addDays(3)->format('Y-m-d'),
        ])->assertRedirect()->assertSessionHas('status');

        // Verify expected calculated figures (Reduced Lifetime Active-Only Policy: 10% M1 / 3% Maint / 5% USSD / 3% SMS / 100% Lifetime):
        // Maint total = 159500 (C1) + 159500 (C2) = 319000.00
        // Sales Maint = 10% of 159500 (15950.00) + 3% of 159500 (4785.00) = 20735.00
        // Sales USSD = 5% of (2250 + 75000 = 77250) = 3862.50
        // Sales SMS = 3% of 5.80 = 0.17
        // Sales Bonus = 50000.00 (3 active launches this quarter: C1, C3, C4)
        // Sales Total Commission = 74597.67; + Base 50000 = 124597.67 total payout
        //
        // PM Pool across platform (as-is):
        // PM USSD = 4% of 77250 = 3090.00
        // PM Maint = 2.5% of 319000 = 7975.00
        // PM Go-Live Bonus = 10000 * 3 new active launches this month (C1, C3, C4) = 30000.00
        // PM Variable = 41065.00; + Base 150000 = 191065.00 total payout

        $this->actingAs($admin)
            ->get('/admin/commissions?month='.$monthStr)
            ->assertOk()
            ->assertSee('Chidi Product Lead')
            ->assertSee('Tunde Sales Rep')
            ->assertSee('191,065.00')
            ->assertSee('124,597.67')
            ->assertSee('20,735.00')
            ->assertSee('3,862.50')
            ->assertSee('50,000.00')
            ->assertSee('3,090.00')
            ->assertSee('7,975.00')
            ->assertSee('30,000.00');

        // Printable HR Brief renders both schedules and lifetime governance rules
        $this->actingAs($admin)
            ->get('/admin/commissions/hr-brief?month='.$monthStr)
            ->assertOk()
            ->assertSee('Staff Sales &amp; Product Compensation Policy', false)
            ->assertSee('Product Manager Platform Pool As-Is')
            ->assertSee('Chidi Product Lead')
            ->assertSee('Tunde Sales Rep')
            ->assertSee('191,065.00')
            ->assertSee('124,597.67');

        // Excel (.xlsx) & CSV exports work cleanly
        $xlsxRes = $this->actingAs($admin)->get('/admin/commissions/export?month='.$monthStr)->assertOk();
        $fileContent = file_get_contents($xlsxRes->getFile()->getPathname());
        $this->assertStringStartsWith("PK\x03\x04", (string) $fileContent);

        $csvRes = $this->actingAs($admin)->get('/admin/commissions/export?format=csv&month='.$monthStr)->assertOk();
        $csvBody = $csvRes->streamedContent();
        $this->assertStringContainsString('Chidi Product Lead', $csvBody);
        $this->assertStringContainsString('Tunde Sales Rep', $csvBody);
        $this->assertStringContainsString('124597.67', $csvBody);

        // Lock & Approve HR Payouts (with 25% PM SLA penalty applied -> 25% of 41065 = 10266.25 deducted)
        $this->actingAs($admin)->post('/admin/commissions/payouts', [
            'month' => $monthStr,
            'apply_sla_penalty' => '1',
            'reference_note' => 'Jan Payroll HR Signoff',
        ])->assertRedirect()->assertSessionHas('status');

        $pmPayout = CommissionPayout::query()->where('staff_member_id', $pm->id)->where('period_month', $monthStr)->firstOrFail();
        $repPayout = CommissionPayout::query()->where('staff_member_id', $rep->id)->where('period_month', $monthStr)->firstOrFail();

        $this->assertEquals(10266.25, $pmPayout->sla_deduction);
        $this->assertEquals(180798.75, $pmPayout->total_payout);
        $this->assertEquals(124597.67, $repPayout->total_payout);
        $this->assertSame('approved', $repPayout->status);

        // Mark Sales Rep payout Paid
        $this->actingAs($admin)->post("/admin/commissions/payouts/{$repPayout->id}/mark-paid")
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame('paid', $repPayout->fresh()->status);
        $this->assertNotNull($repPayout->fresh()->paid_at);

        // Update Policy Settings cleanly via Admin UI
        $this->actingAs($admin)->post('/admin/commissions/settings', [
            'sales_month1_maintenance_pct' => 12,
            'sales_recurring_maintenance_pct' => 4,
            'sales_ussd_margin_pct' => 6,
            'sales_sms_margin_pct' => 3,
            'sales_trail_months' => 12,
            'sales_post_trail_factor' => 100,
            'sales_quarterly_threshold' => 3,
            'sales_quarterly_bonus' => 60000,
            'pm_ussd_margin_pct' => 5,
            'pm_maintenance_pct' => 3,
            'pm_sms_margin_pct' => 0,
            'pm_go_live_bonus' => 15000,
            'pm_sla_penalty_pct' => 25,
            'only_reconciled_ussd' => 1,
        ])->assertRedirect()->assertSessionHas('status');

        $this->assertDatabaseHas('commission_settings', [
            'sales_month1_maintenance_pct' => 12.00,
            'sales_ussd_margin_pct' => 6.00,
            'sales_post_trail_factor' => 100.00,
            'pm_ussd_margin_pct' => 5.00,
            'only_reconciled_ussd' => 1,
        ]);
    }

    public function test_legacy_in_house_clients_and_suspended_accounts_follow_lifetime_active_policy(): void
    {
        $basicTier = PricingTier::create(['tier_name' => 'Basic Plan']);

        $admin = Client::create([
            'name' => 'Q4 Admin',
            'email' => 'admin-lifetime@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => true,
            'status' => 'active',
        ]);

        $pm = StaffMember::create([
            'name' => 'Platform PM',
            'role' => StaffMember::ROLE_PRODUCT_MANAGER,
            'base_salary' => 0,
        ]);

        $rep = StaffMember::create([
            'name' => 'Grace Sales',
            'role' => StaffMember::ROLE_SALES_REP,
            'base_salary' => 0,
        ]);

        // 1. Legacy In-House account (>18 months old, no sales rep) stays In-House under PM Pool with ₦0 Sales cut
        $legacyInHouse = Client::create([
            'name' => 'Modern Lottery',
            'email' => 'legacy@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
            'pricing_tier_id' => $basicTier->id,
            'sales_rep_id' => null,
        ]);
        Client::query()->whereKey($legacyInHouse->id)->update(['created_at' => now()->subMonths(18)]);

        UssdLog::create([
            'client_id' => $legacyInHouse->id,
            'phone_number' => '+2348010000001',
            'session_id' => 'LEGACY-1',
            'service_code' => '*347*102#',
            'cost' => 1000.00,
            'client_price' => 1000.00,
            'upstream_cost' => 250.00, // Net margin = 750.00 -> PM 4% = 30.00
            'status' => 'Success',
            'created_at' => now(),
            'reconciled_at' => now(),
        ]);

        // 2. Old active assigned client (>18 months old) still receives FULL 5% USSD lifetime rate (no Post-Trail drop)
        $longTermActive = Client::create([
            'name' => 'Elder Active Co',
            'email' => 'elder@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'active',
            'pricing_tier_id' => $basicTier->id,
            'sales_rep_id' => $rep->id,
            'go_live_at' => now()->subMonths(18),
        ]);

        UssdLog::create([
            'client_id' => $longTermActive->id,
            'phone_number' => '+2348020000002',
            'session_id' => 'ELDER-1',
            'service_code' => '*347*202#',
            'cost' => 4000.00,
            'client_price' => 4000.00,
            'upstream_cost' => 1000.00, // Net margin = 3000.00 -> 5% lifetime = 150.00 (no 50% drop)
            'status' => 'Success',
            'created_at' => now(),
            'reconciled_at' => now(),
        ]);

        // 3. Suspended assigned client receives ₦0 Sales Commission until reactivated
        $suspendedClient = Client::create([
            'name' => 'Paused Client Ltd',
            'email' => 'paused@q4test.ng',
            'password' => Hash::make('Password123!'),
            'is_admin' => false,
            'status' => 'suspended',
            'pricing_tier_id' => $basicTier->id,
            'sales_rep_id' => $rep->id,
            'go_live_at' => now()->subMonths(2),
        ]);

        UssdLog::create([
            'client_id' => $suspendedClient->id,
            'phone_number' => '+2348030000003',
            'session_id' => 'SUSP-1',
            'service_code' => '*347*303#',
            'cost' => 4000.00,
            'client_price' => 4000.00,
            'upstream_cost' => 1000.00, // Net margin = 3000.00 -> 0.00 to Grace because suspended!
            'status' => 'Success',
            'created_at' => now(),
            'reconciled_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get('/admin/commissions?month='.now()->format('Y-m'))
            ->assertOk()
            ->assertSee('In-House (PM Pool)')
            ->assertSee('Lifetime Active (M19)')
            ->assertSee('Paused (Suspended)')
            ->assertSee('150.00');

        // Confirm Grace Sales total commission is strictly 150.00 (Elder Active only, 0 from Paused Client & 0 from Modern Lottery)
        $calc = app(\App\Services\CommissionService::class)->calculateForPeriod(now()->format('Y-m'));
        $grace = collect($calc['sales_summaries'])->firstWhere('staff_id', $rep->id);
        $this->assertEquals(150.00, $grace['total_commission']);
        $this->assertEquals(150.00, $grace['total_payout']);

        // Confirm PM earns Platform Pool as-is across all 3 clients (4% of 750 + 3000 + 3000 = 270.00)
        $pmSummary = collect($calc['pm_summaries'])->firstWhere('staff_id', $pm->id);
        $this->assertEquals(270.00, $pmSummary['ussd_commission']);
    }
}
