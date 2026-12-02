<?php

namespace App\Console\Commands;

use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PruneOnlineGameHistoryCommand extends Command
{
    private const CHUNK = 1000;

    private const MAX_CHUNKS = 2000;

    // A re-used room code keeps its original created_at (the writer's upsert never updates
    // it) while last_activity_at moves forward, so liveness is the later of the two. Spelled
    // as two sargable branches rather than COALESCE so idx_ogrm_last_activity serves both.
    // Results are immutable once written, so created_at is exact there.
    private const TABLES = [
        'online_game_rooms' => '(last_activity_at < ? OR (last_activity_at IS NULL AND created_at < ?))',
        'online_game_results' => 'created_at < ?',
    ];

    protected $signature = 'games:prune-online-history
        {--chunk=1000 : Rows deleted per statement, clamped to 1..5000}
        {--apply : Delete the rows instead of only counting them}
        {--override-gate : Bypass the ONLINE_GAME_HISTORY_PRUNE_ENABLED gate}';

    protected $description = 'Report online tug-of-war room and result rows past their retention window, and delete them with --apply. Previews by default.';

    public function handle(): int
    {
        $configured = (int) config('games.online_history.retention_days', 90);
        $days = $configured > 0 ? max(30, $configured) : 90;
        $cutoff = now()->subDays($days);
        $chunk = max(1, min(5000, (int) ($this->option('chunk') ?: self::CHUNK)));
        $apply = (bool) $this->option('apply');
        $gateOpen = (bool) $this->option('override-gate')
            || (bool) config('games.online_history.prune_enabled', false);

        // The gate only guards the delete: counting is read-only and always allowed.
        if ($apply && ! $gateOpen) {
            $this->components->warn('ONLINE_GAME_HISTORY_PRUNE_ENABLED is false; counting only. Pass --override-gate to delete.');

            $apply = false;
        }

        foreach (self::TABLES as $table => $predicate) {
            if (! Schema::hasTable($table)) {
                $this->components->warn("Table [{$table}] is absent; nothing to prune.");

                continue;
            }

            if (! $apply) {
                $this->info(sprintf(
                    'games.online_history_prune_preview table=%s retention_days=%d rows=%d',
                    $table,
                    $days,
                    $this->staleRows($table, $predicate, $cutoff)->count(),
                ));

                continue;
            }

            $removed = $this->pruneTable($table, $predicate, $cutoff, $chunk, $days);

            Log::info('games.online_history_pruned', [
                'table' => $table,
                'retention_days' => $days,
                'removed' => $removed,
            ]);

            $this->info(sprintf(
                'games.online_history_pruned table=%s retention_days=%d removed=%d',
                $table,
                $days,
                $removed,
            ));
        }

        return self::SUCCESS;
    }

    /**
     * Bounded deletes: one unbounded statement holds row locks across a table the realtime
     * server writes on every match. The loop is capped so a clock change or a mis-set
     * window cannot turn one run into an unbounded sweep.
     */
    private function pruneTable(string $table, string $predicate, CarbonInterface $cutoff, int $chunk, int $days): int
    {
        $removed = 0;
        $chunks = 0;

        do {
            $ids = $this->staleRows($table, $predicate, $cutoff)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            // Re-asserted on the delete: the writer's upsert can revive one of these rows
            // between the probe and the delete, and a stale id list must not outvote it.
            $removed += $this->staleRows($table, $predicate, $cutoff)
                ->whereIn('id', $ids)
                ->delete();
            $chunks++;

            if ($ids->count() < $chunk) {
                break;
            }
        } while ($chunks < self::MAX_CHUNKS);

        if ($chunks >= self::MAX_CHUNKS) {
            Log::warning('games.online_history_prune_capped', [
                'table' => $table,
                'retention_days' => $days,
                'removed' => $removed,
            ]);
        }

        return $removed;
    }

    private function staleRows(string $table, string $predicate, CarbonInterface $cutoff): Builder
    {
        return DB::table($table)->whereRaw(
            $predicate,
            array_fill(0, substr_count($predicate, '?'), $cutoff->toDateTimeString()),
        );
    }
}
