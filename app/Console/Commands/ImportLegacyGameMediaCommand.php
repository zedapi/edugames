<?php

namespace App\Console\Commands;

use App\Support\LegacyGameMediaImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyGameMediaCommand extends Command
{
    protected $signature = 'legacy:import-game-media
        {source? : Base folder holding the legacy uploads/ tree; defaults to tmp/users_for_migrate}
        {--apply : Upload files and attach media assets}';

    protected $description = 'Migrate legacy game images (find-pair/quiz/true-false/grouping) into media_assets through the configured media pipeline';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $importer = LegacyGameMediaImporter::make(is_string($source) ? $source : null);

            $this->renderReport($importer->preview(), false);

            if (! (bool) $this->option('apply')) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Upload the legacy game images and attach media assets?', false)) {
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

        $rows = [
            ['Items scanned', $report['items']['scanned']],
            ['Items updated', $report['items']['updated']],
            ['Images total', $report['images']['total']],
            ['Images migrated', $report['images']['migrated']],
            ['Images already linked', $report['images']['already_linked']],
            ['Images missing file', $report['images']['missing_file']],
            ['Images missing owner', $report['images']['missing_owner']],
            ['By game: true_false', $report['by_game']['true_false']],
            ['By game: jeopardy', $report['by_game']['jeopardy']],
            ['By game: match_pair', $report['by_game']['match_pair']],
            ['By game: grouping_group', $report['by_game']['grouping_group']],
            ['By game: grouping_element', $report['by_game']['grouping_element']],
        ];

        $this->table(['Metric', 'Count'], $rows);
    }
}
