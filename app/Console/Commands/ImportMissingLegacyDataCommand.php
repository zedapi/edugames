<?php

namespace App\Console\Commands;

use App\Support\EducationCatalogSqlImporter;
use App\Support\LegacyBarabanRosterSqlImporter;
use App\Support\LegacyBillingSqlImporter;
use App\Support\LegacyFindPairSqlImporter;
use App\Support\LegacyFreeGameAnalyticsSqlImporter;
use App\Support\LegacyGameMediaImporter;
use App\Support\LegacyGroupingSqlImporter;
use App\Support\LegacyQuizSqlImporter;
use App\Support\LegacySavedItemsSqlImporter;
use App\Support\LegacySqlDumpReader;
use App\Support\LegacySupportSqlImporter;
use App\Support\LegacyTicketsSqlImporter;
use App\Support\LegacyTopicTasksSqlImporter;
use App\Support\LegacyTrueFalseSqlImporter;
use App\Support\LegacyTugContentSqlImporter;
use App\Support\LegacyUsersSqlImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportMissingLegacyDataCommand extends Command
{
    protected $signature = 'legacy:import-missing
        {--source=tmp/edugames.sql : SQL dump path}
        {--uploads=tmp/edugames.uz/public : Legacy public directory holding the uploads tree}
        {--support-uploads=tmp/edugames.uz/storage : Legacy storage directory for support attachments}
        {--only=* : Run only these step keys}
        {--skip=* : Skip these step keys}
        {--apply : Persist missing rows; without it every step only previews}';

    protected $description = 'Preview or apply non-destructive legacy delta imports for rows missing from the target database.';

    public function handle(): int
    {
        try {
            $source = LegacySqlDumpReader::resolvePath((string) $this->option('source'), 'tmp/edugames.sql');
            $apply = (bool) $this->option('apply');
            $steps = $this->selectedSteps($this->steps($source));

            if ($steps === []) {
                $this->components->error('No supported non-destructive steps selected.');

                return self::FAILURE;
            }

            $this->components->info(($apply ? 'APPLIED' : 'PREVIEW').' — '.count($steps).' step(s) from '.$source);

            $rows = [];
            foreach ($steps as $key => $step) {
                $report = $apply ? $step['apply']() : $step['preview']();
                $rows[] = [$key, $this->summarise($report)];
            }

            $this->table(['Step', 'Summary'], $rows);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * @return array<string, array{preview: callable(): array<string, mixed>, apply: callable(): array<string, mixed>}>
     */
    private function steps(string $source): array
    {
        $uploads = base_path((string) $this->option('uploads'));
        $supportUploads = base_path((string) $this->option('support-uploads'));

        return [
            'education' => [
                'preview' => static fn (): array => EducationCatalogSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => EducationCatalogSqlImporter::make($source)->import(clearExisting: false),
            ],
            'users' => [
                'preview' => static fn (): array => LegacyUsersSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacyUsersSqlImporter::make($source)->applyMissing(),
            ],
            'billing' => [
                'preview' => static fn (): array => LegacyBillingSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacyBillingSqlImporter::make($source)->applyMissing(),
            ],
            'support' => [
                'preview' => static fn (): array => LegacySupportSqlImporter::make($source, $supportUploads)->preview(),
                'apply' => static fn (): array => LegacySupportSqlImporter::make($source, $supportUploads)->applyMissing(),
            ],
            'tug-content' => [
                'preview' => static fn (): array => LegacyTugContentSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacyTugContentSqlImporter::make($source)->applyMissing(),
            ],
            'tickets' => [
                'preview' => static fn (): array => LegacyTicketsSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacyTicketsSqlImporter::make($source)->applyMissing(),
            ],
            'quiz' => [
                'preview' => static fn (): array => LegacyQuizSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacyQuizSqlImporter::make($source)->applyMissing(),
            ],
            'true-false' => [
                'preview' => static fn (): array => LegacyTrueFalseSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacyTrueFalseSqlImporter::make($source)->applyMissing(),
            ],
            'find-pair' => [
                'preview' => static fn (): array => LegacyFindPairSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacyFindPairSqlImporter::make($source)->applyMissing(),
            ],
            'grouping' => [
                'preview' => static fn (): array => LegacyGroupingSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacyGroupingSqlImporter::make($source)->applyMissing(),
            ],
            'baraban-rosters' => [
                'preview' => static fn (): array => LegacyBarabanRosterSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacyBarabanRosterSqlImporter::make($source)->applyMissing(),
            ],
            'saved-items' => [
                'preview' => static fn (): array => LegacySavedItemsSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacySavedItemsSqlImporter::make($source)->apply(),
            ],
            'topic-tasks' => [
                'preview' => static fn (): array => LegacyTopicTasksSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacyTopicTasksSqlImporter::make($source)->apply(),
            ],
            'game-media' => [
                'preview' => static fn (): array => LegacyGameMediaImporter::make($uploads)->preview(),
                'apply' => static fn (): array => LegacyGameMediaImporter::make($uploads)->apply(),
            ],
            'free-game-analytics' => [
                'preview' => static fn (): array => LegacyFreeGameAnalyticsSqlImporter::make($source)->preview(),
                'apply' => static fn (): array => LegacyFreeGameAnalyticsSqlImporter::make($source)->applyMissing(),
            ],
        ];
    }

    /**
     * @param  array<string, array{preview: callable(): array<string, mixed>, apply: callable(): array<string, mixed>}>  $steps
     * @return array<string, array{preview: callable(): array<string, mixed>, apply: callable(): array<string, mixed>}>
     */
    private function selectedSteps(array $steps): array
    {
        $only = array_values(array_filter(array_map('strval', (array) $this->option('only'))));
        $skip = array_fill_keys(array_values(array_filter(array_map('strval', (array) $this->option('skip')))), true);

        if ($only !== []) {
            $unknown = array_values(array_diff($only, array_keys($steps)));
            if ($unknown !== []) {
                throw new \RuntimeException('Unsupported non-destructive legacy step(s): '.implode(', ', $unknown).'.');
            }

            $steps = array_intersect_key($steps, array_fill_keys($only, true));
        }

        return array_diff_key($steps, $skip);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function summarise(array $report): string
    {
        $parts = [];

        foreach ($report as $group => $values) {
            if (! is_array($values)) {
                continue;
            }

            foreach (['inserted', 'existing', 'total', 'importable', 'imported'] as $metric) {
                if (array_key_exists($metric, $values)) {
                    $parts[] = $group.'.'.$metric.'='.(int) $values[$metric];
                }
            }
        }

        return $parts === [] ? 'ok' : implode(', ', array_slice($parts, 0, 6));
    }
}
