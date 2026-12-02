<?php

namespace App\Console\Commands;

use App\Support\LegacyUsersSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyUsersCommand extends Command
{
    protected $signature = 'legacy:import-users
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy users SQL import';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = LegacyUsersSqlImporter::make(is_string($source) ? $source : null);
            $applied = (bool) $this->option('apply');
            $report = $applied ? $importer->apply() : $importer->preview();

            $this->renderReport($report, $applied);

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
            ['Users', $report['users']['total']],
            ['Synthetic emails', $report['users']['synthetic_emails']],
            ['Synthetic usernames', $report['users']['synthetic_usernames'] ?? 0],
            ['Missing emails', $report['users']['missing_emails']],
            ['Missing usernames', $report['users']['missing_usernames'] ?? 0],
            ['Invalid emails', $report['users']['invalid_emails']],
            ['Duplicate emails', $report['users']['duplicate_emails']],
            ['Duplicate usernames', $report['users']['duplicate_usernames'] ?? 0],
            ['Profiles created (with country)', $report['profiles']['with_country']],
            ['Users skipped (no country, no profile)', $report['profiles']['without_country']],
            ['Orphan country preferences', $report['profiles']['orphan_preferences']],
            ['Google social accounts', $report['social_accounts']['created']],
            ['Google users missing subject', $report['social_accounts']['missing_google_sub']],
            ['Subscriptions', $report['subscriptions']['total']],
            ['Skipped free subscriptions', $report['subscriptions']['skipped_free']],
            ['Skipped dateless paid subscriptions', $report['subscriptions']['skipped_dateless_paid'] ?? 0],
        ];

        foreach ($report['profiles']['locales'] as $locale => $count) {
            $rows[] = ["Locale {$locale}", $count];
        }
        foreach ($report['subscriptions']['by_plan'] as $plan => $count) {
            $rows[] = ["Plan {$plan}", $count];
        }
        foreach ($report['subscriptions']['by_status'] as $status => $count) {
            $rows[] = ["Subscription status {$status}", $count];
        }

        $this->table(['Metric', 'Count'], $rows);
    }
}
