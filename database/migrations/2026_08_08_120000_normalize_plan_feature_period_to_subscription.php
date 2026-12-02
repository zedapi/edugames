<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * MaterialUsageService::usageRecord() branches only on 'lifetime': every
     * other period anchors the usage bucket on the subscription's current
     * period, never on a calendar month. Live rows drifted across 'month',
     * 'monthly' and 'day' while all three behaved identically, and 'day' was
     * never implemented at all. Normalize them to the one value that describes
     * the real behaviour so the admin plan editor cannot show a stale option.
     */
    public function up(): void
    {
        DB::table('plan_features')
            ->where('period', '!=', 'subscription')
            ->where('period', '!=', 'lifetime')
            ->update([
                'period' => 'subscription',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Intentionally not reverted: the previous values were heterogeneous
        // aliases for the same behaviour, so there is nothing to restore.
    }
};
