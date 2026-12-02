<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SplFileObject;

/**
 * Reconciles an applied legacy migration against the dump it came from.
 *
 * The dump is a live export and changes every time it is retaken, so a frozen baseline
 * in a document goes stale the moment someone re-exports. This counts the dump in hand
 * instead, and pairs that with the invariants that must hold whatever the counts say.
 *
 * Read-only: it opens the dump for reading and issues SELECTs. It writes nothing.
 */
final class LegacyMigrationVerifier
{
    /**
     * Legacy content sets are addressed by a four-character prefix on `public_id`.
     * `LTKG` is the topic-less ticket group namespace; it shares its domain with `LTCK`.
     */
    private const SET_PREFIXES = [
        'tug_of_war' => ['LCST'],
        'tickets' => ['LTCK', 'LTKG'],
        'jeopardy' => ['LQZS'],
        'true_false' => ['LTFS'],
        'match_pairs' => ['LFPS'],
        'grouping' => ['LGRP'],
    ];

    /**
     * Payload keys the SQL importers leave behind for the media importer. Any survivor
     * after step 15 is an image that never reached media_assets.
     */
    private const MEDIA_MARKERS = [
        'pending_media_path',
        'legacy_media',
        'pending_background_path',
        'legacy_background',
    ];

    public function __construct(
        private readonly string $sqlPath,
    ) {}

    public static function make(?string $path = null): self
    {
        return new self(LegacySqlDumpReader::resolvePath($path, 'tmp/edugames.sql'));
    }

    public function path(): string
    {
        return $this->sqlPath;
    }

    /**
     * Pass `$dumpCounts` to reuse a count taken earlier. The orchestrator does this so the
     * hundred-megabyte parse happens before it opens the apply transaction: the parse touches
     * no database, and running it inside would hold undo and every metadata lock for its duration.
     *
     * @param  array<string, int>|null  $dumpCounts
     * @return array{coverage: list<array<string, mixed>>, invariants: list<array<string, mixed>>, failures: int, warnings: int}
     */
    public function verify(?array $dumpCounts = null): array
    {
        $dump = $dumpCounts ?? $this->dumpCounts();

        $coverage = $this->coverage($dump, $this->countryPreferenceUserIds());
        $invariants = $this->invariants();

        $failures = count(array_filter($coverage, static fn (array $r): bool => $r['status'] === 'FAIL'))
            + count(array_filter($invariants, static fn (array $r): bool => $r['status'] === 'FAIL'));
        $warnings = count(array_filter($coverage, static fn (array $r): bool => $r['status'] === 'WARN'))
            + count(array_filter($invariants, static fn (array $r): bool => $r['status'] === 'WARN'));

        return [
            'coverage' => $coverage,
            'invariants' => $invariants,
            'failures' => $failures,
            'warnings' => $warnings,
        ];
    }

    /**
     * One streaming pass over the dump, counting the top-level tuples of every INSERT.
     * Parsing each value through LegacySqlDumpReader would mean one pass per table over
     * a hundred-megabyte file; the tuple count is all this needs.
     *
     * @return array<string, int>
     */
    public function dumpCounts(): array
    {
        $counts = [];
        $file = new SplFileObject($this->sqlPath, 'rb');
        $statement = null;
        $table = null;

        foreach ($file as $line) {
            if (! is_string($line)) {
                continue;
            }

            if ($statement === null) {
                if (! preg_match('/^INSERT INTO `([a-z0-9_]+)`/i', $line, $matches)) {
                    continue;
                }

                $table = $matches[1];
                $statement = $line;
            } else {
                $statement .= $line;
            }

            if (! str_ends_with(rtrim($line), ';')) {
                continue;
            }

            $counts[$table] = ($counts[$table] ?? 0) + $this->countTuples($statement);
            $statement = null;
            $table = null;
        }

        return $counts;
    }

    private function countTuples(string $statement): int
    {
        $start = strpos($statement, ' VALUES');

        if ($start === false) {
            return 0;
        }

        $count = 0;
        $depth = 0;
        $inString = false;
        $escaped = false;

        for ($i = $start + 7, $length = strlen($statement); $i < $length; $i++) {
            $character = $statement[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === chr(92)) {
                    $escaped = true;
                } elseif ($character === "'") {
                    $inString = false;
                }

                continue;
            }

            if ($character === "'") {
                $inString = true;
            } elseif ($character === '(') {
                if ($depth === 0) {
                    $count++;
                }
                $depth++;
            } elseif ($character === ')') {
                $depth--;
            }
        }

