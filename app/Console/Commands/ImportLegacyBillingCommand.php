<?php

namespace App\Console\Commands;

use App\Support\LegacyBillingSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyBillingCommand extends Command
{
    protected $signature = 'legacy:import-billing
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy billing SQL import';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = LegacyBillingSqlImporter::make(is_string($source) ? $source : null);
            $apply = (bool) $this->option('apply');

            $preview = $importer->preview();
            $this->renderReport($preview, false);

            if (! $apply) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Apply the legacy billing import?', false)) {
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
            ['Payments', $report['payments']['total']],
            ['Synthetic paid payments', $report['payments']['synthetic_paid']],
            ['Importable payments', $report['payments']['importable']],
            ['Payment intents', $report['payment_intents']['total']],
            ['Importable payment intents', $report['payment_intents']['importable']],
            ['Provider transactions', $report['payment_transactions']['total']],
            ['Linked provider transactions', $report['payment_transactions']['linked_to_payments']],
            ['Withdrawals', $report['withdrawals']['total']],
            ['Missing payment users', $report['integrity']['missing_payment_users']],
            ['Missing intent users', $report['integrity']['missing_intent_users']],
        ];

        $this->table(['Metric', 'Count'], $rows);
    }
}
