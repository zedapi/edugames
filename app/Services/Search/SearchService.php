<?php

namespace App\Services\Search;

use App\Models\SearchDocument;
use App\Models\User;
use App\Services\Lessons\LessonCatalog;
use App\Support\DatabaseReadiness;
use App\Support\GameCatalogRoutes;
use App\Support\LibrarySupport;
use App\Support\Localization;
use App\Support\SearchText;
use App\Support\VideoLessonSupport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SearchService
{
    private const CATEGORY_DEPTH = 200;

    /**
     * A category tab's page size. `limit` bounds the flat layout only; a tab is paginated
     * at this fixed size and ignores it (§7.6: "20 rows per page").
     */
    private const PAGE_SIZE = 20;

    private const ROWS_PER_BLOCK = 3;

    private const RELEVANCE_CAP = 5;

    private const RELEVANCE_WEIGHT = 120;

    /**
     * The top tier is a title that *names* the query: equal to it, or opening with it on a word
     * boundary, which is what separates "Ingliz tili 1-sinf" from "ingliz tilida gaplashish".
     * Derived, not chosen: it stands above the whole relevance term, or a document that merely
     * mentions the query in its body outranks the row the query names. Measured on staging on
     * 2026-12-11, where `q=matematika` led with a set titled "informatika o'qitish metodikasi"
     * whose question bank mentions matematika three times. The weight span (620–900) is narrower
     * than the gap to the next tier, so no per-category weight can lift a lower tier past it.
     */
    private const TITLE_HEAD_BONUS = self::RELEVANCE_CAP * self::RELEVANCE_WEIGHT + 100;

    private const TITLE_PREFIX_BONUS = 400;

    private const TITLE_CONTAINS_BONUS = 140;

    private const DROPDOWN_FLOOR = 0.6;

    public const TYPES = [
        'all',
        SearchDocumentIndexer::CATEGORY_GAMES,
        SearchDocumentIndexer::CATEGORY_MATERIALS,
        SearchDocumentIndexer::CATEGORY_BLOG,
        SearchDocumentIndexer::CATEGORY_VIDEOS,
        SearchDocumentIndexer::CATEGORY_LESSONS,
        SearchDocumentIndexer::CATEGORY_SUBJECTS,
        SearchDocumentIndexer::CATEGORY_PRICING,
        SearchDocumentIndexer::CATEGORY_QUIZZES,
        SearchDocumentIndexer::CATEGORY_LIBRARY,
    ];

    /**
     * The categories a visitor may actually reach right now. `TYPES` is the vocabulary and
     * never shrinks; this is the gate. A category behind a feature flag has to be filtered
     * on the **read**, not on the write: filtering the indexer instead would leave every
     * book already entered invisible on the day the flag is turned on, and would keep
     * serving the ones indexed before it was turned off.
     *
     * @return array<int, string>
     */
    public static function types(?string $locale = null): array
    {
        $excluded = [SearchDocumentIndexer::CATEGORY_SUBJECTS];
        if (! LibrarySupport::isEnabled()) {
            $excluded[] = SearchDocumentIndexer::CATEGORY_LIBRARY;
        }
        if (! app(LessonCatalog::class)->opensSection($locale ?? app()->getLocale())) {
            $excluded[] = SearchDocumentIndexer::CATEGORY_LESSONS;
        }

        return array_values(array_diff(self::TYPES, $excluded));
    }

    public function search(?User $user, ?string $query, string $type, string $locale, int $limit = 12, int $page = 1, string $layout = 'flat'): array
    {
        $query = $this->normalizeQuery($query);
        $locale = Localization::isEnabled($locale) ? $locale : Localization::defaultLocale();
        $type = in_array($type, self::types($locale), true) ? $type : 'all';
        $limit = max(1, min(20, $limit));
        $layout = $layout === 'blocks' ? 'blocks' : 'flat';

        if ($query === null) {
            return $this->emptyPayload($user, $query, $type, $locale);
        }

        if (config('search.blob_reads_enabled') && mb_strlen(SearchText::query($query)) < 2) {
            return $this->emptyPayload($user, $query, $type, $locale);
        }

        if (! DatabaseReadiness::table('search_documents', 'search_documents')) {
            return $this->emptyPayload($user, $query, $type, $locale);
        }

        $resolver = fn (): array => $this->queryLayout($user, $query, $type, $locale, $limit, $page, $layout);

        return $user
            ? $resolver()
            : Cache::remember($this->cacheKey($query, $type, $locale, $limit).':'.$page.':'.$layout, now()->addSeconds(30), $resolver);
    }

    private function queryLayout(?User $user, string $query, string $type, string $locale, int $limit, int $page, string $layout, bool $allowFullText = true): array
    {
        $readBlob = (bool) config('search.blob_reads_enabled');
        $blobOnly = $readBlob && (bool) config('search.blob_only');
        $folded = $readBlob ? SearchText::query($query) : mb_strtolower($query);
        $boolean = BooleanModeQuery::build($folded);
        $legacyBoolean = BooleanModeQuery::build($query);
        $fullText = $allowFullText && $this->supportsFullText($folded, $boolean);
        $score = ! $fullText ? '0' : ($blobOnly ? 'MATCH(search_blob) AGAINST (? IN BOOLEAN MODE)' : ($readBlob ? '(MATCH(title, description, keywords) AGAINST (? IN BOOLEAN MODE) + MATCH(search_blob) AGAINST (? IN BOOLEAN MODE))' : 'MATCH(title, description, keywords) AGAINST (? IN BOOLEAN MODE)'));
        $scoreBindings = ! $fullText ? [] : ($blobOnly ? [$boolean] : ($readBlob ? [$legacyBoolean, $boolean] : [$legacyBoolean]));
        $contains = '%'.$this->escapeLike($folded).'%';
        $prefix = $this->escapeLike($folded).'%';
        $ownerId = (int) ($user?->getKey() ?? 0);
        $rankText = $readBlob ? 'LOWER(COALESCE(search_blob, title))' : 'LOWER(title)';
        if ($readBlob) {
            $titleText = 'COALESCE(search_title, LOWER(title))';
            $escaped = $this->escapeLike($folded);
            $exactTitle = "({$titleText} = ? OR {$titleText} LIKE ? ESCAPE '!' OR {$titleText} LIKE ? ESCAPE '!' OR {$titleText} LIKE ? ESCAPE '!' OR {$titleText} LIKE ? ESCAPE '!')";
            $prefixTitle = "({$titleText} LIKE ? ESCAPE '!' OR {$titleText} LIKE ? ESCAPE '!')";
            $titleBindings = [$folded, $escaped."\n%", "%\n".$escaped, $escaped.' %', "%\n".$escaped.' %', $prefix, "%\n".$prefix];
        } else {
            $exactTitle = "(LOWER(title) = ? OR LOWER(title) LIKE ? ESCAPE '!')";
            $prefixTitle = "LOWER(title) LIKE ? ESCAPE '!'";
            $titleBindings = [$folded, $this->escapeLike($folded).' %', $prefix];
        }

        // The three window layers below materialize this projection into a temporary table
        // each, and a temporary table holding TEXT columns is built on disk, so carrying
        // title/description/url/icon/image_url through them costs an order of magnitude;
        // the display payload is joined back by primary key after the ranking is done.
        $base = SearchDocument::query()
            ->select(['id', 'category', 'visibility', 'owner_id', 'weight', 'popularity', 'source_updated_at'])
            ->where('status', 'active')->whereIn('category', self::types($locale))
            ->where(fn (Builder $b) => $b->whereNull('locale')->orWhere('locale', $locale))
            ->where(function (Builder $b) use ($user): void {
                $b->where('visibility', SearchDocument::VISIBILITY_PUBLIC);
                if ($user) {
                    $b->orWhere(fn (Builder $private) => $private->where('visibility', SearchDocument::VISIBILITY_OWNER)->where('owner_id', $user->getKey()));
                }
            })
            ->where(function (Builder $b) use ($fullText, $readBlob, $blobOnly, $boolean, $legacyBoolean, $contains, $prefix, $folded, $query): void {
                if ($fullText) {
                    if ($blobOnly) {
                        $b->whereRaw('MATCH(search_blob) AGAINST (? IN BOOLEAN MODE)', [$boolean]);
                    } else {
                        $b->whereRaw('MATCH(title, description, keywords) AGAINST (? IN BOOLEAN MODE)', [$legacyBoolean]);
                    }
                    if ($readBlob && ! $blobOnly) {
                        $b->orWhereRaw('MATCH(search_blob) AGAINST (? IN BOOLEAN MODE)', [$boolean]);
                    }
                    $b->orWhereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$prefix]);

                    return;
                }
                $legacyPattern = mb_strlen($query) < 3 ? $this->escapeLike(mb_strtolower($query)).'%' : '%'.$this->escapeLike(mb_strtolower($query)).'%';
                $short = mb_strlen($query) < 3;
                if ($readBlob) {
                    // A one or two character query keeps a bound, the way the catalogue's own
                    // short leg does: an unanchored `%ab%` over a LONGTEXT is a full scan.
                    if (mb_strlen($folded) < 3) {
                        $b->whereRaw("LOWER(search_blob) LIKE ? ESCAPE '!'", [$prefix]);
                        if (preg_match('/^[\pL\pN]/u', $folded) === 1) {
                            $b->orWhereRaw("LOWER(search_blob) LIKE ? ESCAPE '!'", ['% '.$this->escapeLike($folded).'%']);
                        }
                    } else {
                        $b->whereRaw("LOWER(search_blob) LIKE ? ESCAPE '!'", [$contains]);
                    }
                }
                $legacy = function (Builder $old) use ($legacyPattern, $readBlob, $short): void {
                    if ($readBlob) {
                        $old->whereNull('search_blob');
                    }
                    $old->where(function (Builder $text) use ($legacyPattern, $short): void {
                        $text->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$legacyPattern]);
                        if (! $short) {
                            $text->orWhereRaw("LOWER(COALESCE(description, '')) LIKE ? ESCAPE '!'", [$legacyPattern])
                                ->orWhereRaw("LOWER(COALESCE(keywords, '')) LIKE ? ESCAPE '!'", [$legacyPattern]);
                        }
                    });
                };
                $readBlob ? $b->orWhere($legacy) : $b->where($legacy);
            })
            ->selectRaw('CASE WHEN owner_id IS NOT NULL AND owner_id = ? THEN 1 ELSE 0 END AS is_owned', [$ownerId])
            ->selectRaw('((CASE WHEN '.$exactTitle.' THEN '.self::TITLE_HEAD_BONUS.' WHEN '.$prefixTitle.' THEN '.self::TITLE_PREFIX_BONUS.' WHEN '.$rankText.' LIKE ? ESCAPE \'!\' THEN '.self::TITLE_CONTAINS_BONUS.' ELSE 0 END) + (CASE WHEN '.$score.' > '.self::RELEVANCE_CAP.' THEN '.self::RELEVANCE_CAP.' ELSE '.$score.' END) * '.self::RELEVANCE_WEIGHT.' + weight + CASE WHEN description IS NOT NULL AND description <> \'\' THEN 60 ELSE 0 END + CASE WHEN image_url IS NOT NULL THEN 40 ELSE 0 END + CASE WHEN owner_id IS NOT NULL AND owner_id = ? THEN 80 ELSE 0 END) * 100 + (CASE WHEN popularity > 1000 THEN 1000 ELSE popularity END) * 8 AS rank_score',
                array_merge($titleBindings, [$contains], $scoreBindings, $scoreBindings, [$ownerId]));

        try {
            $totals = $this->fetchDocuments(SearchDocument::query()->fromSub((clone $base)->toBase(), 'matching')
                ->selectRaw('category, COUNT(*) AS aggregate')->groupBy('category'))
                ->mapWithKeys(fn (SearchDocument $row): array => [(string) $row->category => (int) $row->getAttribute('aggregate')])->all();
            // GROUP BY leaves the row order to the engine, and the tab strip is rendered from
            // these keys: without a fixed order the tabs reshuffle between two identical
            // requests. The vocabulary's own order is the one the product already states.
            $totals = array_replace(array_intersect_key(array_fill_keys(self::types($locale), 0), $totals), $totals);
            $total = $type === 'all' ? array_sum($totals) : ($totals[$type] ?? 0);
            $lastPage = max(1, (int) ceil(min($total, self::CATEGORY_DEPTH) / self::PAGE_SIZE));
            // Neither layout of the `all` tab paginates, so reporting anything but page 1
            // there would name a page the response does not serve.
            $page = $type === 'all' ? 1 : max(1, min($page, $lastPage));

            $ranked = SearchDocument::query()->fromSub($base->toBase(), 'matching')
                ->selectRaw('matching.*, ROW_NUMBER() OVER (PARTITION BY category ORDER BY is_owned DESC, rank_score DESC, weight DESC, popularity DESC, source_updated_at DESC, id DESC) AS category_rank, ROW_NUMBER() OVER (PARTITION BY category ORDER BY rank_score DESC, id DESC) AS score_rank');
            // These four numbers are per-category aggregates and one global maximum, so they
            // carry the same value for every row of a category; computed as window functions
            // they cost a sort of the whole match set per layer, and as a GROUP BY they cost
            // one row per category. `heads` therefore holds one row per category, and the
            // inner join loses nothing because it is grouped from the same match set.
            $heads = SearchDocument::query()->fromSub($ranked->toBase(), 'ranked')
                ->selectRaw('category, AVG(CASE WHEN score_rank <= 3 THEN rank_score ELSE NULL END) AS category_head, MAX(rank_score) AS category_top, MAX(weight) AS category_weight')
                ->groupBy('category');
            $scored = SearchDocument::query()->fromSub($heads->toBase(), 'heads')
                ->selectRaw('heads.*, MAX(category_head) OVER () AS best_head');
            $rows = SearchDocument::query()->fromSub($ranked->toBase(), 'candidates')
                ->joinSub($scored->toBase(), 'heads', 'heads.category', '=', 'candidates.category')
                ->join('search_documents as payload', 'payload.id', '=', 'candidates.id')
                ->select('candidates.*', 'heads.category_head', 'heads.category_top', 'heads.category_weight', 'heads.best_head', 'payload.title', 'payload.description', 'payload.url', 'payload.icon', 'payload.image_url')
                ->where('category_rank', '<=', self::CATEGORY_DEPTH);

            if ($type !== 'all') {
                $rows->where('candidates.category', $type)->orderBy('category_rank')->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE);
            } elseif ($layout === 'blocks') {
                $rows->where('category_rank', '<=', self::ROWS_PER_BLOCK)->orderByDesc('category_head')->orderByDesc('category_weight')->orderBy('candidates.category')->orderBy('category_rank');
            } else {
                $rows->orderByRaw('CASE WHEN category_head < best_head * ? THEN 1 ELSE 0 END', [self::DROPDOWN_FLOOR])->orderByRaw('1.0 * rank_score / CASE WHEN category_top = 0 THEN 1 ELSE category_top END DESC')->orderBy('category_rank')->orderByDesc('category_head')->orderBy('candidates.category')->limit($limit);
            }
            $documents = $this->fetchDocuments($rows);
        } catch (QueryException $exception) {
            if (! $fullText || ! FullTextAvailability::rejected($exception)) {
                throw $exception;
            }
            Log::warning('search.fulltext_rejected', ['query_hash' => hash('sha256', $boolean), 'sqlstate' => $exception->errorInfo[0] ?? null, 'driver_code' => $exception->errorInfo[1] ?? null]);

            return $this->queryLayout($user, $query, $type, $locale, $limit, $page, $layout, false);
        }

        $results = $documents->map(fn (SearchDocument $document): array => [
            'type' => (string) $document->category,
            'type_label' => __('search.types.'.$document->category, [], $locale),
            'title' => (string) $document->title,
            'description' => (string) ($document->description ?? ''),
            'url' => match (true) {
                $document->category === SearchDocumentIndexer::CATEGORY_PRICING => (string) preg_replace('~^/[^/]+/pricing(?=[?#]|$)~', '/'.$locale.'/pricing', (string) $document->url),
                $user === null && $document->category === SearchDocumentIndexer::CATEGORY_GAMES => GameCatalogRoutes::publicPath((string) $document->url, $locale),
                default => (string) $document->url,
            },
            'icon' => (string) ($document->icon ?: 'search'),
            'image' => $document->image_url,
            'image_kind' => $document->image_url ? ($document->category === 'library' ? 'cover' : 'thumbnail') : 'placeholder',
        ])->all();
        $groups = collect($results)->groupBy('type')->map(fn ($group) => $group->values()->all())->all();
        $blocks = [];
        if ($type === 'all' && $layout === 'blocks') {
            foreach ($groups as $category => $items) {
                $blocks[] = ['category' => $category, 'total' => $totals[$category] ?? count($items), 'results' => $items];
            }
        }
        if ($total === 0) {
            $logQuery = SearchText::query($query);
            Log::info('search.zero_results', ['query_hash' => hash('sha256', $logQuery), 'token_count' => count(preg_split('/\s+/', trim($logQuery), -1, PREG_SPLIT_NO_EMPTY)), 'locale' => $locale, 'type' => $type]);
        }

        return ['query' => $query, 'type' => $type, 'locale' => $locale, 'count' => count($results), 'total' => $total, 'totals' => $totals, 'page' => $page, 'has_more' => $type !== 'all' && $page < $lastPage, 'depth_limited' => $type !== 'all' && $total > self::CATEGORY_DEPTH && $page === $lastPage, 'blocks' => $blocks, 'results' => $results, 'groups' => $groups, 'suggestions' => $total === 0 ? $this->suggestions($user, $locale) : []];
    }

    /**
     * @param  Builder<SearchDocument>  $builder
     * @return EloquentCollection<int, SearchDocument>
     */
    protected function fetchDocuments(Builder $builder): EloquentCollection
    {
        return $builder->get();
    }

    protected function supportsFullText(string $query, string $booleanQuery): bool
    {
        if (mb_strlen($query) < 3 || $booleanQuery === '') {
            return false;
        }

        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function normalizeQuery(?string $query): ?string
    {
        $query = preg_replace('/\s+/u', ' ', trim((string) $query)) ?? '';

        if (mb_strlen($query) < 2) {
            return null;
        }

        return mb_substr($query, 0, 100);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private function cacheKey(string $query, string $type, string $locale, int $limit): string
    {
        // The flag joins the key: without it, turning the library off keeps serving
        // library hits from the guest cache for the rest of its window.
        $gates = (LibrarySupport::isEnabled() ? 'l1' : 'l0').(app(LessonCatalog::class)->opensSection($locale) ? 'd1' : '');

        $reader = ! config('search.blob_reads_enabled') ? 'legacy' : (config('search.blob_only') ? 'blob-only' : 'dual');

        return 'search:v2:'.$gates.':'.$reader.':'.$locale.':'.$type.':'.$limit.':'.sha1(mb_strtolower($query));
    }

    private function emptyPayload(?User $user, ?string $query, string $type, string $locale): array
    {
        return [
            'query' => $query,
            'type' => $type,
            'locale' => $locale,
            'count' => 0,
            'total' => 0,
            'totals' => [],
            'page' => 1,
            'has_more' => false,
            'depth_limited' => false,
            'blocks' => [],
            'results' => [],
            'groups' => [],
            'suggestions' => $this->suggestions($user, $locale),
        ];
    }

    /**
     * @return array<int, array{title:string, url:string}>
     */
    private function suggestions(?User $user, string $locale): array
    {
        $suggestions = [
            ['title' => __('navigation.games', [], $locale), 'url' => Localization::path('/games', $locale)],
            ['title' => __('games.online_quiz_title', [], $locale), 'url' => GameCatalogRoutes::path('online_quiz', $locale, $user !== null)],
            ['title' => __('materials.crossword_title', [], $locale), 'url' => Localization::path('/materials/crossword/create', $locale)],
        ];
        if (VideoLessonSupport::hasPublished($locale)) {
            $suggestions[] = ['title' => __('navigation.videos', [], $locale), 'url' => Localization::path('/videos', $locale)];
        }
        if (app(LessonCatalog::class)->opensSection($locale)) {
            $suggestions[] = ['title' => __('search.types.lessons', [], $locale), 'url' => Localization::path('/lessons', $locale)];
        }
        if (LibrarySupport::isEnabled()) {
            $suggestions[] = ['title' => __('search.types.library', [], $locale), 'url' => Localization::path('/library', $locale)];
        }

        return $suggestions;
    }
}
