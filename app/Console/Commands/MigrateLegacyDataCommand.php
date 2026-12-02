<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RendersLegacyMigrationReport;
use App\Support\EducationCatalogSqlImporter;
use App\Support\ImportedDataNormalizer;
use App\Support\LegacyBarabanRosterSqlImporter;
use App\Support\LegacyBillingSqlImporter;
use App\Support\LegacyFindPairSqlImporter;
use App\Support\LegacyFreeGameAnalyticsSqlImporter;
use App\Support\LegacyGameMediaImporter;
use App\Support\LegacyGroupingSqlImporter;
use App\Support\LegacyMigrationVerifier;
use App\Support\LegacyQuizSqlImporter;
use App\Support\LegacySavedItemsSqlImporter;
use App\Support\LegacySqlDumpReader;
use App\Support\LegacySupportSqlImporter;
use App\Support\LegacyTicketsSqlImporter;
use App\Support\LegacyTopicTasksSqlImporter;
use App\Support\LegacyTrueFalseSqlImporter;
use App\Support\LegacyTugContentSqlImporter;
use App\Support\LegacyUsersSqlImporter;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Runs the whole legacy import in the one order that works, against the one set of paths
 * that resolve, and stops at the first failure.
 *
 * Ordering is not a convenience here. Every content importer resolves owners against
 * `users`, `legacy:import-topic-tasks` needs the education catalog, and the media step
 * reads markers the game importers write — and steps 5 to 10 destroy those media links if
 * they run again afterwards. The procedure is docs/ai/legacy-data-migration.md.
 *
 * The importers are called directly rather than through their own commands so this one
 * owns the confirmation: a sixteen-step run should ask once, not sixteen times.
 */
class MigrateLegacyDataCommand extends Command
{
    use RendersLegacyMigrationReport;

    protected $signature = 'legacy:migrate-all
        {--source=tmp/edugames.sql : SQL dump path}
        {--uploads=tmp/edugames.uz/public : Legacy public directory holding the uploads tree}
        {--support-uploads=tmp/edugames.uz/storage : Legacy storage directory for support attachments}
        {--from= : Resume at this step key, skipping everything before it}
        {--only=* : Run only these step keys}
        {--skip=* : Skip these step keys}
        {--apply : Persist every step; without it each step only previews}';

    protected $description = 'Run the whole legacy data migration in dependency order, stopping at the first failure.';

    /**
     * Steps 2 and 4 refuse a second apply and cannot be undone by re-running, so the
     * confirmation names them rather than asking about "the migration" in the abstract.
     */
    private const IRREVERSIBLE_STEPS = ['users', 'support'];

