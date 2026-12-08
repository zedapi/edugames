<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    private const FEATURE = 'presentation';

    /** Owner decision 2026-12-08 (OD-P1): FREE one lifetime trial, paid monthly, GIFT per subscription. */
    private const ALLOWANCES = [
        'free' => ['limit' => 1, 'period' => 'lifetime'],
        'plus' => ['limit' => 3, 'period' => 'monthly'],
        'premium' => ['limit' => 8, 'period' => 'monthly'],
        'vip' => ['limit' => 25, 'period' => 'monthly'],
        'team' => ['limit' => 25, 'period' => 'monthly'],
        'gift' => ['limit' => 3, 'period' => 'subscription'],
    ];

    public function up(): void
    {
        $inserted = [];

        foreach (self::ALLOWANCES as $code => $allowance) {
            $planId = DB::table('plans')->where('code', $code)->value('id');

            if (! $planId) {
                Log::warning('Plan code is unknown to the presentation allowance migration; skipping it.', ['plan' => $code]);

                continue;
            }

            if ($this->row($planId) !== null) {
                Log::info('Plan already carries a presentation allowance; leaving it as it is.', ['plan' => $code]);

                continue;
            }

            DB::table('plan_features')->insert([
                'plan_id' => $planId,
                'feature_key' => self::FEATURE,
                'limit_value' => $allowance['limit'],
                'unlimited' => false,
                'period' => $allowance['period'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $inserted[] = $code;
        }

        Log::info('Presentation allowance written.', ['plans' => $inserted]);

        $this->forgetPlanCache();
    }

    /**
     * Removes only what `up()` could have inserted: a row still carrying the seeded
     * numbers. A row edited by hand after the migration ran is left alone.
     */
    public function down(): void
    {
        foreach (self::ALLOWANCES as $code => $allowance) {
            $planId = DB::table('plans')->where('code', $code)->value('id');
            $row = $planId ? $this->row($planId) : null;

            if ($row === null) {
                continue;
            }

            $isSeeded = ! (bool) $row->unlimited
                && $row->limit_value !== null
                && (int) $row->limit_value === $allowance['limit']
                && $row->period === $allowance['period'];

            if (! $isSeeded) {
                Log::warning('Presentation allowance was edited by hand; leaving it as it is.', [
                    'plan' => $code,
                    'limit_value' => $row->limit_value,
                    'unlimited' => (bool) $row->unlimited,
                    'period' => $row->period,
                ]);

                continue;
            }

            DB::table('plan_features')->where('id', $row->id)->delete();
        }

        $this->forgetPlanCache();
    }

    private function row(mixed $planId): ?object
    {
        return DB::table('plan_features')
            ->where('plan_id', $planId)
            ->where('feature_key', self::FEATURE)
            ->first();
    }

    private function forgetPlanCache(): void
    {
        rescue(static fn () => Cache::forget('billing.paid_plans'), report: false);
    }
};
