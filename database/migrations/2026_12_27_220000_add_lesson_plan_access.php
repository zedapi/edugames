<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    private const FEATURE = 'lesson';

    private const PLANS = ['plus', 'premium', 'vip', 'team'];

    public function up(): void
    {
        $inserted = [];

        foreach (self::PLANS as $code) {
            $planId = DB::table('plans')->where('code', $code)->value('id');

            if (! $planId) {
                Log::warning('Plan code is unknown to the lesson access migration; skipping it.', ['plan' => $code]);

                continue;
            }

            if (DB::table('plan_features')->where('plan_id', $planId)->where('feature_key', self::FEATURE)->exists()) {
                Log::info('Plan already carries lesson access; leaving it as it is.', ['plan' => $code]);

                continue;
            }

            DB::table('plan_features')->insert([
                'plan_id' => $planId,
                'feature_key' => self::FEATURE,
                'limit_value' => null,
                'unlimited' => true,
                'period' => 'lifetime',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $inserted[] = $code;
        }

        Log::info('Lesson access written.', ['plans' => $inserted]);

        rescue(static fn () => Cache::forget('billing.paid_plans'), report: false);
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
