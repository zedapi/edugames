<?php

namespace App\Console\Commands;

use App\Models\PaymentEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PrunePaymentEventsCommand extends Command
{
    private const CHUNK = 1000;

    private const MAX_CHUNKS = 2000;

    /**
     * The floor the financial audit policy in `docs/production-operations.md` sets. The
     * configured window may only lengthen retention: a mis-set or emptied environment
     * value must not shorten a money-dispute trail, so an absent value keeps the policy
     * rather than the shortest sibling.
     */
    public const MINIMUM_RETENTION_DAYS = 730;

    protected $signature = 'billing:prune-payment-events
        {--chunk=1000}
        {--apply : Delete the rows instead of only reporting them}';

    protected $description = 'Report payment-event rows past the financial audit retention window, and delete them with --apply. Previews by default.';

    /**
     * Bounded deletes: one unbounded statement holds row locks across a table every
     * refused delivery writes to. The loop is capped so a clock change or a mis-set
     * window cannot turn one run into an unbounded sweep. Rows are removed through the
     * query builder, which fires no model event, so the append-only guard on the model
     * refuses an operator's edit and never this sweep.
     */
    public function handle(): int
    {
        $days = max(
            self::MINIMUM_RETENTION_DAYS,
            (int) config('edugames.payments.events.retention_days', self::MINIMUM_RETENTION_DAYS),
        );
        $cutoff = now()->subDays($days);
        $chunk = max(1, min(5000, (int) ($this->option('chunk') ?: self::CHUNK)));

        if (! $this->option('apply')) {
            $due = PaymentEvent::query()->where('created_at', '<', $cutoff)->count();

            $this->info(sprintf('billing.payment_events_prune_preview retention_days=%d rows=%d', $days, $due));

            return self::SUCCESS;
        }

        $removed = 0;
        $chunks = 0;

        do {
            $ids = PaymentEvent::query()
                ->where('created_at', '<', $cutoff)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $removed += PaymentEvent::query()->whereIn('id', $ids)->delete();
            $chunks++;
        } while ($chunks < self::MAX_CHUNKS);

        if ($chunks >= self::MAX_CHUNKS) {
            Log::warning('billing.payment_events_prune_capped', ['retention_days' => $days, 'removed' => $removed]);
        }

        Log::info('billing.payment_events_pruned', ['retention_days' => $days, 'removed' => $removed]);
        $this->info(sprintf('billing.payment_events_pruned retention_days=%d removed=%d', $days, $removed));

        return self::SUCCESS;
    }
}
