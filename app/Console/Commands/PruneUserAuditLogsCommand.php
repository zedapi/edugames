<?php

namespace App\Console\Commands;

use App\Models\UserAuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneUserAuditLogsCommand extends Command
{
    private const CHUNK = 1000;

    private const MAX_CHUNKS = 2000;

    protected $signature = 'audit:prune-user-logs
        {--chunk=1000}
        {--apply : Delete the rows instead of only reporting them}';

    protected $description = 'Report user action audit rows past their retention window, and delete them with --apply. Previews by default.';

    /**
     * Bounded deletes: one unbounded statement holds row locks across a table every
     * audited request writes to. The loop is capped so a clock change or a mis-set
     * window cannot turn one run into an unbounded sweep.
     */
    public function handle(): int
    {
        $days = max(30, (int) config('edugames.security.audit_log_retention_days', 730));
        $cutoff = now()->subDays($days);
        $chunk = max(1, min(5000, (int) ($this->option('chunk') ?: self::CHUNK)));

        if (! $this->option('apply')) {
            $due = UserAuditLog::query()->where('created_at', '<', $cutoff)->count();

            $this->info(sprintf('audit.user_logs_prune_preview retention_days=%d rows=%d', $days, $due));

            return self::SUCCESS;
        }

        $removed = 0;
        $chunks = 0;

        do {
            $ids = UserAuditLog::query()
                ->where('created_at', '<', $cutoff)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $removed += UserAuditLog::query()->whereIn('id', $ids)->delete();
            $chunks++;
        } while ($chunks < self::MAX_CHUNKS);

        if ($chunks >= self::MAX_CHUNKS) {
            Log::warning('audit.user_logs_prune_capped', ['retention_days' => $days, 'removed' => $removed]);
        }

        Log::info('audit.user_logs_pruned', ['retention_days' => $days, 'removed' => $removed]);
        $this->info(sprintf('audit.user_logs_pruned retention_days=%d removed=%d', $days, $removed));

        return self::SUCCESS;
    }
}
