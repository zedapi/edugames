<?php

namespace App\Console\Commands;

use App\Support\LegacyFreeGameAnalyticsSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyFreeGameAnalyticsCommand extends Command
{
    protected $signature = 'legacy:import-free-game-analytics
        {source? : SQL dump path; defaults to tmp/users_for_migrate/edugames.sql}
        {--apply : Persist the validated import}';

    protected $description = 'Preview or apply the legacy free game rankings and analytics SQL import';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = LegacyFreeGameAnalyticsSqlImporter::make(is_string($source) ? $source : null);
            $apply = (bool) $this->option('apply');

            $preview = $importer->preview();
            $this->renderReport($preview, false);

            if (! $apply) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Apply the legacy free game analytics import?', false)) {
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
            ['Ranking rows', $report['rankings']['rows_total']],
            ['Ranking best entries', $report['rankings']['best_entries']],
            ['Ranking imported', $report['rankings']['imported']],
            ['Registered ranking entries', $report['rankings']['registered_entries']],
            ['Guest ranking entries', $report['rankings']['guest_entries']],
            ['Colors leaderboard entries', $report['by_game']['colors']],
            ['Flags leaderboard entries', $report['by_game']['flags']],
            ['Memory leaderboard entries', $report['by_game']['memory']],
            ['Analytics games', $report['analytics']['games_total']],
            ['Analytics daily rows', $report['analytics']['daily_rows_total']],
            ['Analytics daily entries', $report['analytics']['daily_entries']],
            ['Analytics imported', $report['analytics']['imported']],
            ['Skipped: blank username', $report['skipped']['blank_username']],
            ['Skipped: invalid ranking row', $report['skipped']['invalid_ranking_row']],
            ['Skipped: missing registered user', $report['skipped']['missing_registered_user']],
            ['Skipped: missing game mapping', $report['skipped']['missing_game_mapping']],
            ['Skipped: blank game slug', $report['skipped']['blank_game_slug']],
            ['Skipped: zero play count', $report['skipped']['zero_play_count']],
            ['Skipped: invalid stat date', $report['skipped']['invalid_stat_date']],
        ];

        $this->table(['Metric', 'Count'], $rows);
    }
}
