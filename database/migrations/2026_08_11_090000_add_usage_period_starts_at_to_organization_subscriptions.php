<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('organization_subscriptions', 'usage_period_starts_at')) {
            return;
        }

        Schema::table('organization_subscriptions', function (Blueprint $table): void {
            $table->timestamp('usage_period_starts_at')->nullable()->after('current_period_starts_at');
        });

        DB::table('organization_subscriptions')
            ->whereNull('usage_period_starts_at')
            ->update(['usage_period_starts_at' => DB::raw('current_period_starts_at')]);
    }

    public function down(): void
    {
        throw new RuntimeException('The licence usage-anchor migration is forward-only and cannot be rolled back.');
    }
};
