<?php

namespace App\Console\Commands;

use App\Support\LegacyBarabanRosterSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyBarabanRostersCommand extends Command
{
    protected $signature = 'legacy:import-baraban-rosters
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy wheel (baraban) roster SQL import';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = LegacyBarabanRosterSqlImporter::make(is_string($source) ? $source : null);
            $apply = (bool) $this->option('apply');

            $preview = $importer->preview();
            $this->renderReport($preview, false);

            if (! $apply) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Apply the legacy baraban roster import?', false)) {
                $this->components->warn('Cancelled.');

                return self::FAILURE;
            }

            $report = $importer->apply();
            $this->renderReport($report, true);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function renderReport(array $report, bool $applied): void
    {
        $this->components->info($applied ? 'APPLIED' : 'PREVIEW');

        $rows = [
            ['Rosters', $report['rosters']['total']],
            ['Importable rosters', $report['rosters']['importable']],
            ['Imported rosters', $report['rosters']['imported']],
            ['Students', $report['students']['total']],
            ['Skipped: missing owner', $report['skipped']['missing_owner']],
            ['Skipped: blank name', $report['skipped']['blank_name']],
            ['Skipped: no students', $report['skipped']['no_students']],
            ['Skipped: duplicate name', $report['skipped']['duplicate_name']],
        ];

        $this->table(['Metric', 'Count'], $rows);
    }
}
