<?php

namespace App\Support;

use App\Models\LegacyRedirect;
use App\Models\LegacyUsername;
use App\Services\Games\GameContentService;
use App\Services\Games\TugOfWarDemoCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SimpleXMLElement;

class LegacyRedirectMapBuilder
{
    private const DEFAULT_SOURCE = 'tmp/old_sitiemap.xml';

    /**
     * Legacy single-segment pages that keep an equivalent in the rewrite. The
     * value is the localized path without its locale prefix.
     *
     * @var array<string, string>
     */
    private const STATIC_PAGES = [
        'haqida' => '/about',
        'aloqa' => '/contact',
        'qanday-ishlaydi' => '/about',
        'maxfiylik-siyosati' => '/privacy',
        'foydalanish-shartlari' => '/terms',
        'plans' => '/pricing',
    ];

    /**
     * Legacy `/game/{slug}` pages that map to a fixed path in the rewrite.
     *
     * @var array<string, string>
     */
    private const GAME_PAGES = [
        '' => '/games',
        'tug-of-war' => '/games/tug-of-war',
        'arqon' => '/games/tug-of-war/math',
        'online' => '/games/online',
        // The old site's indexed page here was the host/lobby, not the subject manager: the
        // manager was noindexed there and is auth-walled here, so the equity goes to the page
        // that answers a guest with the same thing the legacy URL showed.
        'online-quiz' => '/games/online-quiz/live',
        'colors' => '/games/colors',
        'memory' => '/games/memory',
        'flags' => '/games/flags',
        'fast-math' => '/games/mental-arithmetic',
    ];

    /**
     * Free games removed from the rewrite that the owner intends to port later
     * (`docs/ai/owner-decisions.md` O-16). A page that will come back takes a
     * temporary redirect so the legacy URL stays in the index.
     *
     * @var array<string, string>
     */
    private const DEFERRED_GAME_PAGES = [
        'color-by-number' => '/games',
    ];

    /** @var array{report: array<string, mixed>, rows: list<array<string, mixed>>}|null */
    private ?array $analysis = null;

    public function __construct(
        private readonly string $sitemapPath,
        private readonly TugOfWarDemoCatalog $demos,
    ) {}

    public static function make(?string $sitemapPath = null): self
    {
        return new self(
            $sitemapPath !== null && $sitemapPath !== '' ? $sitemapPath : base_path(self::DEFAULT_SOURCE),
            app(TugOfWarDemoCatalog::class),
        );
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

        $retired = DB::transaction(function () use ($analysis): int {
            // Measured from the pre-update state rather than from the retire stamp,
            // which a `timestamp` column truncates to the second — two builds inside
            // one second would otherwise report each other's rows.
            $building = array_flip(array_column($analysis['rows'], 'legacy_path'));
            $wentDark = LegacyRedirect::query()
                ->whereNull('retired_at')
                ->pluck('legacy_path')
                ->reject(fn (string $path): bool => isset($building[$path]))
                ->count();

            // Retire the whole map first and let the upsert revive every row this
            // build still resolves. Nothing is deleted, so a row the build dropped
            // stays auditable while stopping at the 404 it should have been.
            LegacyRedirect::query()->whereNull('retired_at')->update(['retired_at' => now()]);

            foreach (array_chunk($analysis['rows'], 500) as $chunk) {
                LegacyRedirect::query()->upsert(
                    array_map(static fn (array $row): array => [
                        ...$row,
                        'retired_at' => null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ], $chunk),
                    ['legacy_path'],
                    ['target_path', 'status_code', 'source', 'retired_at', 'updated_at'],
                );
            }

            return $wentDark;
        }, 1);

        return [...$analysis['report'], 'persisted' => count($analysis['rows']), 'retired' => $retired];
    }

