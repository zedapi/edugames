<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ResetVerifiedBadgeCommand extends Command
{
    protected $signature = 'users:reset-verified-badge
        {--apply : Persist the change (without this flag the command only previews)}
        {--rollback= : Path (relative to storage/app) of a backup file whose users get the badge restored}';

    protected $description = 'Clear the is_verified badge from every user except the superadmin. Reversible: writes a backup file and supports --rollback.';

    public function handle(): int
    {
        $connection = DB::connection()->getName();
        $database = (string) DB::connection()->getDatabaseName();
        $this->line("Database connection: <info>{$connection}</info> ({$database})");

        if ($this->option('rollback') !== null) {
            return $this->rollback((string) $this->option('rollback'));
        }

        return $this->clearBadges();
    }

    private function clearBadges(): int
    {
        $superadminRole = (string) config('admin.roles.superadmin');

        $affected = User::query()
            ->where('is_verified', true)
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', $superadminRole))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $count = count($affected);

        if ($count === 0) {
            $this->info('No verified users to clear (superadmins are always excluded).');

            return self::SUCCESS;
        }

        if (! $this->option('apply')) {
            $this->warn("DRY RUN — {$count} user(s) would lose the verified badge (superadmin excluded).");
            $this->line('Re-run with <info>--apply</info> to persist. A backup file will be written for rollback.');

            return self::SUCCESS;
        }

        $backupPath = 'maintenance/verified-badge-backup-'.now()->format('Ymd-His').'.json';
        Storage::disk('local')->put($backupPath, (string) json_encode($affected));

        $this->setVerifiedForIds($affected, false);

        Log::info('users:reset-verified-badge cleared verified badges.', [
            'count' => $count,
            'backup' => $backupPath,
        ]);

        $this->info("Cleared the verified badge from {$count} user(s).");
        $this->line("Backup written to <info>storage/app/{$backupPath}</info> — use --rollback to restore.");

        return self::SUCCESS;
    }

    private function rollback(string $path): int
    {
        if (! Storage::disk('local')->exists($path)) {
            $this->error("Backup file not found: storage/app/{$path}");

            return self::FAILURE;
        }

        $ids = json_decode((string) Storage::disk('local')->get($path), true);

        if (! is_array($ids) || $ids === []) {
            $this->error('Backup file is empty or malformed.');

            return self::FAILURE;
        }

        $ids = array_values(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0));

        if (! $this->option('apply')) {
            $this->warn('DRY RUN — '.count($ids).' user(s) would have the verified badge restored.');
            $this->line('Re-run with <info>--apply</info> to persist.');

            return self::SUCCESS;
        }

        $this->setVerifiedForIds($ids, true);

        Log::info('users:reset-verified-badge restored verified badges.', [
            'count' => count($ids),
            'backup' => $path,
        ]);

        $this->info('Restored the verified badge for '.count($ids).' user(s).');

        return self::SUCCESS;
    }

    /**
     * Update is_verified for the given user IDs in bounded chunks so a very
     * large id list never produces an oversized IN() query.
     *
     * @param  array<int, int>  $ids
     */
    private function setVerifiedForIds(array $ids, bool $verified): void
    {
        DB::transaction(function () use ($ids, $verified): void {
            foreach (array_chunk($ids, 1000) as $chunk) {
                User::query()->whereIn('id', $chunk)->update(['is_verified' => $verified]);
            }
        });
    }
}
