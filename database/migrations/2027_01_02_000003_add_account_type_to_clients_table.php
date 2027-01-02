<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('clients') && ! Schema::hasColumn('clients', 'account_type')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->string('account_type', 32)->default('client')->after('is_admin');
            });
        }

        if (! Schema::hasTable('clients')) {
            return;
        }

        // 1. Mark all administrator accounts cleanly and disable customer maintenance billing on them
        DB::table('clients')
            ->where('is_admin', true)
            ->update([
                'account_type' => 'admin',
                'maintenance_enabled' => false,
                'monthly_maintenance_fee' => 0,
            ]);

        // 2. Backfill existing team-invited staff/collaborators who have no standalone customer usage
        if (Schema::hasTable('team_members')) {
            $teamClientIds = DB::table('team_members')->pluck('client_id')->unique()->all();

            foreach ($teamClientIds as $cid) {
                $row = DB::table('clients')->where('id', $cid)->first();
                if (! $row || ! empty($row->is_admin)) {
                    continue;
                }

                $hasCode = ! empty(trim((string) ($row->ussd_code ?? '')));
                $hasBalance = (float) ($row->token_balance ?? 0) > 0;
                $hasUssd = Schema::hasTable('ussd_logs') && DB::table('ussd_logs')->where('client_id', $cid)->exists();
                $hasSms = Schema::hasTable('sms_logs') && DB::table('sms_logs')->where('client_id', $cid)->exists();
                $hasTx = Schema::hasTable('transactions') && DB::table('transactions')->where('client_id', $cid)->exists();

                if (! $hasCode && ! $hasBalance && ! $hasUssd && ! $hasSms && ! $hasTx) {
                    DB::table('clients')
                        ->where('id', $cid)
                        ->update([
                            'account_type' => 'team_member',
                            'maintenance_enabled' => false,
                            'monthly_maintenance_fee' => 0,
                            'kyc_status' => 'approved',
                        ]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('clients') && Schema::hasColumn('clients', 'account_type')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->dropColumn('account_type');
            });
        }
    }
};
