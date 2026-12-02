<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_providers')) {
            return;
        }

        DB::table('payment_providers')
            ->where('code', 'global_pay')
            ->update([
                'is_active' => false,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('payment_providers')) {
            return;
        }

        DB::table('payment_providers')
            ->where('code', 'global_pay')
            ->update([
                'is_active' => true,
                'updated_at' => now(),
            ]);
    }
};
