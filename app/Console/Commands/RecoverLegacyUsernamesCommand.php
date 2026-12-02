<?php

namespace App\Console\Commands;

use App\Support\LegacyUsernameRecoverer;
use Illuminate\Console\Command;
use Throwable;

final class RecoverLegacyUsernamesCommand extends Command
{
    protected $signature = 'legacy:recover-usernames
        {source? : Search Console 404 export (URL,last crawled); defaults to tmp/gsc-404.csv}
        {--apply : Persist the recovered username map}
        {--renamed-at= : Override the bulk Google rename timestamp the date test uses}';

    protected $description = 'Preview or apply the map from overwritten legacy usernames to the accounts that still own their sets';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $renamedAt = $this->option('renamed-at');

            $recoverer = LegacyUsernameRecoverer::make(
                is_string($source) ? $source : null,
                is_string($renamedAt) ? $renamedAt : null,
            );

            $preview = $recoverer->preview();
            $this->renderReport($preview, false);

            if (! $this->option('apply')) {
                $this->components->info('Dry run. Nothing was written. Re-run with --apply to persist.');

                return self::SUCCESS;
            }

            if ($preview['resolved'] === 0) {
                $this->components->error('Nothing resolved, so there is no map to write. Check the export and the database.');

                return self::FAILURE;
            }

            if (! $this->confirm('Write '.$preview['resolved'].' recovered username(s)?', false)) {
                $this->components->warn('Cancelled.');

                return self::FAILURE;
            }

            $this->renderReport($recoverer->apply(), true);

            $this->components->warn('Run legacy:build-redirects --apply to turn these into redirects.');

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
            ['Source', $report['source']],
            ['Google rename stamp', $report['renamed_at']],
            ['URLs read', $report['urls_read']],
            ['Skipped, not a teacher page', $report['urls_skipped']],
            ['Usernames seen', $report['usernames']],
            ['- still live, nothing to recover', $report['live_usernames']],
            ['- gone, recoverable', $report['dead_usernames']],
            ['Resolved', $report['resolved']],
            ['- backed by more than one slug', $report['resolved_multi_slug']],
            ['Resolved 404 URLs', $report['resolved_urls']],
            ['Ambiguous (left 404)', $report['ambiguous']],
            ['No surviving candidate (left 404)', $report['unmatched']],
        ];

        if ($applied) {
            $rows[] = ['Persisted', $report['persisted']];
            // A run never withdraws a row, so the table can hold more than this run
            // resolved; the operator sees both numbers rather than inferring one.
            $rows[] = ['Live rows in the map', $report['live_rows']];
            $rows[] = ['Block list written to', $report['block_list']];
        }

        $this->table(['Metric', 'Value'], $rows);

        $this->renderSample('Ambiguous sample:', $report['ambiguous_sample']);
        $this->renderSample('No-candidate sample:', $report['unmatched_sample']);
    }

    /**
     * @param  list<string>  $sample
     */
    private function renderSample(string $title, array $sample): void
    {
        if ($sample === []) {
            return;
        }

        $this->components->warn($title);

        foreach ($sample as $username) {
            $this->line('  /'.$username.'/…');
        }
    }
}
