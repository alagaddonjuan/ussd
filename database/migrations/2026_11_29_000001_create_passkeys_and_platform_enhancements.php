<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('passkey_credentials')) {
            Schema::create('passkey_credentials', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('client_id');
                $table->char('credential_hash', 64)->unique();
                $table->text('credential_id');
                $table->text('public_key_pem');
                $table->integer('cose_alg')->default(-7);
                $table->unsignedBigInteger('sign_count')->default(0);
                $table->text('transports')->nullable();
                $table->string('device_name', 120)->default('Passkey Device');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('client_id')
                    ->references('id')
                    ->on('clients')
                    ->onDelete('cascade');
            });
        }

        if (Schema::hasTable('api_keys')) {
            Schema::table('api_keys', function (Blueprint $table) {
                if (! Schema::hasColumn('api_keys', 'rate_limit_per_min')) {
                    $table->unsignedInteger('rate_limit_per_min')->nullable()->default(60);
                }
                if (! Schema::hasColumn('api_keys', 'scopes')) {
                    $table->string('scopes', 255)->nullable();
                }
                if (! Schema::hasColumn('api_keys', 'last_used_at')) {
                    $table->timestamp('last_used_at')->nullable();
                }
                if (! Schema::hasColumn('api_keys', 'last_used_ip')) {
                    $table->string('last_used_ip', 45)->nullable();
                }
            });
        }

        if (! Schema::hasTable('api_request_logs')) {
            Schema::create('api_request_logs', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('client_id');
                $table->unsignedInteger('api_key_id')->nullable();
                $table->string('endpoint', 120);
                $table->string('ip_address', 45)->nullable();
                $table->unsignedSmallInteger('status_code')->default(200);
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('client_id')
                    ->references('id')
                    ->on('clients')
                    ->onDelete('cascade');
                $table->foreign('api_key_id')
                    ->references('id')
                    ->on('api_keys')
                    ->nullOnDelete();
                $table->index(['client_id', 'id'], 'api_req_client_id_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('api_request_logs');

        if (Schema::hasTable('api_keys')) {
            Schema::table('api_keys', function (Blueprint $table) {
                foreach (['rate_limit_per_min', 'scopes', 'last_used_at', 'last_used_ip'] as $col) {
                    if (Schema::hasColumn('api_keys', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('passkey_credentials');
    }
};
