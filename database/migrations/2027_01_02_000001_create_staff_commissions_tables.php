<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('staff_members')) {
            Schema::create('staff_members', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('email')->nullable();
                $table->string('phone')->nullable();
                $table->string('role', 32)->default('sales_rep'); // sales_rep | product_manager
                $table->decimal('base_salary', 12, 2)->default(0);
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('commission_settings')) {
            Schema::create('commission_settings', function (Blueprint $table) {
                $table->id();
                $table->decimal('sales_month1_maintenance_pct', 5, 2)->default(15.00);
                $table->decimal('sales_recurring_maintenance_pct', 5, 2)->default(5.00);
                $table->decimal('sales_ussd_margin_pct', 5, 2)->default(8.00);
                $table->decimal('sales_sms_margin_pct', 5, 2)->default(5.00);
                $table->unsignedSmallInteger('sales_trail_months')->default(12);
                $table->decimal('sales_post_trail_factor', 5, 2)->default(50.00);
                $table->unsignedSmallInteger('sales_quarterly_threshold')->default(3);
                $table->decimal('sales_quarterly_bonus', 12, 2)->default(50000.00);
                $table->decimal('pm_ussd_margin_pct', 5, 2)->default(4.00);
                $table->decimal('pm_maintenance_pct', 5, 2)->default(2.50);
                $table->decimal('pm_sms_margin_pct', 5, 2)->default(0.00);
                $table->decimal('pm_go_live_bonus', 12, 2)->default(10000.00);
                $table->decimal('pm_sla_penalty_pct', 5, 2)->default(25.00);
                $table->boolean('only_reconciled_ussd')->default(false);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });

            DB::table('commission_settings')->insert([
                'sales_month1_maintenance_pct' => 15.00,
                'sales_recurring_maintenance_pct' => 5.00,
                'sales_ussd_margin_pct' => 8.00,
                'sales_sms_margin_pct' => 5.00,
                'sales_trail_months' => 12,
                'sales_post_trail_factor' => 50.00,
                'sales_quarterly_threshold' => 3,
                'sales_quarterly_bonus' => 50000.00,
                'pm_ussd_margin_pct' => 4.00,
                'pm_maintenance_pct' => 2.50,
                'pm_sms_margin_pct' => 0.00,
                'pm_go_live_bonus' => 10000.00,
                'pm_sla_penalty_pct' => 25.00,
                'only_reconciled_ussd' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Clean up any partial table left behind if a prior failed migration interrupted before commission_payouts was created
        if (Schema::hasTable('maintenance_payments') && ! Schema::hasTable('commission_payouts')) {
            Schema::dropIfExists('maintenance_payments');
        }

        if (! Schema::hasTable('maintenance_payments')) {
            Schema::create('maintenance_payments', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('client_id');
                $table->string('period_month', 16)->index(); // YYYY-MM
                $table->decimal('amount', 12, 2);
                $table->string('source', 32)->default('perfex'); // perfex | transfer
                $table->string('reference')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->foreign('client_id')->references('id')->on('clients')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('commission_payouts')) {
            Schema::create('commission_payouts', function (Blueprint $table) {
                $table->id();
                $table->string('period_month', 24)->index(); // e.g. 2027-01
                $table->foreignId('staff_member_id')->constrained('staff_members')->cascadeOnDelete();
                $table->string('role', 32);
                $table->string('staff_name');
                $table->decimal('base_salary', 12, 2)->default(0);
                $table->decimal('maintenance_commission', 12, 2)->default(0);
                $table->decimal('ussd_commission', 12, 2)->default(0);
                $table->decimal('sms_commission', 12, 2)->default(0);
                $table->decimal('bonus_amount', 12, 2)->default(0);
                $table->decimal('sla_deduction', 12, 2)->default(0);
                $table->decimal('total_payout', 12, 2)->default(0);
                $table->unsignedInteger('active_clients_count')->default(0);
                $table->decimal('q4_retained_profit', 12, 2)->default(0);
                $table->string('status', 24)->default('approved'); // approved | paid | void
                $table->longText('calculation_snapshot')->nullable();
                $table->string('reference_note')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();
            });
        }

        Schema::table('clients', function (Blueprint $table) {
            if (! Schema::hasColumn('clients', 'sales_rep_id')) {
                $table->unsignedBigInteger('sales_rep_id')->nullable()->after('pricing_tier_id');
            }
            if (! Schema::hasColumn('clients', 'product_manager_id')) {
                $table->unsignedBigInteger('product_manager_id')->nullable()->after('sales_rep_id');
            }
            if (! Schema::hasColumn('clients', 'go_live_at')) {
                $table->timestamp('go_live_at')->nullable()->after('product_manager_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            foreach (['sales_rep_id', 'product_manager_id', 'go_live_at'] as $col) {
                if (Schema::hasColumn('clients', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::dropIfExists('commission_payouts');
        Schema::dropIfExists('maintenance_payments');
        Schema::dropIfExists('commission_settings');
        Schema::dropIfExists('staff_members');
    }
};
