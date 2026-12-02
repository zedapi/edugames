<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `2026_08_11_090000` guards its whole body on `hasColumn`, so an ALTER that
     * succeeded and a backfill that then failed leaves the migration unrecorded and
     * every re-run returning at the guard — the column exists, the anchor is null, and
     * nothing ever fills it. This carries the backfill alone, guarded on the data
     * rather than on the column, and chunked so it never takes one long write lock.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('organization_subscriptions', 'usage_period_starts_at')) {
            return;
        }

        do {
            $filled = DB::table('organization_subscriptions')
                ->whereNull('usage_period_starts_at')
                ->whereNotNull('current_period_starts_at')
                ->limit(500)
                ->update(['usage_period_starts_at' => DB::raw('current_period_starts_at')]);
        } while ($filled > 0);
    }

    public function down(): void
    {
        throw new RuntimeException('The licence usage-anchor backfill is forward-only and cannot be rolled back.');
    }
};