        return $count;
    }

    /**
     * @param  array<string, int>  $dump
     * @param  list<int>  $countryPreferenceUserIds
     * @return list<array<string, mixed>>
     */
    private function coverage(array $dump, array $countryPreferenceUserIds): array
    {
        $rows = [];

        $add = function (string $domain, string $source, int $expected, int $actual, bool $exact, string $note = '') use (&$rows): void {
            $status = $actual === $expected
                ? 'OK'
                : ($exact ? 'FAIL' : ($actual > $expected ? 'FAIL' : 'WARN'));

            $rows[] = [
                'domain' => $domain,
                'source' => $source,
                'dump' => $expected,
                'database' => $actual,
                'status' => $status,
                'note' => $note,
            ];
        };

        // The catalog imports every source row; anything less is a lost grade or topic.
        $add('education grades', 'edu_grades', $dump['edu_grades'] ?? 0, $this->count('education_grades'), true);
        $add('education subjects', 'edu_subjects', $dump['edu_subjects'] ?? 0, $this->count('education_subjects'), true);
        $add('education topics', 'edu_topics', $dump['edu_topics'] ?? 0, $this->count('education_topics'), true);
        $add('education subject levels', 'edu_subject_levels', $dump['edu_subject_levels'] ?? 0, $this->count('education_subject_levels'), true,
            'a surplus means rows stranded on a grade that moved');

        // Every legacy user is written; the id is preserved, so this is an exact identity.
        $add('users', 'users', $dump['users'] ?? 0, $this->count('users'), true);

        // The rest legitimately drop rows (missing owner, free plan, unsupported type), so a
        // shortfall is information and only a surplus is a defect.
        $add('profiles', 'user_country_preferences', $dump['user_country_preferences'] ?? 0, $this->countProfilesFor($countryPreferenceUserIds), false,
            'one profile per user holding a country preference');
        $add('subscriptions', 'users (paid plans)', $dump['users'] ?? 0, $this->countWhere('subscriptions', ['source' => 'import']), false,
            'free legacy plans are skipped by design');
        $add('payments', 'payments', $dump['payments'] ?? 0, $this->countPrefixed('payments', 'LPAY'), false);
        $add('payment intents', 'payment_intents', $dump['payment_intents'] ?? 0, $this->countPrefixed('payment_intents', 'LINT'), false);
        $add('withdrawals', 'withdrawals', $dump['withdrawals'] ?? 0, $this->countPrefixed('withdrawals', 'LWDR'), false);
        $add('provider transactions', 'click/paynet/global_pay',
            ($dump['click_shop_transactions'] ?? 0) + ($dump['paynet_transactions'] ?? 0) + ($dump['global_pay_transactions'] ?? 0),
            $this->countLike('payment_transactions', 'idempotency_key', 'import-%'), false);

        $add('support tickets', 'support_tickets', $dump['support_tickets'] ?? 0, $this->countPrefixed('support_tickets', 'LSPT'), false);
        $add('support messages', 'support_ticket_messages', $dump['support_ticket_messages'] ?? 0, $this->count('support_messages'), false);
        $add('support attachments', 'support_ticket_attachments', $dump['support_ticket_attachments'] ?? 0, $this->count('support_attachments'), false);

        $add('baraban rosters', 'wheel_rosters', $dump['wheel_rosters'] ?? 0, $this->count('baraban_rosters'), false,
            'deduplicated per owner and class name');
        $add('saved items', 'saved_items', $dump['saved_items'] ?? 0,
            $this->countIn('saved_items', 'item_type', ['crossword', 'worksheet']), false,
            'only crossword and worksheet are supported');
        $add('topic tasks', 'topic_tasks', $dump['topic_tasks'] ?? 0,
            $this->countIn('saved_items', 'item_type', ['topic']), false);

        foreach (self::SET_PREFIXES as $game => $prefixes) {
            $rows[] = [
                'domain' => "content sets ({$game})",
                'source' => implode(' + ', $prefixes),
                'dump' => -1,
                'database' => $this->countAnyPrefix('content_sets', $prefixes),
                'status' => 'INFO',
                'note' => 'set count depends on owner resolution; compare against the run report',
            ];
        }

        return $rows;
    }

    /**
     * @return list<int>
     */
    private function countryPreferenceUserIds(): array
    {
        $reader = new LegacySqlDumpReader($this->sqlPath);
        $ids = [];

        foreach ($reader->rows('user_country_preferences', [
            'user_id',
            'country_code',
            'created_at',
            'updated_at',
        ]) as $row) {
            $ids[] = (int) ($row['user_id'] ?? 0);
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Conditions that must hold no matter what the counts say. Each is a defect, not a
     * difference of opinion about which rows were importable.
     *
     * @return list<array<string, mixed>>
     */
    private function invariants(): array
    {
        $rows = [];

        $add = static function (string $check, int $offenders, string $meaning, string $status = 'FAIL') use (&$rows): void {
            $rows[] = [
                'check' => $check,
                'offenders' => $offenders,
                'status' => $offenders === 0 ? 'OK' : $status,
                'meaning' => $meaning,
            ];
        };

        $add(
            'content items still carrying a media marker',
            $this->itemsWithMediaMarker(),
            'legacy:import-game-media has not run, or an image never reached media_assets',
            'WARN',
        );

        $add(
            'topics whose grade_number disagrees with their grade',
            $this->gradeNumberDrift('education_topics'),
            'two source grades were folded into one row',
        );

        $add(
            'subject levels whose grade_number disagrees with their grade',
            $this->gradeNumberDrift('education_subject_levels'),
            'rows stranded on a grade that moved underneath them',
        );

        $add(
            'grades sharing a number',
            $this->duplicateGradeNumbers(),
            'the catalog cannot address one of them',
        );

        $add(
            'imported subscriptions with no plan',
            $this->countWhereNull('subscriptions', 'plan_id', ['source' => 'import']),
            'an entitlement with no plan resolves permissively downstream',
        );

        $add(
            'imported payments with no owner',
            $this->prefixedWithNullColumn('payments', 'LPAY', 'user_id'),
            'a payment nobody owns cannot be refunded or reconciled',
        );

        $add(
            'media assets on the local disk while the CDN is enabled',
            $this->localMediaWhileCdnEnabled(),
            'run media:push-to-cdn, or these are served from the application origin',
            'WARN',
        );

        return $rows;
    }

    private function itemsWithMediaMarker(): int
    {
        if (! Schema::hasTable('content_items')) {
            return 0;
        }

        $query = DB::table('content_items');

        $query->where(function ($outer): void {
            foreach (self::MEDIA_MARKERS as $index => $marker) {
                $method = $index === 0 ? 'where' : 'orWhere';
                $outer->{$method}('answer_payload', 'like', '%"'.$marker.'"%');
            }
        });

        return $query->count();
    }

    private function gradeNumberDrift(string $table): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasTable('education_grades')) {
            return 0;
        }

        return DB::table($table.' as t')
            ->join('education_grades as g', 'g.id', '=', 't.grade_id')
            ->whereNotNull('t.grade_number')
            ->whereNotNull('g.number')
            ->whereColumn('t.grade_number', '!=', 'g.number')
            ->count();
    }

    private function duplicateGradeNumbers(): int
    {
        if (! Schema::hasTable('education_grades')) {
            return 0;
        }

        return DB::query()
            ->fromSub(
                DB::table('education_grades')
                    ->select('number')
                    ->whereNotNull('number')
                    ->groupBy('number')
                    ->havingRaw('COUNT(*) > 1'),
                'duplicates'
            )
            ->count();
    }

    private function localMediaWhileCdnEnabled(): int
    {
        if (! Schema::hasTable('media_assets') || ! (bool) config('edugames.media.cdn.enabled', false)) {
            return 0;
        }

        return DB::table('media_assets')->where('disk', '!=', 'cdn')->whereNull('deleted_at')->count();
    }

    private function count(string $table): int
    {
        return Schema::hasTable($table) ? DB::table($table)->count() : 0;
    }

    /**
     * @param  array<string, mixed>  $where
     */
    private function countWhere(string $table, array $where): int
    {
        return Schema::hasTable($table) ? DB::table($table)->where($where)->count() : 0;
    }

    /**
     * @param  list<int>  $userIds
     */
    private function countProfilesFor(array $userIds): int
    {
        if (! Schema::hasTable('profiles') || $userIds === []) {
            return 0;
        }

        return DB::table('profiles')->whereIn('user_id', $userIds)->count();
    }

    /**
     * @param  array<string, mixed>  $where
     */
    private function countWhereNull(string $table, string $column, array $where): int
    {
        return Schema::hasTable($table) ? DB::table($table)->where($where)->whereNull($column)->count() : 0;
    }

    /**
     * @param  list<string>  $values
     */
    private function countIn(string $table, string $column, array $values): int
    {
        return Schema::hasTable($table) ? DB::table($table)->whereIn($column, $values)->count() : 0;
    }

    private function countLike(string $table, string $column, string $pattern): int
    {
        return Schema::hasTable($table) ? DB::table($table)->where($column, 'like', $pattern)->count() : 0;
    }

    private function countPrefixed(string $table, string $prefix): int
    {
        return $this->countLike($table, 'public_id', $prefix.'%');
    }

    /**
     * @param  list<string>  $prefixes
     */
    private function countAnyPrefix(string $table, array $prefixes): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        return DB::table($table)
            ->where(function ($query) use ($prefixes): void {
                foreach ($prefixes as $index => $prefix) {
                    $method = $index === 0 ? 'where' : 'orWhere';
                    $query->{$method}('public_id', 'like', $prefix.'%');
                }
            })
            ->count();
    }

    private function prefixedWithNullColumn(string $table, string $prefix, string $column): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        return DB::table($table)
            ->where('public_id', 'like', $prefix.'%')
            ->whereNull($column)
            ->count();
    }
}
