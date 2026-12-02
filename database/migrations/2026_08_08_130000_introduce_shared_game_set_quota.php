<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Replaces the tug-of-war-only allowance with one shared game_set quota
     * covering every set-creating game and online-quiz subjects.
     *
     * Additive and idempotent: plan_features rows are upserted, the existing
     * tug_of_war usage is renamed rather than dropped (both keys are lifetime
     * anchored on subscriptions.starts_at, so the bucket identity is unchanged),
     * and paid subscriptions active at migration time are flagged exempt so a
     * customer who bought unlimited set creation keeps it for that period.
     */
    private const LADDER = [
        'free' => ['limit' => 1, 'period' => 'lifetime'],
        'plus' => ['limit' => 15, 'period' => 'subscription'],
        'premium' => ['limit' => 25, 'period' => 'subscription'],
        'vip' => ['limit' => 40, 'period' => 'subscription'],
        'gift' => ['limit' => 10, 'period' => 'subscription'],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('subscriptions', 'legacy_unlimited_game_sets')) {
            Schema::table('subscriptions', function (Blueprint $table): void {
                $table->boolean('legacy_unlimited_game_sets')->default(false)->after('source');
            });
        }

        $freePlanId = DB::table('plans')->where('code', 'free')->value('id');

        DB::table('feature_usages')
            ->where('feature_key', 'tug_of_war')
            ->update(['feature_key' => 'game_set', 'updated_at' => now()]);

        DB::table('plan_features')->where('feature_key', 'tug_of_war')->delete();

        foreach (self::LADDER as $code => $row) {
            $planId = DB::table('plans')->where('code', $code)->value('id');

            if (! $planId) {
                continue;
            }

            $query = DB::table('plan_features')
                ->where('plan_id', $planId)
                ->where('feature_key', 'game_set');

            $values = [
                'limit_value' => $row['limit'],
                'unlimited' => false,
                'period' => $row['period'],
                'updated_at' => now(),
            ];

            if ($query->exists()) {
                $query->update($values);

                continue;
            }

            DB::table('plan_features')->insert([
                'plan_id' => $planId,
                'feature_key' => 'game_set',
                'created_at' => now(),
                ...$values,
            ]);
        }

        // Grandfathering: unlimited set creation was part of what these customers
        // bought, so the cap only applies from their next activation onward.
        DB::table('subscriptions')
            ->whereIn('status', ['active', 'trialing', 'past_due'])
            ->when($freePlanId, fn ($query) => $query->where('plan_id', '!=', $freePlanId))
            ->where(function ($query): void {
                $query->whereNull('current_period_ends_at')
                    ->orWhere('current_period_ends_at', '>=', now());
            })
            ->update(['legacy_unlimited_game_sets' => true]);
    }

    public function down(): void
    {
        DB::table('feature_usages')
            ->where('feature_key', 'game_set')
            ->update(['feature_key' => 'tug_of_war', 'updated_at' => now()]);

        DB::table('plan_features')->where('feature_key', 'game_set')->delete();

        $freePlanId = DB::table('plans')->where('code', 'free')->value('id');

        if ($freePlanId) {
            DB::table('plan_features')->insert([
                'plan_id' => $freePlanId,
                'feature_key' => 'tug_of_war',
                'limit_value' => 1,
                'unlimited' => false,
                'period' => 'lifetime',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (Schema::hasColumn('subscriptions', 'legacy_unlimited_game_sets')) {
            Schema::table('subscriptions', function (Blueprint $table): void {
                $table->dropColumn('legacy_unlimited_game_sets');
            });
        }
    }
};
