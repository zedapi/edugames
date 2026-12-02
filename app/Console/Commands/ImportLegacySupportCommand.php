<?php

namespace App\Console\Commands;

use App\Support\LegacySupportSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacySupportCommand extends Command
{
    protected $signature = 'legacy:import-support
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--uploads=tmp/users_for_migrate/edugames.uz/storage : Legacy storage directory for support attachments}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy support ticket SQL import';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $uploads = $this->option('uploads');
            $importer = LegacySupportSqlImporter::make(
                is_string($source) ? $source : null,
                is_string($uploads) ? $uploads : null,
            );
            $apply = (bool) $this->option('apply');

            $preview = $importer->preview();
            $this->renderReport($preview, false);

            if (! $apply) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Apply the legacy support import?', false)) {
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
            ['Tickets', (int) ($report['tickets']['total'] ?? 0)],
            ['Importable tickets', (int) ($report['tickets']['importable'] ?? 0)],
            ['Imported tickets', (int) ($report['tickets']['imported'] ?? 0)],
            ['Tickets missing owner', (int) ($report['tickets']['missing_owner'] ?? 0)],
            ['Tickets missing assignee', (int) ($report['tickets']['missing_assignee'] ?? 0)],
            ['Messages', (int) ($report['messages']['total'] ?? 0)],
            ['Importable messages', (int) ($report['messages']['importable'] ?? 0)],
            ['Orphaned messages', (int) ($report['messages']['orphaned'] ?? 0)],
            ['Messages missing sender', (int) ($report['messages']['missing_sender'] ?? 0)],
            ['Status events', (int) ($report['status_events']['total'] ?? 0)],
            ['Importable status events', (int) ($report['status_events']['importable'] ?? 0)],
            ['Orphaned status events', (int) ($report['status_events']['orphaned'] ?? 0)],
            ['Status events missing actor', (int) ($report['status_events']['missing_actor'] ?? 0)],
            ['Attachments', (int) ($report['attachments']['total'] ?? 0)],
            ['Importable attachments', (int) ($report['attachments']['importable'] ?? 0)],
            ['Orphaned attachments', (int) ($report['attachments']['orphaned'] ?? 0)],
            ['Attachments missing files', (int) ($report['attachments']['missing_files'] ?? 0)],
        ];

        $this->table(['Metric', 'Count'], $rows);
    }
}
