<?php

namespace App\Console\Commands;

use App\Support\LegacyFindPairSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyFindPairCommand extends Command
{
    protected $signature = 'legacy:import-find-pair
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy find-pair (match_pairs) game import';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = LegacyFindPairSqlImporter::make(is_string($source) ? $source : null);

            $preview = $importer->preview();
            $this->renderReport($preview, false);

            if (! (bool) $this->option('apply')) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Apply the legacy find-pair import?', false)) {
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
