<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('payments')
            ->select('provider_id', 'external_transaction_id')
            ->whereNotNull('provider_id')
            ->whereNotNull('external_transaction_id')
            ->groupBy('provider_id', 'external_transaction_id')
            ->havingRaw('count(*) > 1')
            ->limit(1)
            ->exists();

        if ($duplicates) {
            throw new \RuntimeException(
                'Cannot add payments_provider_external_unique: duplicate (provider_id, external_transaction_id) rows exist. Resolve them before re-running this migration.'
            );
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->softDeletes();
            $table->unique(['provider_id', 'external_transaction_id'], 'payments_provider_external_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropUnique('payments_provider_external_unique');
            $table->dropSoftDeletes();
        });
    }
};
