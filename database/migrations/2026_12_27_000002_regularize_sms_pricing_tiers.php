<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_prices')) {
            return;
        }

        // Base AT SMS wholesale cost = ₦5.80 + 10% customer markup = ₦6.38 across all plans
        DB::table('service_prices')
            ->where('service_name', 'SMS')
            ->update(['price' => 6.38]);
    }

    public function down(): void
    {
        // Pricing regularization is non-destructive; restore previous default if rolled back.
        if (Schema::hasTable('service_prices')) {
            DB::table('service_prices')
                ->where('service_name', 'SMS')
                ->where('price', 6.38)
                ->update(['price' => 2.50]);
        }
    }
};
