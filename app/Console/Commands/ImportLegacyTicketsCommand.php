<?php

namespace App\Console\Commands;

use App\Support\LegacyTicketsSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyTicketsCommand extends Command
{
    protected $signature = 'legacy:import-tickets
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy tickets SQL import into content_sets/content_items';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = LegacyTicketsSqlImporter::make(is_string($source) ? $source : null);
            $apply = (bool) $this->option('apply');

            $preview = $importer->preview();
            $this->renderReport($preview, false);

            if (! $apply) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Apply the legacy tickets import?', false)) {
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
            ['Topic definitions', (int) ($report['topics']['definitions'] ?? 0)],
            ['Topic sets', (int) ($report['topics']['sets'] ?? 0)],
            ['Importable sets', (int) ($report['topics']['importable'] ?? 0)],
            ['Imported sets', (int) ($report['topics']['imported'] ?? 0)],
            ['Sets missing owner', (int) ($report['topics']['missing_owner'] ?? 0)],
            ['Sets without valid questions', (int) ($report['topics']['without_valid_questions'] ?? 0)],
            ['Tickets', (int) ($report['tickets']['total'] ?? 0)],
            ['Grouped tickets', (int) ($report['tickets']['grouped'] ?? 0)],
            ['Questions', (int) ($report['questions']['total'] ?? 0)],
            ['Importable questions', (int) ($report['questions']['importable'] ?? 0)],
            ['Orphaned questions', (int) ($report['questions']['orphaned'] ?? 0)],
            ['Invalid questions', (int) ($report['questions']['invalid'] ?? 0)],
        ];

        $this->table(['Metric', 'Count'], $rows);
    }
}
