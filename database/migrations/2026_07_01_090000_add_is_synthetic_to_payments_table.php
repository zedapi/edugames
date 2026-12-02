<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->boolean('is_synthetic')->default(false);
        });

        $adminGrantProviderId = DB::table('payment_providers')
            ->where('code', 'admin_grant')
            ->value('id');

        if ($adminGrantProviderId === null) {
            return;
        }

        DB::table('payments')
            ->where('provider_id', $adminGrantProviderId)
            ->where(function ($query): void {
                $query->whereNull('amount_minor')
                    ->orWhere('amount_minor', '<=', 0);
            })
            ->update(['is_synthetic' => true]);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn('is_synthetic');
        });
    }
};
