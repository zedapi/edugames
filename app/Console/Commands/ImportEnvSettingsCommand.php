<?php

namespace App\Console\Commands;

use App\Services\Admin\AdminSettingsService;
use Illuminate\Console\Command;

/**
 * Run this once, on a deployment that still has the legacy keys in .env, before
 * removing them. Social links, analytics IDs and the upload ceiling then live in
 * app_settings and stay editable from Admin -> Settings.
 */
class ImportEnvSettingsCommand extends Command
{
    protected $signature = 'settings:import-env';

    protected $description = 'Copy the legacy .env-managed business settings into app_settings (idempotent).';

    public function handle(AdminSettingsService $settings): int
    {
        $imported = $settings->importEnvDefaults();

        if ($imported === []) {
            $this->info('Nothing to import: every setting already has a stored value or no .env value is present.');

            return self::SUCCESS;
        }

        $this->info('Imported '.count($imported).' setting(s) from .env:');

        foreach ($imported as $name) {
            $this->line('  - '.$name);
        }

        $this->newLine();
        $this->comment('You can now remove the matching keys from .env, then run: php artisan config:cache');

        return self::SUCCESS;
    }
}
