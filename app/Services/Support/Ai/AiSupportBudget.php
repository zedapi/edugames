<?php

namespace App\Services\Support\Ai;

use App\Models\AiSupportDailyUsage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiSupportBudget
{
    public function today(): string
    {
        return Carbon::now(AiSupportConfig::timezone())->toDateString();
    }

    /**
     * Open (AI refused) when today's spend reached the budget, when the budget is not a
     * positive number, or when the counter cannot be read. A day with no row yet has
     * spent nothing.
     */
    public function isOpen(): bool
    {
        $budget = AiSupportConfig::dailyBudgetMicros();

        if ($budget <= 0) {
            return true;
        }

        try {
            $spent = AiSupportDailyUsage::query()->whereKey($this->today())->value('cost_usd_micros');
        } catch (Throwable) {
            return true;
        }

        return (int) ($spent ?? 0) >= $budget;
    }

    public function record(int $costMicros): void
    {
        $day = $this->today();
        $now = now();

        $cost = max(0, $costMicros);

        DB::table('ai_support_daily_usage')->upsert(
            [['day' => $day, 'cost_usd_micros' => $cost, 'runs' => 1, 'created_at' => $now, 'updated_at' => $now]],
            ['day'],
            [
                'cost_usd_micros' => DB::raw('cost_usd_micros + '.$cost),
                'runs' => DB::raw('runs + 1'),
                'updated_at' => $now,
            ],
        );
    }

    /**
     * True for exactly one caller per day: the conditional update is the claim.
     */
    public function claimAlert(): bool
    {
        try {
            return DB::table('ai_support_daily_usage')
                ->where('day', $this->today())
                ->whereNull('breaker_alerted_at')
                ->update(['breaker_alerted_at' => now()]) === 1;
        } catch (Throwable $exception) {
            Log::warning('ai_support.breaker_alert_claim_failed', ['error' => $exception::class]);

            return false;
        }
    }
}