    /**
     * @return array{report: array<string, mixed>, rows: list<array<string, mixed>>}
     */
    private function analyse(): array
    {
        if ($this->analysis !== null) {
            return $this->analysis;
        }

        ['paths' => $paths, 'over_length' => $overLength, 'skipped' => $skipped] = $this->legacyPaths();

        // The sitemap only ever listed names that still answered, so a URL whose
        // username was overwritten is not in it. Those paths are rebuilt from the
        // recovered aliases instead, and the sitemap keeps any path they collide with.
        $sitemapTotal = count($paths) + count($overLength) + $skipped;
        $recovered = $this->recoveredPaths($paths, $overLength);
        $paths = [...$paths, ...$recovered];

        ['targets' => $sets, 'ambiguous' => $ambiguous, 'renamed' => $renamed] = $this->resolveSetPaths($paths);

        $rows = [];
        $unresolved = [];
        $counts = array_fill_keys(LegacyRedirect::SOURCES, 0);

        foreach ($paths as $path) {
            $row = $this->resolve($path, $sets, $renamed);

            if ($row === null) {
                $unresolved[] = $path;

                continue;
            }

            $rows[] = $row;
            $counts[$row['source']]++;
        }

        ['live' => $live, 'would_retire' => $wouldRetire, 'live_unknown' => $liveUnknown] = $this->liveMapDelta($rows);

        return $this->analysis = [
            'rows' => $rows,
            'report' => [
                'sitemap' => $this->sitemapPath,
                'urls_total' => $sitemapTotal,
                'recovered_paths' => count($recovered),
                'skipped' => $skipped,
                'resolved' => count($rows),
                'unresolved' => count($unresolved),
                'over_length' => count($overLength),
                'ambiguous' => $ambiguous,
                'live_rows' => $live,
                'live_unknown' => $liveUnknown,
                'would_retire' => $wouldRetire,
                'counts' => $counts,
                'unresolved_sample' => array_slice($unresolved, 0, 20),
            ],
        ];
    }

    /**
     * How many live redirects this build would take dark, so the operator sees the
     * cost of a rebuild before confirming it rather than in the applied counts.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{live: int, would_retire: int, live_unknown: bool}
     */
    private function liveMapDelta(array $rows): array
    {
        try {
            $live = LegacyRedirect::query()->whereNull('retired_at')->pluck('legacy_path');
        } catch (QueryException $exception) {
            // An unreadable live count must not read as "nothing is live" — that is
            // exactly the value the zero-resolve refusal keys on.
            report($exception);

            return ['live' => 0, 'would_retire' => 0, 'live_unknown' => true];
        }

        $building = array_flip(array_column($rows, 'legacy_path'));

        return [
            'live_unknown' => false,
            'live' => $live->count(),
            'would_retire' => $live->reject(fn (string $path): bool => isset($building[$path]))->count(),
        ];
    }

