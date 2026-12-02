<?php

namespace App\Console\Commands;

use App\Models\LegacyUsername;
use App\Support\LegacySqlDumpReader;
use App\Support\LegacyUsernameRecoverer;
use Illuminate\Console\Command;
use Throwable;

/**
 * Re-decides every live recovered alias against the legacy site's own inventory.
 *
 * The matcher can only see the sets the import carried, and the import drops a
 * set holding no questions, so a rival owning the same slug with an empty set
 * never competes and a tie reads as a unique owner. The dump still holds it, so
 * this pass is the only evidence that separates the two. Read-only.
 */
final class VerifyRecoveredLegacyUsernamesCommand extends Command
{
    protected $signature = 'legacy:verify-recovered-usernames
        {dump? : Path to the legacy mysqldump (default tmp/edugames.sql)}
        {--source= : The Search Console 404 export the aliases were recovered from}';

    protected $description = 'Re-decide every live recovered legacy username against the full legacy inventory in the dump';

    /**
     * Every legacy table the `/{username}/{slug}` route served, with the column
     * contract `LegacySqlDumpReader` fails closed on and its slug column.
     *
     * @var array<string, array{columns: list<string>, slug: string}>
     */
    private const SLUG_TABLES = [
        'subjects' => [
            'columns' => ['id', 'user_id', 'name', 'slug', 'created_at', 'updated_at'],
            'slug' => 'slug',
        ],
        'find_pair_subjects' => [
            'columns' => ['id', 'user_id', 'name', 'slug', 'created_at', 'updated_at'],
            'slug' => 'slug',
        ],
        'true_false_subjects' => [
            'columns' => ['id', 'user_id', 'name', 'slug', 'created_at', 'updated_at'],
            'slug' => 'slug',
        ],
        'ticket_topics' => [
            'columns' => ['id', 'user_id', 'name', 'slug', 'created_at', 'updated_at'],
            'slug' => 'slug',
        ],
        'quiz_subjects' => [
            'columns' => ['id', 'user_id', 'name', 'slug', 'description', 'board_rows', 'created_at', 'updated_at'],
            'slug' => 'slug',
        ],
        'online_quiz_subjects' => [
            'columns' => ['id', 'user_id', 'name', 'slug', 'description', 'is_active', 'created_at', 'updated_at'],
            'slug' => 'slug',
        ],
        'grouping_tasks' => [
            'columns' => ['id', 'user_id', 'task_slug', 'task_name', 'task_description', 'created_at', 'updated_at'],
            'slug' => 'task_slug',
        ],
    ];

    public function handle(): int
    {
        try {
            $dump = $this->argument('dump');

            $reader = new LegacySqlDumpReader(LegacySqlDumpReader::resolvePath(
                $dump === null ? null : (string) $dump,
                'tmp/edugames.sql',
            ));

            $reader->assertReadable('Legacy SQL dump');

            $recoverer = LegacyUsernameRecoverer::make((string) $this->option('source'));
            $wanted = $recoverer->wanted();

            $aliases = LegacyUsername::query()
                ->whereNull('retired_at')
                ->orderBy('old_username')
                ->get(['old_username', 'user_id', 'matched_slugs']);

            if ($aliases->isEmpty()) {
                $this->components->warn('No live recovered aliases to verify.');

                return self::SUCCESS;
            }

            [$index, $counts] = $this->legacyIndex($reader);

            $this->table(
                ['Legacy table', 'Rows read'],
                array_map(
                    static fn (string $table, int $rows): array => [$table, (string) $rows],
                    array_keys($counts),
                    array_values($counts),
                ),
            );

            $verdicts = [];
            $missingEvidence = [];

            foreach ($aliases as $alias) {
                $slugs = $wanted[$alias->old_username] ?? null;

                if ($slugs === null) {
                    $missingEvidence[] = $alias->old_username;

                    continue;
                }

                $owner = $recoverer->owner($alias->old_username, $slugs, $index);

                $verdicts[$alias->old_username] = [
                    'tier' => count($slugs) > 1 ? 'multi-slug' : 'single-slug',
                    'verdict' => match (true) {
                        $owner === null => 'no-candidate',
                        $owner === 0 => 'ambiguous',
                        $owner === $alias->user_id => 'confirmed',
                        default => 'disproven',
                    },
                ];
            }

            return $this->report($verdicts, $missingEvidence, $recoverer);
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * The legacy slug index in the shape `owner()` reads. The dump's slug is the
     * one the URL carried verbatim: the `-{legacy id}` suffix the importer appends
     * does not exist here, so nothing is stripped.
     *
     * @return array{0: array<string, list<array{owner: int, created: int}>>, 1: array<string, int>}
     */
    private function legacyIndex(LegacySqlDumpReader $reader): array
    {
        $index = [];
        $counts = [];

        foreach (self::SLUG_TABLES as $table => $contract) {
            $rows = 0;

            foreach ($reader->rows($table, $contract['columns']) as $row) {
                $rows++;
                $slug = mb_strtolower(trim((string) ($row[$contract['slug']] ?? '')));

                if ($slug === '') {
                    continue;
                }

                $index[$slug][] = [
                    'owner' => (int) $row['user_id'],
                    'created' => (int) strtotime((string) $row['created_at']),
                ];
            }

            $counts[$table] = $rows;
        }

        return [$index, $counts];
    }

    /**
     * @param  array<string, array{tier: string, verdict: string}>  $verdicts
     * @param  list<string>  $missingEvidence
     */
    private function report(array $verdicts, array $missingEvidence, LegacyUsernameRecoverer $recoverer): int
    {
        $order = ['confirmed', 'disproven', 'ambiguous', 'no-candidate'];
        $tally = [];

        foreach (['multi-slug', 'single-slug'] as $tier) {
            foreach ($order as $verdict) {
                $tally[$tier][$verdict] = 0;
            }
        }

        foreach ($verdicts as $row) {
            $tally[$row['tier']][$row['verdict']]++;
        }

        $this->table(
            ['Tier', 'Rows', 'Confirmed', 'Disproven', 'Ambiguous', 'No candidate'],
            array_map(static function (string $tier) use ($tally, $order): array {
                $counts = $tally[$tier];

                return [
                    $tier,
                    (string) array_sum($counts),
                    ...array_map(static fn (string $verdict): string => (string) $counts[$verdict], $order),
                ];
            }, ['multi-slug', 'single-slug']),
        );

        $retire = array_keys(array_filter($verdicts, static fn (array $row): bool => $row['verdict'] !== 'confirmed'));
        $confirmed = count($verdicts) - count($retire);

        $this->newLine();
        $this->components->info($confirmed.' of '.count($verdicts).' live aliases are confirmed against the legacy inventory.');

        // Every live alias was recovered from an export, so one the export does not name means
        // the wrong export was passed: the gate refuses rather than reporting zero of zero.
        if ($missingEvidence !== []) {
            $this->components->error(
                count($missingEvidence).' alias(es) name no URL in '.$recoverer->source()
                .' and could not be re-decided — pass the export the recovery used: '.implode(' ', $missingEvidence)
            );

            return self::FAILURE;
        }

        if ($retire === []) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->error(count($retire).' alias(es) do not survive the full inventory and must be withdrawn:');
        $this->line('  '.implode(' ', $retire));
        $this->newLine();
        $this->components->warn('Withdraw each with legacy:retire-username <name> --apply, then config:clear and legacy:build-redirects --apply.');

        return self::FAILURE;
    }
}
