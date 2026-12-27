<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('scheduled_sms')) {
            Schema::create('scheduled_sms', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('client_id');
                $table->unsignedInteger('created_by')->nullable();
                $table->string('sender_id', 32);
                $table->string('sms_type', 30)->default('transactional');
                $table->longText('recipients_json');
                $table->unsignedInteger('recipient_count')->default(1);
                $table->text('message');
                $table->decimal('unit_cost', 10, 2)->default(0);
                $table->decimal('reserved_cost', 12, 2)->default(0);
                $table->string('timezone', 64)->default('Africa/Lagos');
                $table->timestamp('scheduled_at')->index();
                $table->string('status', 30)->default('Scheduled')->index();
                $table->unsignedInteger('sent_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);
                $table->string('error_summary', 255)->nullable();
                $table->timestamp('dispatched_at')->nullable();
                $table->timestamp('created_at')->nullable()->useCurrent();

                $table->foreign('client_id')->references('id')->on('clients')->cascadeOnDelete();
                $table->foreign('created_by')->references('id')->on('clients')->nullOnDelete();
            });
        }

        if (Schema::hasTable('sms_logs') && ! Schema::hasColumn('sms_logs', 'scheduled_sms_id')) {
            Schema::table('sms_logs', function (Blueprint $table) {
                $table->unsignedInteger('scheduled_sms_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sms_logs') && Schema::hasColumn('sms_logs', 'scheduled_sms_id')) {
            Schema::table('sms_logs', function (Blueprint $table) {
                $table->dropColumn('scheduled_sms_id');
            });
        }

        Schema::dropIfExists('scheduled_sms');
    }
};
