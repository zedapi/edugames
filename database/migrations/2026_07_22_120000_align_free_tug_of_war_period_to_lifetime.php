<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The free-tier tug-of-war allowance is a one-time lifetime grant in
     * PlansSeeder, but live data drifted to period='month' (a free user could
     * create a new set every month). This realigns the row to 'lifetime'.
     * Existing feature_usages rows are unaffected: free subscriptions have not
     * rolled, so their lifetime anchor (starts_at) equals the current
     * period_starts_at the usage rows already key on, so no count is reset.
     */
    public function up(): void
    {
        $freePlanId = DB::table('plans')->where('code', 'free')->value('id');

        if (! $freePlanId) {
            return;
        }

        DB::table('plan_features')
            ->where('plan_id', $freePlanId)
            ->where('feature_key', 'tug_of_war')
            ->where('unlimited', false)
            ->where('period', '!=', 'lifetime')
            ->update([
                'period' => 'lifetime',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Intentionally not reverted: 'month' was a data drift bug, so rolling
        // back must not re-break the free-tier allowance.
    }
};
