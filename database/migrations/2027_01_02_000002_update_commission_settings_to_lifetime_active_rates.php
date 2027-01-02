<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('commission_settings')) {
            return;
        }

        // Reduced lifetime active-only sales commission policy (no Post-Trail step-down):
        // M1 Maint = 10%, Recurring Maint = 3%, USSD Net Margin = 5%, SMS Net Margin = 3%, Post-Trail = 100%
        DB::table('commission_settings')->update([
            'sales_month1_maintenance_pct' => 10.00,
            'sales_recurring_maintenance_pct' => 3.00,
            'sales_ussd_margin_pct' => 5.00,
            'sales_sms_margin_pct' => 3.00,
            'sales_trail_months' => 12,
            'sales_post_trail_factor' => 100.00,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('commission_settings')) {
            return;
        }

        DB::table('commission_settings')->update([
            'sales_month1_maintenance_pct' => 15.00,
            'sales_recurring_maintenance_pct' => 5.00,
            'sales_ussd_margin_pct' => 8.00,
            'sales_sms_margin_pct' => 5.00,
            'sales_trail_months' => 12,
            'sales_post_trail_factor' => 50.00,
            'updated_at' => now(),
        ]);
    }
};
