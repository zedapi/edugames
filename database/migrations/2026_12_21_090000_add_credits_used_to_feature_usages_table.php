<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which pool a consume drew from, recorded on the bucket it was metered in. Inferring it from
 * the counters is unsound: `used_count` resets each period while `feature_credits.consumed`
 * never does, so a credit spent in an earlier period makes a plan unit taken at the limit look
 * like a credit, and the rollback refunds the wrong pool.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('feature_usages', 'credits_used')) {
            return;
        }

        Schema::table('feature_usages', function (Blueprint $table): void {
            $table->unsignedInteger('credits_used')->default(0)->after('used_count');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
