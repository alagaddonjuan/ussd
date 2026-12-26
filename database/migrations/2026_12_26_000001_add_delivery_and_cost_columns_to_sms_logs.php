<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sms_logs')) {
            return;
        }

        Schema::table('sms_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('sms_logs', 'message_id')) {
                $table->string('message_id', 120)->nullable()->index();
            }
            if (! Schema::hasColumn('sms_logs', 'sms_type')) {
                $table->string('sms_type', 30)->nullable()->default('transactional');
            }
            if (! Schema::hasColumn('sms_logs', 'upstream_cost')) {
                $table->decimal('upstream_cost', 10, 4)->nullable()->default(0);
            }
            if (! Schema::hasColumn('sms_logs', 'network_code')) {
                $table->string('network_code', 50)->nullable();
            }
            if (! Schema::hasColumn('sms_logs', 'failure_reason')) {
                $table->string('failure_reason', 255)->nullable();
            }
            if (! Schema::hasColumn('sms_logs', 'delivered_at')) {
                $table->timestamp('delivered_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('sms_logs')) {
            return;
        }

        Schema::table('sms_logs', function (Blueprint $table) {
            foreach (['message_id', 'sms_type', 'upstream_cost', 'network_code', 'failure_reason', 'delivered_at'] as $col) {
                if (Schema::hasColumn('sms_logs', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
