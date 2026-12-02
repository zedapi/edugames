<?php

namespace App\Console\Commands;

use App\Support\LegacyTrueFalseSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyTrueFalseCommand extends Command
{
    protected $signature = 'legacy:import-true-false
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy true-false game import (tug_of_war set with true_false items)';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = LegacyTrueFalseSqlImporter::make(is_string($source) ? $source : null);

            $preview = $importer->preview();
            $this->renderReport($preview, false);

            if (! (bool) $this->option('apply')) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Apply the legacy true-false import?', false)) {
                $this->components->warn('Cancelled.');

                return self::FAILURE;
            }

            $this->renderReport($importer->apply(), true);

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

        $rows = [];
        foreach ($report as $section => $metrics) {
            foreach ((array) $metrics as $key => $value) {
                $rows[] = [$section.'.'.$key, $value];
            }
        }

        $this->table(['Metric', 'Count'], $rows);
    }
}
