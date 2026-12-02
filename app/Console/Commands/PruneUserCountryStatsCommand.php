<?php

namespace App\Console\Commands;

use App\Models\DailyUserCountryStat;
use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneUserCountryStatsCommand extends Command
{
    private const CHUNK = 1000;

    private const MAX_CHUNKS = 2000;

    protected $signature = 'analytics:prune-user-country-stats {--apply : Delete the rows instead of reporting them}';

    protected $description = 'Drop per-user daily country rows past their retention window (D-5); the per-day aggregate is kept.';

    public function handle(DailyAnalyticsService $analytics): int
    {
        $days = $analytics->userCountryRetentionDays();
        $cutoff = now()->startOfDay()->subDays($days);
        $expired = DailyUserCountryStat::query()->where('stat_date', '<', $cutoff);

        if (! $this->option('apply')) {
            $count = (clone $expired)->count();
            $this->info(sprintf('analytics.user_country_prune_preview retention_days=%d cutoff=%s rows=%d', $days, $cutoff->toDateString(), $count));

            return self::SUCCESS;
        }

        $removed = 0;
        $chunks = 0;

        do {
            $ids = (clone $expired)->orderBy('id')->limit(self::CHUNK)->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $removed += DailyUserCountryStat::query()->whereIn('id', $ids)->delete();
            $chunks++;
        } while ($chunks < self::MAX_CHUNKS);

        if ($chunks >= self::MAX_CHUNKS) {
            Log::warning('analytics.user_country_prune_capped', ['retention_days' => $days, 'removed' => $removed]);
        }

        Log::info('analytics.user_country_pruned', ['retention_days' => $days, 'removed' => $removed]);
        $this->info(sprintf('analytics.user_country_pruned retention_days=%d removed=%d', $days, $removed));

        return self::SUCCESS;
    }
}
