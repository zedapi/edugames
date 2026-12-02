<?php

namespace App\Console\Commands;

use App\Models\LibraryBookEvent;
use App\Support\LibrarySupport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneLibraryBookEventsCommand extends Command
{
    private const CHUNK = 1000;

    private const MAX_CHUNKS = 2000;

    protected $signature = 'library:prune-events {--chunk=1000}';

    protected $description = 'Drop library reading events past their retention window.';

    /**
     * Bounded deletes: one unbounded statement holds row locks across a table the reader
     * writes on every open. The loop is capped so a clock change or a mis-set window
     * cannot turn one run into an unbounded sweep.
     */
    public function handle(): int
    {
        if (! LibrarySupport::isReady()) {
            $this->components->warn('Library tables are absent; nothing to prune.');

            return self::SUCCESS;
        }

        $days = max(7, (int) config('edugames.library.event_retention_days', 90));
        $cutoff = now()->subDays($days);
        $chunk = max(1, min(5000, (int) ($this->option('chunk') ?: self::CHUNK)));

        $removed = 0;
        $chunks = 0;

        do {
            $ids = LibraryBookEvent::query()
                ->where('created_at', '<', $cutoff)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $removed += LibraryBookEvent::query()->whereIn('id', $ids)->delete();
            $chunks++;
        } while ($chunks < self::MAX_CHUNKS);

        if ($chunks >= self::MAX_CHUNKS) {
            Log::warning('library.events_prune_capped', ['retention_days' => $days, 'removed' => $removed]);
        }

        Log::info('library.events_pruned', ['retention_days' => $days, 'removed' => $removed]);
        $this->info(sprintf('library.events_pruned retention_days=%d removed=%d', $days, $removed));

        return self::SUCCESS;
    }
}
