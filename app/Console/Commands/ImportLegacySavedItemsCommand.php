<?php

namespace App\Console\Commands;

use App\Support\LegacySavedItemsSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacySavedItemsCommand extends Command
{
    protected $signature = 'legacy:import-saved-items
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy saved crosswords/worksheets SQL import';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = LegacySavedItemsSqlImporter::make(is_string($source) ? $source : null);
            $apply = (bool) $this->option('apply');

            $preview = $importer->preview();
            $this->renderReport($preview, false);

            if (! $apply) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Apply the legacy saved items import?', false)) {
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
            ['Saved items', $report['items']['total']],
            ['Importable', $report['items']['importable']],
            ['Imported', $report['items']['imported']],
            ['Crosswords', $report['by_type']['crossword']],
            ['Worksheets', $report['by_type']['worksheet']],
            ['Skipped: unsupported type', $report['skipped']['unsupported_type']],
            ['Skipped: missing owner', $report['skipped']['missing_owner']],
            ['Skipped: invalid payload', $report['skipped']['invalid_payload']],
        ];

        $this->table(['Metric', 'Count'], $rows);
    }
}
