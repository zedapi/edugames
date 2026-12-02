<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    private const SEEDED_LIMITS = [
        'plus' => 15,
        'premium' => 25,
        'vip' => 40,
        'team' => 40,
    ];

    private const MONTHLY_LIMITS = [
        'plus' => 25,
        'premium' => 100,
        'vip' => null,
        'team' => 100,
    ];

    public function up(): void
    {
        foreach (self::MONTHLY_LIMITS as $code => $limit) {
            $planId = DB::table('plans')->where('code', $code)->value('id');

            if (! $planId) {
                continue;
            }

            $row = $this->gameSetRow($planId);

            if ($row === null) {
                Log::warning('Paid plan had no game_set feature row; inserting the monthly quota.', ['plan' => $code]);

                DB::table('plan_features')->insert([
                    'plan_id' => $planId,
                    'feature_key' => 'game_set',
                    ...$this->monthlyValues($limit),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                continue;
            }

            if ($this->isMonthly($row, $limit)) {
                continue;
            }

            if (! $this->isSeeded($row, self::SEEDED_LIMITS[$code])) {
                $this->logLeftAlone('up', $code, $row);

                continue;
            }

            DB::table('plan_features')->where('id', $row->id)->update([
                ...$this->monthlyValues($limit),
                'updated_at' => now(),
            ]);
        }

        $this->forgetPlanCache();
    }

    public function down(): void
    {
        foreach (self::MONTHLY_LIMITS as $code => $limit) {
            $planId = DB::table('plans')->where('code', $code)->value('id');
            $row = $planId ? $this->gameSetRow($planId) : null;

            if ($row === null || $this->isSeeded($row, self::SEEDED_LIMITS[$code])) {
                continue;
            }

            if (! $this->isMonthly($row, $limit)) {
                $this->logLeftAlone('down', $code, $row);

                continue;
            }

            DB::table('plan_features')->where('id', $row->id)->update([
                'limit_value' => self::SEEDED_LIMITS[$code],
                'unlimited' => false,
                'period' => 'subscription',
                'updated_at' => now(),
            ]);
        }

        $this->forgetPlanCache();
    }

    /**
     * @return array{limit_value: int|null, unlimited: bool, period: string}
     */
    private function monthlyValues(?int $limit): array
    {
        return $limit === null
            ? ['limit_value' => null, 'unlimited' => true, 'period' => 'subscription']
            : ['limit_value' => $limit, 'unlimited' => false, 'period' => 'monthly'];
    }

    private function isMonthly(object $row, ?int $limit): bool
    {
        $values = $this->monthlyValues($limit);

        return (bool) $row->unlimited === $values['unlimited']
            && ($row->limit_value === null ? null : (int) $row->limit_value) === $values['limit_value']
            && $row->period === $values['period'];
    }

    private function isSeeded(object $row, int $limit): bool
    {
        return ! (bool) $row->unlimited
            && $row->limit_value !== null
            && (int) $row->limit_value === $limit
            && $row->period === 'subscription';
    }

    private function logLeftAlone(string $direction, string $code, object $row): void
    {
        Log::warning('Plan game_set row was edited by hand; leaving it as it is.', [
            'direction' => $direction,
            'plan' => $code,
            'limit_value' => $row->limit_value,
            'unlimited' => (bool) $row->unlimited,
            'period' => $row->period,
        ]);
    }

    private function gameSetRow(mixed $planId): ?object
    {
        return DB::table('plan_features')
            ->where('plan_id', $planId)
            ->where('feature_key', 'game_set')
            ->first();
    }

    private function forgetPlanCache(): void
    {
        rescue(static fn () => Cache::forget('billing.paid_plans'), report: false);
    }
};
