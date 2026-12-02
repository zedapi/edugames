<?php

namespace App\Console\Commands;

use App\Support\EducationCatalogSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyEducationCommand extends Command
{
    protected $signature = 'legacy:import-education
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy education catalog SQL import without clearing existing catalog rows';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = EducationCatalogSqlImporter::make(is_string($source) ? $source : null);
            $apply = (bool) $this->option('apply');

            $preview = $importer->preview();
            $this->renderReport($preview, false);

            if (! $apply) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Apply the legacy education catalog import (upsert-only)?', false)) {
                $this->components->warn('Cancelled.');

                return self::FAILURE;
            }

            $report = $importer->import(clearExisting: false);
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

        $this->table(['Metric', 'Count'], [
            ['Grades', (int) ($report['grades'] ?? 0)],
            ['Subjects', (int) ($report['subjects'] ?? 0)],
            ['Subject levels', (int) ($report['subject_levels'] ?? 0)],
            ['Topics', (int) ($report['topics'] ?? 0)],
            ['Subject names corrected', (int) ($report['subject_names_corrected'] ?? 0)],
            ['Topics hidden', (int) ($report['topics_hidden'] ?? 0)],
        ]);
    }
}
