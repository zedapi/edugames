<?php

namespace App\Console\Commands;

use App\Models\EmailSuppression;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneEmailSuppressionsCommand extends Command
{
    private const CHUNK = 500;

    private const MAX_CHUNKS = 2000;

    protected $signature = 'notifications:prune-email-suppressions {--chunk=500}';

    protected $description = 'Drop e-mail suppression records past their retention window.';

    public function handle(): int
    {
        $days = max(30, (int) config('edugames.notifications.email.suppression_retention_days', 730));
        $cutoff = now()->subDays($days);
        $chunk = max(1, min(5000, (int) ($this->option('chunk') ?: self::CHUNK)));

        // Bounded deletes: one unbounded statement holds row locks across the whole
        // table while the feedback webhook writes it. The loop is capped so a clock
        // change or a mis-set window cannot turn one run into an unbounded sweep.
        $removed = 0;
        $chunks = 0;

        do {
            $ids = EmailSuppression::query()
                ->where('suppressed_at', '<', $cutoff)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $removed += EmailSuppression::query()->whereIn('id', $ids)->delete();
            $chunks++;
        } while ($chunks < self::MAX_CHUNKS);

        if ($chunks >= self::MAX_CHUNKS) {
            Log::warning('notifications.email.suppressions_prune_capped', [
                'retention_days' => $days,
                'removed' => $removed,
            ]);
        }

        // Counts only: the table holds hashed addresses and nothing in it may
        // reach a log line even in hashed form.
        Log::info('notifications.email.suppressions_pruned', [
            'retention_days' => $days,
            'removed' => $removed,
        ]);

        $this->info(sprintf('notifications.email.suppressions_pruned retention_days=%d removed=%d', $days, $removed));

        return self::SUCCESS;
    }
}
