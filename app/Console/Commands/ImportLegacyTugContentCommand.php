<?php

namespace App\Console\Commands;

use App\Support\LegacyTugContentSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyTugContentCommand extends Command
{
    protected $signature = 'legacy:import-tug-content
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy tug-of-war content SQL import';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = LegacyTugContentSqlImporter::make(is_string($source) ? $source : null);
            $apply = (bool) $this->option('apply');

            $preview = $importer->preview();
            $this->renderReport($preview, false);

            if (! $apply) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Apply the legacy tug-of-war content import?', false)) {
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
            ['Subjects', $report['subjects']['total']],
            ['Importable subjects', $report['subjects']['importable']],
            ['Imported subjects', $report['subjects']['imported']],
            ['Subjects missing owner', $report['subjects']['missing_owner']],
            ['Subjects without questions', $report['subjects']['without_questions']],
            ['Subjects without valid questions', $report['subjects']['without_valid_questions']],
            ['Questions', $report['questions']['total']],
            ['Importable questions', $report['questions']['importable']],
            ['Orphaned questions', $report['questions']['orphaned']],
            ['Invalid questions', $report['questions']['invalid']],
        ];

        $this->table(['Metric', 'Count'], $rows);
    }
}