    /**
     * @param  array<string, string>  $sets  normalized legacy path => target path
     * @param  array<string, true>  $renamed  paths that only resolved through a recovered alias
     * @return array<string, mixed>|null
     */
    private function resolve(string $path, array $sets, array $renamed = []): ?array
    {
        $segments = self::segments($path);

        if ($segments === []) {
            return null;
        }

        if (count($segments) === 1 && isset(self::STATIC_PAGES[$segments[0]])) {
            return $this->row($path, Localization::path(self::STATIC_PAGES[$segments[0]], Localization::defaultLocale()), 301, 'static');
        }

        if ($segments[0] === 'game') {
            return $this->resolveGame($path, $segments[1] ?? '');
        }

        if (isset($sets[$path])) {
            return $this->row($path, $sets[$path], 301, isset($renamed[$path]) ? 'set-renamed' : 'set');
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveGame(string $path, string $slug): ?array
    {
        if (isset(self::GAME_PAGES[$slug])) {
            return $this->row($path, Localization::path(self::GAME_PAGES[$slug], Localization::defaultLocale()), 301, 'game');
        }

        $demo = $this->demos->demo($slug, Localization::defaultLocale());

        if ($demo !== null) {
            return $this->row(
                $path,
                Localization::path('/games/tug-of-war/'.$demo['slug'], Localization::defaultLocale()),
                301,
                'game-demo',
            );
        }

        if (isset(self::DEFERRED_GAME_PAGES[$slug])) {
            return $this->row($path, Localization::path(self::DEFERRED_GAME_PAGES[$slug], Localization::defaultLocale()), 302, 'game-deferred');
        }

        return null;
    }

    /**
     * Resolves every `/{username}/{set-slug}` path in one pass. The importer
     * stores the slug as `{base}-{legacyId}`, so the base is recovered by
     * stripping the numeric suffix, and usernames are folded because the legacy
     * sitemap carries mixed case that the imported rows do not.
     *
     * @param  list<string>  $paths
     * @return array{targets: array<string, string>, ambiguous: int, renamed: array<string, true>}
     */
    private function resolveSetPaths(array $paths): array
    {
        $wanted = [];

        foreach ($paths as $path) {
            $segments = self::segments($path);

            if (count($segments) !== 2 || $segments[0] === 'game') {
                continue;
            }

            $wanted[$path] = [$segments[0], $segments[1]];
        }

        if ($wanted === []) {
            return ['targets' => [], 'ambiguous' => 0, 'renamed' => []];
        }

        $usernames = array_values(array_unique(array_column($wanted, 0)));
        $owners = [];

        foreach (array_chunk($usernames, 500) as $chunk) {
            DB::table('users')
                ->select(['id', 'username'])
                ->whereIn('username', $chunk)
                ->get()
                ->each(function (object $user) use (&$owners): void {
                    $owners[mb_strtolower((string) $user->username)] = (int) $user->id;
                });
        }

        // A recovered alias only ever fills a gap. Whoever answers to the name today
        // owns it, so the live row is read first and is never replaced here.
        $aliases = [];

        foreach (array_chunk($usernames, 500) as $chunk) {
            LegacyUsername::query()
                ->whereNull('retired_at')
                ->whereIn('old_username', $chunk)
                ->get(['old_username', 'user_id'])
                ->each(function (LegacyUsername $alias) use (&$owners, &$aliases): void {
                    $name = mb_strtolower($alias->old_username);

                    if (isset($owners[$name])) {
                        return;
                    }

                    $owners[$name] = $alias->user_id;
                    $aliases[$name] = true;
                });
        }

        if ($owners === []) {
            return ['targets' => [], 'ambiguous' => 0, 'renamed' => []];
        }

        $index = [];

        // The publication test is the one `GameContentService::canView()` applies, so
        // a row this build writes cannot land on a page that then refuses the visitor.
        // Two recovered names can point at one account, which the users-only build
        // could never produce; without folding them the same set is indexed twice
        // and reads as an ambiguous owner.
        foreach (array_chunk(array_values(array_unique($owners)), 500) as $ownerChunk) {
            DB::table('content_sets')
                ->select(['id', 'owner_id', 'slug', 'uuid', 'language'])
                ->whereIn('owner_id', $ownerChunk)
                ->where('type', GameContentService::SET_TYPE)
                ->where('status', 'published')
                ->where('visibility', GameContentService::VISIBILITY_PUBLIC)
                ->whereNull('deleted_at')
                ->whereNotNull('uuid')
                ->chunkById(1000, function ($rows) use (&$index): void {
                    foreach ($rows as $row) {
                        $base = mb_strtolower((string) preg_replace('/-\d+$/', '', (string) $row->slug));

                        if ($base === '') {
                            continue;
                        }

                        $index[$row->owner_id.'|'.$base][] = $row;
                    }
                });
        }

        $resolved = [];
        $renamed = [];
        $ambiguous = 0;

        foreach ($wanted as $path => [$username, $slug]) {
            $name = mb_strtolower($username);
            $ownerId = $owners[$name] ?? null;

            if ($ownerId === null) {
                continue;
            }

            $candidates = $index[$ownerId.'|'.$slug] ?? [];

            if ($candidates === []) {
                continue;
            }

            if (count($candidates) > 1) {
                $ambiguous++;
            }

            $candidate = $candidates[0];
            $locale = Localization::contentLocaleFor((string) $candidate->language);
            $resolved[$path] = Localization::path('/games/'.$candidate->uuid, $locale);

            if (isset($aliases[$name])) {
                $renamed[$path] = true;
            }
        }

        return ['targets' => $resolved, 'ambiguous' => $ambiguous, 'renamed' => $renamed];
    }

    /**
     * The `/{old username}/{set slug}` paths a recovered alias makes addressable
     * again. Every publishable set of the account is emitted, not only the ones a
     * crawl report happened to name, and a path the sitemap already carries is
     * left to the sitemap so a live name keeps its own target.
     *
     * @param  list<string>  $existing
     * @param  list<string>  $overLength  collects generated paths the column cannot hold
     * @return list<string>
     */
    private function recoveredPaths(array $existing, array &$overLength): array
    {
        $aliases = [];
        $names = [];

        LegacyUsername::query()
            ->whereNull('retired_at')
            ->get(['old_username', 'user_id'])
            ->each(function (LegacyUsername $alias) use (&$aliases, &$names): void {
                $name = mb_strtolower($alias->old_username);

                if (! LegacyUsername::isRecoverableName($name)) {
                    return;
                }

                $aliases[$alias->user_id][] = $name;
                $names[] = $name;
            });

        // A name someone answers to today is theirs, and no path under it may be
        // built from the previous holder's sets: the live row wins the lookup, so
        // generating them would resolve an old URL onto a different teacher's set.
        $aliases = $aliases === [] ? [] : $this->withoutLiveNames($aliases, $names);

        // The legacy sitemap listed only pages the old site let a crawler index, so a
        // teacher URL it noindexed — an expired subscription, a set under ten
        // questions — is in no input here and would 404 at cutover although it
        // answered 200 before it. The live name owns its own paths, so they are
        // generated from `users` alongside the recovered ones.
        $aliases = $this->withLiveOwners($aliases);

        if ($aliases === []) {
            return [];
        }

        $taken = array_flip($existing);
        $paths = [];

        // One ordered pass over the publishable sets: the owner map already holds
        // every account this build can address, so chunking it by owner id would
        // only re-read the same table once per chunk.
        DB::table('content_sets')
            ->select(['id', 'owner_id', 'slug'])
            ->where('type', GameContentService::SET_TYPE)
            ->where('status', 'published')
            ->where('visibility', GameContentService::VISIBILITY_PUBLIC)
            ->whereNull('deleted_at')
            ->whereNotNull('uuid')
            ->orderBy('id')
            ->chunkById(1000, function ($rows) use (&$paths, &$taken, &$overLength, $aliases): void {
                foreach ($rows as $row) {
                    $base = mb_strtolower((string) preg_replace('/-\d+$/', '', (string) $row->slug));

                    if ($base === '') {
                        continue;
                    }

                    foreach ($aliases[(int) $row->owner_id] ?? [] as $old) {
                        $path = '/'.$old.'/'.$base;

                        if (isset($taken[$path])) {
                            continue;
                        }

                        $taken[$path] = true;

                        // Counted rather than dropped in silence, so the operator's
                        // over-length figure covers both path sources.
                        if (mb_strlen($path) > LegacyRedirect::MAX_PATH_LENGTH) {
                            $overLength[] = $path;

                            continue;
                        }

                        $paths[] = $path;
                    }
                }
            });

        return $paths;
    }

    /**
     * Adds every account that owns a publishable set under the name it answers to
     * today. The owner is unambiguous by construction, so these paths need no
     * recovery evidence — only the sitemap's own rows outrank them.
     *
     * @param  array<int, list<string>>  $aliases
     * @return array<int, list<string>>
     */
    private function withLiveOwners(array $aliases): array
    {
        DB::table('users')
            ->select(['id', 'username'])
            ->whereNotNull('username')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->chunkById(1000, function ($rows) use (&$aliases): void {
                foreach ($rows as $row) {
                    $name = mb_strtolower((string) $row->username);

                    if (! LegacyUsername::isRecoverableName($name)) {
                        continue;
                    }

                    $aliases[(int) $row->id][] = $name;
                }
            });

        return $aliases;
    }

    /**
     * @param  array<int, list<string>>  $aliases
     * @param  list<string>  $names
     * @return array<int, list<string>>
     */
    private function withoutLiveNames(array $aliases, array $names): array
    {
        $live = [];

        foreach (array_chunk(array_values(array_unique($names)), 500) as $chunk) {
            DB::table('users')
                ->select('username')
                ->whereIn('username', $chunk)
                ->pluck('username')
                ->each(function (?string $username) use (&$live): void {
                    $live[mb_strtolower((string) $username)] = true;
                });
        }

        if ($live === []) {
            return $aliases;
        }

        foreach ($aliases as $ownerId => $ownerNames) {
            $kept = array_values(array_filter($ownerNames, static fn (string $name): bool => ! isset($live[$name])));

            if ($kept === []) {
                unset($aliases[$ownerId]);

                continue;
            }

            $aliases[$ownerId] = $kept;
        }

        return $aliases;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $legacyPath, string $targetPath, int $status, string $source): array
    {
        if (! LegacyRedirect::isSafeTarget($targetPath)) {
            throw new RuntimeException('Refusing to map '.$legacyPath.' to a target that is not a same-origin path.');
        }

        return [
            'legacy_path' => $legacyPath,
            'target_path' => $targetPath,
            'status_code' => $status,
            'source' => $source,
        ];
    }

    /**
     * @return array{paths: list<string>, over_length: list<string>, skipped: int}
     */
    private function legacyPaths(): array
    {
        if (! is_file($this->sitemapPath)) {
            throw new RuntimeException('Legacy sitemap not found: '.$this->sitemapPath);
        }

        $raw = (string) file_get_contents($this->sitemapPath);

        // A sitemap exported from a browser's XML viewer carries a prose preamble
        // and injected extension nodes; keep the document from its real root.
        $start = strpos($raw, '<urlset');

        if ($start === false) {
            throw new RuntimeException('No <urlset> element in: '.$this->sitemapPath);
        }

        $document = substr($raw, $start);

        // A sitemap declares no entities. Refusing a doctype outright is what keeps
        // entity expansion out of the parse, rather than leaving it to libxml defaults.
        if (stripos($document, '<!DOCTYPE') !== false) {
            throw new RuntimeException('Refusing a sitemap that declares a doctype: '.$this->sitemapPath);
        }

        $xml = new SimpleXMLElement($document, LIBXML_NONET);
        $paths = [];
        $overLength = [];
        $skipped = 0;

        foreach ($xml->url as $url) {
            $path = LegacyRedirect::normalizePath((string) parse_url((string) $url->loc, PHP_URL_PATH));

            // The site root, a repeat, and anything `parse_url` cannot read are not
            // failures, but they must not vanish from the total the operator reads.
            if ($path === '' || in_array($path, $paths, true)) {
                $skipped++;

                continue;
            }

            if (mb_strlen($path) > LegacyRedirect::MAX_PATH_LENGTH) {
                $overLength[] = $path;

                continue;
            }

            $paths[] = $path;
        }

        return ['paths' => $paths, 'over_length' => $overLength, 'skipped' => $skipped];
    }

    /**
     * @return list<string>
     */
    private static function segments(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));
    }
}
