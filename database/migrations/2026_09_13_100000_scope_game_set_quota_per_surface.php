<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Splits the game_set allowance into one bucket per creation surface for the
     * plans named in plans.scoped_features.
     *
     * Additive. Existing rows take scope '' — the shared pool every paid tier
     * keeps — so the widened unique key admits exactly the rows the narrow one
     * did. down() reverses the schema while no scoped row exists yet; see there
     * for what it deliberately does not reverse.
     *
     * The wider key is created before the narrow one is dropped, and that order
     * is the migration: `feature_usages_user_id_foreign` has no index of its own
     * and rides the narrow unique's leftmost `user_id`, so dropping it first
     * fails on MySQL with errno 150. Creating the wider key first also leaves
     * the table under a uniqueness constraint throughout.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('feature_usages', 'scope')) {
            Schema::table('feature_usages', function (Blueprint $table): void {
                // No AFTER clause: the add stays INSTANT on MySQL 8.0.12+.
                $table->string('scope', 40)->default('');
            });
        }

        $indexes = collect(Schema::getIndexes('feature_usages'))
            ->map(fn (array $index): string => (string) ($index['name'] ?? ''))
            ->all();

        if (! in_array('feature_usage_scope_period_unique', $indexes, true)) {
            Schema::table('feature_usages', function (Blueprint $table): void {
                $table->unique(
                    ['user_id', 'subscription_id', 'feature_key', 'scope', 'period_starts_at'],
                    'feature_usage_scope_period_unique',
                );
            });
        }

        if (in_array('feature_usage_period_unique', $indexes, true)) {
            Schema::table('feature_usages', function (Blueprint $table): void {
                $table->dropUnique('feature_usage_period_unique');
            });
        }

        // Every free-plan game_set row predates scoping, and the 2026-08-08
        // consolidation built each one by renaming a tug_of_war grant, so that is
        // the bucket it belongs in. Left at '' it would sit in the shared pool of
        // a plan that no longer has one. At most one row exists per subscription
        // under the old unique key, so no rename can collide.
        $freePlanId = DB::table('plans')->where('code', 'free')->value('id');

        if ($freePlanId) {
            DB::table('feature_usages')
                ->where('feature_key', 'game_set')
                ->where('scope', '')
                ->whereIn(
                    'subscription_id',
                    DB::table('subscriptions')->select('id')->where('plan_id', $freePlanId),
                )
                ->update(['scope' => 'tug_of_war', 'updated_at' => now()]);
        }

        // Grandfathering, owner decision 2026-09-13: metering has never run in
        // production, so every account active today built its library without a
        // cap. The 2026-08-08 consolidation flagged the paid tiers that were
        // active then; this covers everything still unflagged, free included,
        // and the cap applies from the next activation onward.
        DB::table('subscriptions')
            ->whereIn('status', ['active', 'trialing', 'past_due'])
            ->where('legacy_unlimited_game_sets', false)
            ->where(function ($query): void {
                $query->whereNull('current_period_ends_at')
                    ->orWhere('current_period_ends_at', '>=', now());
            })
            ->update(['legacy_unlimited_game_sets' => true]);
    }

    /**
     * Reverses the schema only, and only while the split has not yet been used.
     *
     * Once metering has written a scoped row, two surfaces hold separate counts
     * under one narrow key, so restoring that key means collapsing them — which
     * deletes metered usage and hands back spent allowances. That is refused
     * rather than guessed at.
     *
     * The grandfathering write is never reversed: the 2026-08-08 consolidation
     * set `legacy_unlimited_game_sets` on its own cohort and nothing records
     * which write set which row, so clearing it here would revoke a grant the
     * owner made then. Leaving it costs an unlimited allowance on accounts that
     * already had one; clearing it wrongly takes one away.
     */
    public function down(): void
    {
        $scoped = DB::table('feature_usages')->where('scope', '!=', '')->count();

        if ($scoped > 0) {
            throw new RuntimeException(
                'Cannot reverse the per-surface game-set quota: '.$scoped.' usage row(s) carry a surface scope. '
                .'Collapsing them back into one bucket would delete metered usage and return spent allowances. '
                .'This migration is reversible only before the first scoped row is written.'
            );
        }

        $indexes = collect(Schema::getIndexes('feature_usages'))
            ->map(fn (array $index): string => (string) ($index['name'] ?? ''))
            ->all();

        // The narrow key is restored before the wide one is dropped, for the same
        // reason up() creates them in the opposite order: the foreign key rides the
        // leftmost `user_id` of whichever unique exists, and the table never sits
        // without a uniqueness constraint.
        if (! in_array('feature_usage_period_unique', $indexes, true)) {
            Schema::table('feature_usages', function (Blueprint $table): void {
                $table->unique(
                    ['user_id', 'subscription_id', 'feature_key', 'period_starts_at'],
                    'feature_usage_period_unique',
                );
            });
        }

        if (in_array('feature_usage_scope_period_unique', $indexes, true)) {
            Schema::table('feature_usages', function (Blueprint $table): void {
                $table->dropUnique('feature_usage_scope_period_unique');
            });
        }

        if (Schema::hasColumn('feature_usages', 'scope')) {
            Schema::table('feature_usages', function (Blueprint $table): void {
                $table->dropColumn('scope');
            });
        }
    }
};
