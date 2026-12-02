<?php

namespace App\Console\Commands;

use App\Models\LegacyUsername;
use App\Support\LegacyUsernameRecoverer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RetireLegacyUsernameCommand extends Command
{
    protected $signature = 'legacy:retire-username
        {username : The recovered old username to withdraw}
        {--reason= : Why it is being withdrawn, recorded in the log}
        {--apply : Persist the withdrawal}';

    protected $description = 'Withdraw a recovered legacy username so it stops resolving and stops being held against registration';

    public function handle(): int
    {
        try {
            $name = mb_strtolower(trim((string) $this->argument('username')));

            $alias = LegacyUsername::query()
                ->where('old_username', $name)
                ->first();

            if ($alias === null) {
                $this->components->error('No recovered alias named '.$name.'.');

                return self::FAILURE;
            }

            if ($alias->retired_at !== null) {
                $this->components->warn($name.' was already withdrawn at '.$alias->retired_at->toDateTimeString().'.');

                return self::SUCCESS;
            }

            $this->table(['Field', 'Value'], [
                ['Old username', $alias->old_username],
                ['Resolves to', (string) ($alias->user->username ?? 'user #'.$alias->user_id)],
                ['Slugs behind the match', $alias->matched_slugs],
                ['Source', $alias->source],
            ]);

            if (! $this->option('apply')) {
                $this->components->info('Dry run. Nothing was written. Re-run with --apply to withdraw.');

                return self::SUCCESS;
            }

            if (! $this->confirm('Withdraw '.$name.'? Its redirects stop resolving and the name becomes registerable.', false)) {
                $this->components->warn('Cancelled.');

                return self::FAILURE;
            }

            // Stamped, never deleted: the row stays auditable and the map is rebuilt
            // from what is left, which is the same path a fresh recovery takes.
            $alias->forceFill(['retired_at' => now()])->save();

            Log::warning('legacy.username.retired', [
                'old_username' => $alias->old_username,
                'user_id' => $alias->user_id,
                'matched_slugs' => $alias->matched_slugs,
                'reason' => (string) ($this->option('reason') ?? ''),
            ]);

            $path = $this->rewriteBlockList();

            $this->components->info('Withdrawn. Block list rewritten to '.$path.'.');
            $this->components->warn('Run php artisan config:clear, then legacy:build-redirects --apply to drop its redirects.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function rewriteBlockList(): string
    {
        $path = (string) config('legacy_usernames.path', storage_path(LegacyUsernameRecoverer::BLOCK_LIST_PATH));
        $directory = dirname($path);

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $names = LegacyUsername::query()
            ->whereNull('retired_at')
            ->orderBy('old_username')
            ->pluck('old_username')
            ->all();

        file_put_contents($path, json_encode($names, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $path;
    }
}
