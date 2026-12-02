<?php

namespace App\Console\Commands;

use App\Models\LoginEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneLoginEventsCommand extends Command
{
    private const CHUNK = 1000;

    private const MAX_CHUNKS = 2000;

    protected $signature = 'auth:prune-login-events
        {--chunk=1000}
        {--apply : Delete the rows instead of only reporting them}';

    protected $description = 'Report sign-in history rows past their retention window, and delete them with --apply. Previews by default.';

    /**
     * Bounded deletes: the table takes a row for every attempt, including failures for
     * accounts that do not exist, so one unbounded statement would hold locks across
     * the table the sign-in path writes to.
     */
    public function handle(): int
    {
        $days = max(30, (int) config('edugames.security.login_event_retention_days', 365));
        $cutoff = now()->subDays($days);
        $chunk = max(1, min(5000, (int) ($this->option('chunk') ?: self::CHUNK)));

        if (! $this->option('apply')) {
            $due = LoginEvent::query()->where('created_at', '<', $cutoff)->count();

            $this->info(sprintf('auth.login_events_prune_preview retention_days=%d rows=%d', $days, $due));

            return self::SUCCESS;
        }

        $removed = 0;
        $chunks = 0;

        do {
            $ids = LoginEvent::query()
                ->where('created_at', '<', $cutoff)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $removed += LoginEvent::query()->whereIn('id', $ids)->delete();
            $chunks++;
        } while ($chunks < self::MAX_CHUNKS);

        if ($chunks >= self::MAX_CHUNKS) {
            Log::warning('auth.login_events_prune_capped', ['retention_days' => $days, 'removed' => $removed]);
        }

        Log::info('auth.login_events_pruned', ['retention_days' => $days, 'removed' => $removed]);
        $this->info(sprintf('auth.login_events_pruned retention_days=%d removed=%d', $days, $removed));

        return self::SUCCESS;
    }
}
