<?php

namespace App\Console\Commands;

use App\Services\Admin\AdminSettingsService;
use Illuminate\Console\Command;

class PruneRedundantSettingsCommand extends Command
{
    protected $signature = 'settings:prune {--force : Delete the rows instead of only reporting them}';

    protected $description = 'Report (or delete) app_settings rows whose value only restates the config-file default.';

    public function handle(AdminSettingsService $settings): int
    {
        $redundant = $settings->redundantSettings();

        if ($redundant === []) {
            $this->info('No redundant settings: every stored row overrides its config-file default.');

            return self::SUCCESS;
        }

        $this->table(
            ['Setting', 'Stored value (= file default)'],
            collect($redundant)
                ->map(fn (mixed $value, string $name): array => [$name, var_export($value, true)])
                ->values()
                ->all(),
        );

        if (! $this->option('force')) {
            $this->warn(count($redundant).' row(s) can be removed without changing what the app resolves today.');
            $this->line('Re-run with --force to delete them.');

            return self::SUCCESS;
        }

        $deleted = $settings->forget(array_keys($redundant));

        $this->info($deleted.' row(s) deleted. The config-file default now applies directly.');
        $this->warn('If a file default later changes, these settings will follow it instead of staying pinned.');

        return self::SUCCESS;
    }
}
