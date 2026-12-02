<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class PruneAvatarCleanupLedgersCommand extends Command
{
    public const RETENTION_DAYS = 30;

    private const NAME_PATTERN = '/^avatar-cleanup-(\d{8}-\d{6})(-report)?\.tsv$/';

    protected $signature = 'avatars:prune-cleanup-ledgers
        {--apply : Delete the expired ledgers instead of only reporting them}';

    protected $description = 'Report (or delete with --apply) avatars:google-cleanup ledgers in storage/logs older than 30 days (O-169).';

    public function handle(): int
    {
        $directory = storage_path('logs');
        $cutoff = now()->subDays(self::RETENTION_DAYS);
        $expired = [];

        foreach ((is_dir($directory) ? scandir($directory) : false) ?: [] as $name) {
            $path = $directory.DIRECTORY_SEPARATOR.$name;

            if ($this->isExpiredLedger($name, $path, $cutoff)) {
                $expired[] = $path;
            }
        }

        if (! $this->option('apply')) {
            $this->info(sprintf('avatars.cleanup_ledgers_prune_preview retention_days=%d files=%d', self::RETENTION_DAYS, count($expired)));

            return self::SUCCESS;
        }

        $removed = 0;

        foreach ($expired as $path) {
            if (@unlink($path)) {
                $removed++;
            } else {
                Log::warning('avatars.cleanup_ledger_prune_failed', ['file' => basename($path)]);
            }
        }

        Log::info('avatars.cleanup_ledgers_pruned', ['retention_days' => self::RETENTION_DAYS, 'removed' => $removed]);
        $this->info(sprintf('avatars.cleanup_ledgers_pruned retention_days=%d removed=%d', self::RETENTION_DAYS, $removed));

        return $removed === count($expired) ? self::SUCCESS : self::FAILURE;
    }

    private function isExpiredLedger(string $name, string $path, Carbon $cutoff): bool
    {
        if (preg_match(self::NAME_PATTERN, $name, $match) !== 1 || ! is_file($path) || is_link($path)) {
            return false;
        }

        $stamp = Carbon::createFromFormat('Ymd-His', $match[1]);
        $modified = filemtime($path);

        return $stamp instanceof Carbon
            && $stamp->lessThan($cutoff)
            && $modified !== false
            && $modified < $cutoff->getTimestamp();
    }
}
