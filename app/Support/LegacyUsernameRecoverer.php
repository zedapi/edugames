<?php

namespace App\Support;

use App\Models\LegacyUsername;
use App\Services\Games\GameContentService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Recovers the legacy usernames the old site overwrote in place, so a URL that
 * carried one can be mapped back to the account that still owns its content.
 *
 * The old site kept no rename history: a change replaced the column and every
 * indexed `/{username}/{set-slug}` URL became a permanent 404. What survives is
 * the set of slugs each URL named, and slugs stayed with the account, so an old
 * username is identified by the account that owns every slug seen beneath it.
 */
final class LegacyUsernameRecoverer
{
    private const DEFAULT_SOURCE = 'tmp/gsc-404.csv';

    /**
     * The default location of the block list every sign-up path reads, relative to
     * `storage_path()`. `config/legacy_usernames.php` resolves it into `path`, which
     * is what both the writer here and the reader there use, so they cannot drift.
     */
    public const BLOCK_LIST_PATH = 'app/legacy/reserved-usernames.json';

    /**
     * When the legacy site renamed its Google accounts in bulk. A URL shaped
     * `/userNNNNNN/...` addressed an account that stopped answering to that name
     * at this moment, so a set created after it cannot be the one the URL named.
     */
    public const GOOGLE_RENAME_AT = '2026-03-31 12:16:49';

    /** The shape that rename generated when it could not derive a name from the account. */
    private const MIGRATION_SHAPED = '/^user\d{6}$/';

    /** @var array{report: array<string, mixed>, rows: list<array<string, mixed>>}|null */
    private ?array $analysis = null;

    public function __construct(
        private readonly string $sourcePath,
        private readonly string $renamedAt,
    ) {}

    public static function make(?string $sourcePath = null, ?string $renamedAt = null): self
    {
        return new self(
            $sourcePath !== null && $sourcePath !== '' ? $sourcePath : base_path(self::DEFAULT_SOURCE),
            $renamedAt !== null && $renamedAt !== '' ? $renamedAt : self::GOOGLE_RENAME_AT,
        );
    }

    public function source(): string
    {
        return $this->sourcePath;
    }