    public function handle(): int
    {
        $source = LegacySqlDumpReader::resolvePath((string) $this->option('source'), 'tmp/edugames.sql');
        $uploads = base_path((string) $this->option('uploads'));
        $supportUploads = base_path((string) $this->option('support-uploads'));
        $apply = (bool) $this->option('apply');

        $steps = $this->selectedSteps($this->steps($source, $uploads, $supportUploads));

        if ($steps === []) {
            $this->components->error('No steps selected.');

            return self::FAILURE;
        }

        $this->components->info(($apply ? 'APPLY' : 'PREVIEW').' — '.count($steps).' step(s) from '.$source);

        if ($apply && ! $this->confirmApply($steps)) {
            $this->components->warn('Cancelled.');

            return self::FAILURE;
        }

        if (! $apply) {
            try {
                $rows = $this->runSteps($steps, false);
            } catch (Throwable $exception) {
                report($exception);

                return self::FAILURE;
            }

            $this->render($rows);
            $this->components->info('Preview only. Re-run with --apply to persist.');

            return self::SUCCESS;
        }

        // The verifier's streaming pass over the dump touches no database, so it is counted
        // here rather than inside the transaction below: parsing a hundred megabytes while the
        // apply holds undo and a metadata lock on every written table is pure hold time.
        try {
            $verifier = LegacyMigrationVerifier::make($source);
            $dumpCounts = $verifier->dumpCounts();
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('Could not read the dump for verification: '.$exception->getMessage());

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($steps, $verifier, $dumpCounts): void {
                $rows = $this->runSteps($steps, true);
                $this->render($rows);
                $this->components->info('Reconciling against the dump...');

                if ($this->renderLegacyMigrationReport($verifier->verify($dumpCounts), true) !== self::SUCCESS) {
                    throw new RuntimeException('Legacy migration verification failed.');
                }
            }, 1);
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('Apply transaction rolled back: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Apply committed.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, array{label: string, run: Closure(bool): array<string, mixed>}>  $steps
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    private function runSteps(array $steps, bool $apply): array
    {
        $rows = [];

        foreach ($steps as $key => $step) {
            $startedAt = microtime(true);

            try {
                $report = ($step['run'])($apply);
            } catch (Throwable $exception) {
                $rows[] = [$key, $step['label'], 'FAILED', $this->elapsed($startedAt), ''];
                $this->render($rows);
                $this->components->error("Step '{$key}' failed, nothing after it ran: ".$exception->getMessage());
                $this->components->warn($apply
                    ? 'Fix the cause, then re-run the full selected apply.'
                    : "Fix the cause, then resume with --from={$key}."
                );

                throw $exception;
            }

            $rows[] = [$key, $step['label'], 'ok', $this->elapsed($startedAt), $this->summarise($report)];
        }

        return $rows;
    }

    /**
     * @return array<string, array{label: string, run: Closure(bool): array<string, mixed>}>
     */
    private function steps(string $source, string $uploads, string $supportUploads): array
    {
        $simple = static fn (string $class): Closure => static fn (bool $apply): array => $apply
            ? $class::make($source)->apply()
            : $class::make($source)->preview();

        return [
            'education' => [
                'label' => 'Education catalog (grades, subjects, levels, topics)',
                'run' => static fn (bool $apply): array => $apply
                    ? EducationCatalogSqlImporter::make($source)->import(clearExisting: true)
                    : EducationCatalogSqlImporter::make($source)->preview(),
            ],
            'users' => [
                'label' => 'Users, profiles, social accounts, subscriptions',
                'run' => $simple(LegacyUsersSqlImporter::class),
            ],
            'billing' => [
                'label' => 'Payments, intents, provider transactions, withdrawals',
                'run' => $simple(LegacyBillingSqlImporter::class),
            ],
            'support' => [
                'label' => 'Support tickets, messages, events, attachments',
                'run' => static fn (bool $apply): array => $apply
                    ? LegacySupportSqlImporter::make($source, $supportUploads)->apply()
                    : LegacySupportSqlImporter::make($source, $supportUploads)->preview(),
            ],
            'tug-content' => [
                'label' => 'Tug-of-war sets and questions',
                'run' => $simple(LegacyTugContentSqlImporter::class),
            ],
            'tickets' => [
                'label' => 'Ticket sets and questions',
                'run' => $simple(LegacyTicketsSqlImporter::class),
            ],
            'quiz' => [
                'label' => 'Jeopardy boards',
                'run' => $simple(LegacyQuizSqlImporter::class),
            ],
            'true-false' => [
                'label' => 'True/false sets',
                'run' => $simple(LegacyTrueFalseSqlImporter::class),
            ],
            'find-pair' => [
                'label' => 'Match-pairs sets',
                'run' => $simple(LegacyFindPairSqlImporter::class),
            ],
            'grouping' => [
                'label' => 'Grouping tasks, groups and elements',
                'run' => $simple(LegacyGroupingSqlImporter::class),
            ],
            'baraban-rosters' => [
                'label' => 'Wheel rosters and students',
                'run' => $simple(LegacyBarabanRosterSqlImporter::class),
            ],
            'saved-items' => [
                'label' => 'Saved crosswords and worksheets',
                'run' => $simple(LegacySavedItemsSqlImporter::class),
            ],
            'topic-tasks' => [
                'label' => 'Topic tasks (needs education + users)',
                'run' => $simple(LegacyTopicTasksSqlImporter::class),
            ],
            'free-game-analytics' => [
                'label' => 'Free game rankings and daily analytics',
                'run' => $simple(LegacyFreeGameAnalyticsSqlImporter::class),
            ],
            'game-media' => [
                'label' => 'Game images into media_assets (must follow every game step)',
                'run' => static fn (bool $apply): array => $apply
                    ? LegacyGameMediaImporter::make($uploads)->apply()
                    : LegacyGameMediaImporter::make($uploads)->preview(),
            ],
            'normalize' => [
                'label' => 'Strip legacy markers from imported rows',
                'run' => static fn (bool $apply): array => $apply
                    ? app(ImportedDataNormalizer::class)->apply()
                    : app(ImportedDataNormalizer::class)->preview(),
            ],
        ];
    }

    /**
     * @param  array<string, array{label: string, run: Closure(bool): array<string, mixed>}>  $steps
     * @return array<string, array{label: string, run: Closure(bool): array<string, mixed>}>
     */
    private function selectedSteps(array $steps): array
    {
        $only = array_values(array_filter(array_map('strval', (array) $this->option('only'))));
        $skip = array_values(array_filter(array_map('strval', (array) $this->option('skip'))));
        $from = $this->option('from');

        foreach ([...$only, ...$skip, ...(is_string($from) && $from !== '' ? [$from] : [])] as $key) {
            if (! isset($steps[$key])) {
                $this->components->error("Unknown step '{$key}'. Known: ".implode(', ', array_keys($steps)));

                return [];
            }
        }

        if (is_string($from) && $from !== '') {
            $steps = array_slice($steps, (int) array_search($from, array_keys($steps), true), preserve_keys: true);
        }

        if ($only !== []) {
            $steps = array_intersect_key($steps, array_flip($only));
        }

        return array_diff_key($steps, array_flip($skip));
    }

    /**
     * @param  array<string, array{label: string, run: Closure(bool): array<string, mixed>}>  $steps
     */
    private function confirmApply(array $steps): bool
    {
        $irreversible = array_intersect(self::IRREVERSIBLE_STEPS, array_keys($steps));

        if ($irreversible !== []) {
            $this->components->warn(
                'These steps refuse a second apply and cannot be undone by re-running: '
                .implode(', ', $irreversible).'. Take a database dump first.'
            );
        }

        return $this->confirm('Apply every selected step now?', false);
    }

    /**
     * Importer reports are nested and shaped per importer. Rather than teach this command
     * sixteen report formats, flatten and show the non-zero numbers.
     *
     * @param  array<string, mixed>  $report
     */
    private function summarise(array $report, string $prefix = '', int $depth = 0): string
    {
        $parts = [];

        foreach ($report as $key => $value) {
            $label = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value) && $depth < 2) {
                $nested = $this->summarise($value, $label, $depth + 1);
                if ($nested !== '') {
                    $parts[] = $nested;
                }

                continue;
            }

            if (is_int($value) && $value > 0) {
                $parts[] = $label.'='.$value;
            }
        }

        return implode(' ', array_slice($parts, 0, $depth === 0 ? 6 : 6));
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string}>  $rows
     */
    private function render(array $rows): void
    {
        $this->table(['Step', 'What it moves', 'Status', 'Time', 'Report'], $rows);
    }

    private function elapsed(float $startedAt): string
    {
        return number_format(microtime(true) - $startedAt, 1).'s';
    }
}
