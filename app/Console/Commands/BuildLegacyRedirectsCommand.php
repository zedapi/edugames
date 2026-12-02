<?php

namespace App\Console\Commands;

use App\Support\LegacyRedirectMapBuilder;
use Illuminate\Console\Command;
use Throwable;

final class BuildLegacyRedirectsCommand extends Command
{
    protected $signature = 'legacy:build-redirects
        {source? : Legacy sitemap path; defaults to tmp/old_sitiemap.xml}
        {--apply : Persist the resolved redirect map}
        {--allow-empty : Apply even when the build would take most of the live map dark}';

    protected $description = 'Preview or apply the legacy URL redirect map built from the production sitemap';

    /**
     * The share of the live map a single build may retire before it is refused.
     */
    private const MAX_RETIRE_SHARE = 0.5;

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $builder = LegacyRedirectMapBuilder::make(is_string($source) ? $source : null);
            $apply = (bool) $this->option('apply');

            $preview = $builder->preview();
            $this->renderReport($preview, false);

            if (! $apply) {
                return self::SUCCESS;
            }

            // An empty sitemap, or a run pointed at the wrong database, resolves
            // nothing — and the retire-then-revive write would take the whole live
            // map dark in one pass.
            // An empty sitemap is the obvious way to take the map dark, but a
            // half-resolving one does the same damage more quietly, so the refusal
            // keys on the share that would go dark rather than on a zero build.
            if (! $this->option('allow-empty') && $preview['live_unknown']) {
                $this->components->error('The live redirect count could not be read, so the retire cost of this build is unknown. Check the database, or pass --allow-empty.');

                return self::FAILURE;
            }

            if (! $this->option('allow-empty')
                && $preview['live_rows'] > 0
                && $preview['would_retire'] >= (int) ceil($preview['live_rows'] * self::MAX_RETIRE_SHARE)
            ) {
                $this->components->error(
                    'This build would take '.$preview['would_retire'].' of '.$preview['live_rows']
                    .' live redirects dark. Check the sitemap and the database, or pass --allow-empty.'
                );

                return self::FAILURE;
            }

            $confirm = $preview['would_retire'] > 0
                ? 'Apply the legacy redirect map? '.$preview['would_retire'].' live redirect(s) go dark.'
                : 'Apply the legacy redirect map?';

            if (! $this->confirm($confirm, false)) {
                $this->components->warn('Cancelled.');

                return self::FAILURE;
            }

            $this->renderReport($builder->apply(), true);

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

        /** @var array<string, int> $counts */
        $counts = $report['counts'];

        $rows = [
            ['Sitemap', $report['sitemap']],
            ['URLs in sitemap', $report['urls_total']],
            ['Rebuilt beyond the sitemap', $report['recovered_paths']],
            ['Skipped, root or duplicate', $report['skipped']],
            ['Resolved', $report['resolved']],
            ['Unresolved (stay 404)', $report['unresolved']],
            ['Skipped, path over 191 chars', $report['over_length']],
            ['Ambiguous owner+slug', $report['ambiguous']],
            ['Live redirects now', $report['live_rows']],
            ['Would retire (goes dark)', $report['would_retire']],
            ['- static pages', $counts['static']],
            ['- game pages', $counts['game']],
            ['- tug-of-war demos', $counts['game-demo']],
            ['- deferred games (302)', $counts['game-deferred']],
            ['- content sets', $counts['set']],
            ['- content sets under a recovered username', $counts['set-renamed']],
        ];

        if ($applied) {
            $rows[] = ['Persisted', $report['persisted']];
            $rows[] = ['Retired (no longer resolves)', $report['retired']];
        }

        $this->table(['Metric', 'Value'], $rows);

        /** @var list<string> $sample */
        $sample = $report['unresolved_sample'];

        if ($sample !== []) {
            $this->components->warn('Unresolved sample:');

            foreach ($sample as $path) {
                $this->line('  '.$path);
            }
        }
    }
}
