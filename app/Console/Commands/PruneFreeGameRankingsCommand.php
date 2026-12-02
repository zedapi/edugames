<?php

namespace App\Console\Commands;

use App\Models\FreeGameRanking;
use App\Services\Games\FreeGameLeaderboardService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneFreeGameRankingsCommand extends Command
{
    protected $signature = 'free-games:prune-rankings {--apply : Delete the rows instead of only reporting them}';

    protected $description = 'Remove guest free-game ranking rows past the retention window and drop them from the served leaderboard. Previews by default.';

    public function handle(FreeGameLeaderboardService $leaderboards): int
    {
        $days = max(1, (int) config('games.free_game_rankings.guest_retention_days', 365));
        $cutoff = now()->subDays($days);
        $apply = (bool) $this->option('apply');

        // A row bound to an account is removed with that account; only the browser-bound guest
        // rows have no other owner and therefore need this window.
        $stale = FreeGameRanking::query()
            ->whereNull('user_id')
            ->where('updated_at', '<', $cutoff);

        if (! $apply) {
            $this->info(sprintf(
                'free_games.rankings.prune_preview retention_days=%d rows=%d',
                $days,
                $stale->count(),
            ));

            return self::SUCCESS;
        }

        $removed = 0;

        $stale->orderBy('id')->chunkById(500, function ($rows) use ($leaderboards, &$removed): void {
            foreach ($rows as $row) {
                $leaderboards->forgetLeaderboardEntry((string) $row->game_slug, (string) $row->identity_key);
            }

            $removed += FreeGameRanking::query()->whereIn('id', $rows->pluck('id'))->delete();
        });

        $this->info("free_games.rankings.pruned retention_days={$days} rows={$removed}");

        if ($removed > 0) {
            Log::info('free_games.rankings.pruned', [
                'retention_days' => $days,
                'rows' => $removed,
            ]);
        }

        return self::SUCCESS;
    }
}