    /**
     * The slugs each old username carried, as the export records them. Exposed so
     * a verification pass re-decides the same names against another inventory
     * without a second reader of the export drifting from this one.
     *
     * @return array<string, array<string, int>>
     */
    public function wanted(): array
    {
        return $this->readSource()['wanted'];
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        return $this->analyse()['report'];
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(): array
    {
        $analysis = $this->analyse();

        // Additive only: a run that no longer resolves a name leaves its row alone
        // rather than withdrawing it, so a narrower export cannot quietly unmap
        // what a wider one recovered. Withdrawal is the `retired_at` stamp.
        DB::transaction(function () use ($analysis): void {
            foreach (array_chunk($analysis['rows'], 500) as $chunk) {
                LegacyUsername::query()->upsert(
                    array_map(static fn (array $row): array => [
                        ...$row,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ], $chunk),
                    ['old_username'],
                    // `user_id` is deliberately absent: an established alias is never
                    // silently re-pointed at another account by a later run, so moving
                    // one takes an explicit retire first.
                    ['source', 'matched_slugs', 'updated_at'],
                );
            }
        });

        $live = LegacyUsername::query()
            ->whereNull('retired_at')
            ->orderBy('old_username')
            ->pluck('old_username')
            ->all();

        return [
            ...$analysis['report'],
            'persisted' => count($analysis['rows']),
            'live_rows' => count($live),
            'block_list' => $this->writeBlockList($live),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function dropCollidingOwners(array $rows): array
    {
        $byOwner = [];

        foreach ($rows as $row) {
            $byOwner[$row['user_id']][] = $row['old_username'];
        }

        $collided = [];

        foreach ($byOwner as $names) {
            if (count($names) > 1) {
                $collided = [...$collided, ...$names];
            }
        }

        if ($collided === []) {
            return [$rows, []];
        }

        $refused = array_flip($collided);

        return [
            array_values(array_filter($rows, static fn (array $row): bool => ! isset($refused[$row['old_username']]))),
            $collided,
        ];
    }

    /**
     * The block list every sign-up path reads. It is written from the live rows
     * rather than from this run's, so a retired name disappears and a name an
     * earlier run recovered is not dropped by a narrower export.
     *
     * @param  list<string>  $names
     */
    private function writeBlockList(array $names): string
    {
        $path = (string) config('legacy_usernames.path', storage_path(self::BLOCK_LIST_PATH));
        $directory = dirname($path);

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        file_put_contents($path, json_encode($names, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    /**
     * @return array{report: array<string, mixed>, rows: list<array<string, mixed>>}
     */
    private function analyse(): array
    {
        if ($this->analysis !== null) {
            return $this->analysis;
        }

        ['wanted' => $wanted, 'urls' => $urls, 'skipped' => $skipped] = $this->readSource();
        $dead = $this->dropLiveUsernames($wanted);
        $liveNames = count($wanted) - count($dead);
        $index = $this->slugIndex();

        $rows = [];
        $ambiguous = [];
        $unmatched = [];
        $resolvedUrls = 0;

        foreach ($dead as $username => $slugs) {
            $owner = $this->owner($username, $slugs, $index);

            if ($owner === null) {
                $unmatched[] = $username;

                continue;
            }

            if ($owner === 0) {
                $ambiguous[] = $username;

                continue;
            }

            $rows[] = [
                'old_username' => $username,
                'user_id' => $owner,
                'source' => 'slug-set',
                'matched_slugs' => count($slugs),
            ];
            $resolvedUrls += count($slugs);
        }

        // The bulk rename gave an account one name, so two old names resolving to one
        // account means at most one of them is right. Both are refused: keeping the
        // better-evidenced one would be the guess this matcher does not make.
        [$rows, $collided] = $this->dropCollidingOwners($rows);

        foreach ($collided as $username) {
            $ambiguous[] = $username;
            $resolvedUrls -= count($dead[$username]);
        }

        return $this->analysis = [
            'rows' => $rows,
            'report' => [
                'source' => $this->sourcePath,
                'renamed_at' => $this->renamedAt,
                'urls_read' => $urls,
                'urls_skipped' => $skipped,
                'usernames' => count($wanted),
                'live_usernames' => $liveNames,
                'dead_usernames' => count($dead),
                'resolved' => count($rows),
                'resolved_urls' => $resolvedUrls,
                'resolved_multi_slug' => count(array_filter($rows, static fn (array $row): bool => $row['matched_slugs'] > 1)),
                'ambiguous' => count($ambiguous),
                'unmatched' => count($unmatched),
                'ambiguous_sample' => array_slice($ambiguous, 0, 20),
                'unmatched_sample' => array_slice($unmatched, 0, 20),
            ],
        ];
    }

    /**
     * Reads the Search Console export: one `URL,last crawled` row per line. The
     * crawl stamp is kept as the latest moment the URL is known to have been
     * addressed, which is what rules a later-created set out as its target.
     *
     * @return array{wanted: array<string, array<string, int>>, urls: int, skipped: int}
     */
    private function readSource(): array
    {
        if (! is_file($this->sourcePath)) {
            throw new RuntimeException('Legacy 404 export not found: '.$this->sourcePath);
        }

        $handle = fopen($this->sourcePath, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Legacy 404 export is unreadable: '.$this->sourcePath);
        }

        $wanted = [];
        $urls = 0;
        $skipped = 0;

        while (($row = fgetcsv($handle, 4096, ',', '"', '')) !== false) {
            $url = trim((string) ($row[0] ?? ''));

            if ($url === '' || ! str_starts_with(mb_strtolower($url), 'http')) {
                continue;
            }

            $urls++;
            $pair = $this->teacherPath($url);

            if ($pair === null) {
                $skipped++;

                continue;
            }

            [$username, $slug] = $pair;
            $crawled = strtotime(trim((string) ($row[1] ?? '')).' 23:59:59');
            $seen = $crawled === false ? PHP_INT_MAX : $crawled;
            $wanted[$username][$slug] = min($wanted[$username][$slug] ?? PHP_INT_MAX, $seen);
        }

        fclose($handle);

        return ['wanted' => $wanted, 'urls' => $urls, 'skipped' => $skipped];
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function teacherPath(string $url): ?array
    {
        $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));

        // The Search Console property also covers staging and a subdomain the
        // rewrite never served; a path from either names content this map cannot
        // claim, so the host is checked before the shape.
        if ($host !== 'edugames.uz' && $host !== 'www.edugames.uz') {
            return null;
        }

        $segments = array_values(array_filter(
            explode('/', (string) parse_url($url, PHP_URL_PATH)),
            static fn (string $segment): bool => $segment !== '',
        ));

        if (count($segments) !== 2) {
            return null;
        }

        $username = mb_strtolower(rawurldecode($segments[0]));
        $slug = mb_strtolower(rawurldecode($segments[1]));

        if (! LegacyUsername::isRecoverableName($username)) {
            return null;
        }

        return [$username, $slug];
    }

    /**
     * A name someone answers to today is not recoverable history: the live account
     * owns it, and the legacy lookup put that row first as well.
     *
     * @param  array<string, array<string, int>>  $wanted
     * @return array<string, array<string, int>>
     */
    private function dropLiveUsernames(array $wanted): array
    {
        $live = [];

        foreach (array_chunk(array_keys($wanted), 500) as $chunk) {
            DB::table('users')
                ->select('username')
                ->whereIn('username', $chunk)
                ->pluck('username')
                ->each(function (?string $username) use (&$live): void {
                    $live[mb_strtolower((string) $username)] = true;
                });
        }

        return array_diff_key($wanted, $live);
    }

    /**
     * Every publishable set, keyed by the slug base the legacy URL carried. The
     * importer appends the legacy id, so the base is what the old path named.
     *
     * @return array<string, list<array{owner: int, created: int}>>
     */
    private function slugIndex(): array
    {
        $index = [];

        DB::table('content_sets')
            ->select(['id', 'owner_id', 'slug', 'created_at'])
            ->where('type', GameContentService::SET_TYPE)
            ->where('status', 'published')
            ->where('visibility', GameContentService::VISIBILITY_PUBLIC)
            ->whereNull('deleted_at')
            ->whereNotNull('uuid')
            ->orderBy('id')
            ->chunkById(1000, function ($rows) use (&$index): void {
                foreach ($rows as $row) {
                    $base = mb_strtolower((string) preg_replace('/-\d+$/', '', (string) $row->slug));

                    if ($base === '') {
                        continue;
                    }

                    $index[$base][] = [
                        'owner' => (int) $row->owner_id,
                        'created' => (int) strtotime((string) $row->created_at),
                    ];
                }
            });

        return $index;
    }

    /**
     * The owner id when one account owns every slug the old name carried and no
     * other account matches as many; `0` when the evidence ties or only covers
     * part of the set, `null` when nothing survives the date test.
     *
     * The index is a parameter, not a lookup, so the same decision can be re-run
     * against the legacy dump's own inventory — the one `slugIndex()` cannot see,
     * because the import drops a set that holds no questions.
     *
     * @param  array<string, int>  $slugs
     * @param  array<string, list<array{owner: int, created: int}>>  $index
     */
    public function owner(string $username, array $slugs, array $index): ?int
    {
        $ceiling = preg_match(self::MIGRATION_SHAPED, $username) === 1
            ? (int) strtotime($this->renamedAt)
            : null;

        $score = [];

        foreach ($slugs as $slug => $crawledBy) {
            $limit = $ceiling ?? $crawledBy;
            $owners = [];

            foreach ($index[$slug] ?? [] as $candidate) {
                if ($candidate['created'] > $limit) {
                    continue;
                }

                $owners[$candidate['owner']] = true;
            }

            foreach (array_keys($owners) as $owner) {
                $score[$owner] = ($score[$owner] ?? 0) + 1;
            }
        }

        if ($score === []) {
            return null;
        }

        $best = max($score);

        // A partial cover is a different teacher: the old name carried every one
        // of those slugs, so an owner missing any of them did not hold it.
        if ($best < count($slugs)) {
            return 0;
        }

        $winners = array_keys($score, $best, true);

        return count($winners) === 1 ? $winners[0] : 0;
    }
}
