<?php

namespace App\Console\Commands;

use App\Support\LegacyTopicTasksSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyTopicTasksCommand extends Command
{
    protected $signature = 'legacy:import-topic-tasks
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy topic tasks SQL import into saved_items (item_type=topic)';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = LegacyTopicTasksSqlImporter::make(is_string($source) ? $source : null);
            $apply = (bool) $this->option('apply');

            $preview = $importer->preview();
            $this->renderReport($preview, false);

            if (! $apply) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Apply the legacy topic tasks import?', false)) {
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
            ['Topics', $report['topics']['total']],
            ['Importable', $report['topics']['importable']],
            ['Imported', $report['topics']['imported']],
            ['Tasks kept', $report['tasks']['kept']],
            ['Tasks dropped', $report['tasks']['dropped']],
            ['Resolved grade_id', $report['resolved']['grade_id']],
            ['Resolved subject_id', $report['resolved']['subject_id']],
            ['Skipped: missing owner', $report['skipped']['missing_owner']],
            ['Skipped: invalid payload', $report['skipped']['invalid_payload']],
            ['Skipped: no valid tasks', $report['skipped']['no_valid_tasks']],
        ];

        $this->table(['Metric', 'Count'], $rows);
    }
}
