<?php

namespace App\Services\Search;

use App\Models\SearchDocument;
use App\Models\User;
use App\Support\DatabaseReadiness;
use App\Support\LibrarySupport;
use App\Support\Localization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SearchService
{
    public const TYPES = [
        'all',
        SearchDocumentIndexer::CATEGORY_GAMES,
        SearchDocumentIndexer::CATEGORY_MATERIALS,
        SearchDocumentIndexer::CATEGORY_BLOG,
        SearchDocumentIndexer::CATEGORY_VIDEOS,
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
    public static function types(): array
    {
        if (LibrarySupport::isEnabled()) {
            return self::TYPES;
        }

        return array_values(array_diff(self::TYPES, [SearchDocumentIndexer::CATEGORY_LIBRARY]));
    }

    public function search(?User $user, ?string $query, string $type, string $locale, int $limit = 12): array
    {
        $query = $this->normalizeQuery($query);
        $type = in_array($type, self::types(), true) ? $type : 'all';
        $locale = Localization::isEnabled($locale) ? $locale : Localization::defaultLocale();
        $limit = max(1, min(20, $limit));

        if ($query === null) {
            return $this->emptyPayload($query, $type, $locale);
        }

        if (! DatabaseReadiness::table('search_documents', 'search_documents')) {
            return $this->emptyPayload($query, $type, $locale);
        }

        $resolver = fn (): array => $this->queryDocuments($user, $query, $type, $locale, $limit);
        $results = $user
            ? $resolver()
            : Cache::remember($this->cacheKey($query, $type, $locale, $limit), now()->addSeconds(30), $resolver);

        return [
            'query' => $query,
            'type' => $type,
            'locale' => $locale,
            'count' => count($results),
            'results' => $results,
            'groups' => collect($results)
                ->groupBy('type')
                ->map(fn ($group) => $group->values()->all())
                ->all(),
            'suggestions' => $results === [] ? $this->suggestions($locale) : [],
        ];
    }

    private function queryDocuments(?User $user, string $query, string $type, string $locale, int $limit, bool $allowFullText = true): array
    {
        $likePrefix = $this->escapeLike($query).'%';
        $likeContains = '%'.$this->escapeLike($query).'%';
        $booleanQuery = BooleanModeQuery::build($query);
        $fullText = $allowFullText && $this->supportsFullText($query, $booleanQuery);
        $scoreExpression = $fullText
            ? 'MATCH(title, description, keywords) AGAINST (? IN BOOLEAN MODE)'
            : '0';
        $scoreBindings = $fullText ? [$booleanQuery] : [];

        $builder = SearchDocument::query()
            ->select([
                'id',
                'category',
                'title',
                'description',
                'url',
                'icon',
                'visibility',
                'owner_id',
                'weight',
                'popularity',
                'source_updated_at',
            ])
            ->where('status', 'active')
            ->where(function (Builder $builder) use ($locale): void {
                $builder->whereNull('locale')->orWhere('locale', $locale);
            })
            ->where(function (Builder $builder) use ($user): void {
                $builder->where('visibility', SearchDocument::VISIBILITY_PUBLIC);

                if ($user) {
                    $builder->orWhere(function (Builder $private) use ($user): void {
                        $private
                            ->where('visibility', SearchDocument::VISIBILITY_OWNER)
                            ->where('owner_id', $user->getKey());
                    });
                }
            })
            ->when($type !== 'all', fn (Builder $builder) => $builder->where('category', $type))
            // `all` must not become a way past the gate above.
            ->when(
                ! LibrarySupport::isEnabled(),
                fn (Builder $builder) => $builder->where('category', '!=', SearchDocumentIndexer::CATEGORY_LIBRARY),
            );

        $builder->selectRaw($scoreExpression.' AS fulltext_score', $scoreBindings);

        if ($fullText) {
            $builder->where(function (Builder $builder) use ($booleanQuery, $likePrefix): void {
                $builder
                    ->whereRaw('MATCH(title, description, keywords) AGAINST (? IN BOOLEAN MODE)', [$booleanQuery])
                    ->orWhereRaw("LOWER(title) LIKE ? ESCAPE '!'", [mb_strtolower($likePrefix)]);
            });
        } else {
            $builder->where(function (Builder $builder) use ($likeContains, $likePrefix, $query): void {
                // A 1-2 char query is not selective enough for a leading-wildcard
                // %contains% scan across three columns, so restrict it to a title
                // prefix match (index-friendly). Longer queries keep full contains.
                if (mb_strlen($query) < 3) {
                    $builder->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [mb_strtolower($likePrefix)]);

                    return;
                }

                $binding = mb_strtolower($likeContains);
                $builder
                    ->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$binding])
                    ->orWhereRaw("LOWER(COALESCE(description, '')) LIKE ? ESCAPE '!'", [$binding])
                    ->orWhereRaw("LOWER(COALESCE(keywords, '')) LIKE ? ESCAPE '!'", [$binding]);
            });
        }

        $lowerQuery = mb_strtolower($query);
        $builder
            ->selectRaw(
                '(CASE
                    WHEN LOWER(title) = ? THEN 1000
                    WHEN LOWER(title) LIKE ? THEN 820
                    WHEN LOWER(title) LIKE ? THEN 520
                    ELSE 0
                END)
                + ('.$scoreExpression.' * 120)
                + weight
                + (CASE WHEN popularity > 1000 THEN 1000 ELSE popularity END) * 0.04
                + CASE WHEN owner_id IS NOT NULL AND owner_id = ? THEN 80 ELSE 0 END AS rank_score,
                CASE WHEN owner_id IS NOT NULL AND owner_id = ? THEN 1 ELSE 0 END AS is_owned',
                array_merge([
                    $lowerQuery,
                    mb_strtolower($likePrefix),
                    mb_strtolower($likeContains),
                ], $scoreBindings, [
                    (int) ($user?->getKey() ?? 0),
                    (int) ($user?->getKey() ?? 0),
                ]),
            )
            // The signed-in user's own materials always lead the results,
            // then everything else by relevance.
            ->orderByDesc('is_owned')
            ->orderByDesc('rank_score')
            ->orderByDesc('weight')
            ->orderByDesc('popularity')
            ->orderByDesc('source_updated_at')
            ->limit($limit);

        try {
            $documents = $this->fetchDocuments($builder);
        } catch (QueryException $exception) {
            if (! $fullText || ! $this->isFullTextSyntaxError($exception)) {
                throw $exception;
            }

            Log::warning('search.fulltext_rejected', [
                'query_hash' => hash('sha256', $booleanQuery),
                'sqlstate' => $exception->errorInfo[0] ?? null,
                'driver_code' => $exception->errorInfo[1] ?? null,
            ]);

            return $this->queryDocuments($user, $query, $type, $locale, $limit, false);
        }

        return $documents
            ->map(fn (SearchDocument $document): array => [
                'type' => (string) $document->category,
                'type_label' => __('search.types.'.$document->category, [], $locale),
                'title' => (string) $document->title,
                'description' => (string) ($document->description ?? ''),
                'url' => (string) $document->url,
                'icon' => (string) ($document->icon ?: 'search'),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Builder<SearchDocument>  $builder
     * @return EloquentCollection<int, SearchDocument>
     */
    protected function fetchDocuments(Builder $builder): EloquentCollection
    {
        return $builder->get();
    }

    private function isFullTextSyntaxError(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '42000'
            && (int) ($exception->errorInfo[1] ?? 0) === 1064;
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
        $gates = LibrarySupport::isEnabled() ? 'l1' : 'l0';

        return 'search:v1:'.$gates.':'.$locale.':'.$type.':'.$limit.':'.sha1(mb_strtolower($query));
    }

    private function emptyPayload(?string $query, string $type, string $locale): array
    {
        return [
            'query' => $query,
            'type' => $type,
            'locale' => $locale,
            'count' => 0,
            'results' => [],
            'groups' => [],
            'suggestions' => $this->suggestions($locale),
        ];
    }

    /**
     * @return array<int, array{title:string, url:string}>
     */
    private function suggestions(string $locale): array
    {
        return [
            ['title' => __('navigation.games', [], $locale), 'url' => Localization::path('/games', $locale)],
            ['title' => __('games.online_quiz_title', [], $locale), 'url' => Localization::path('/games/online-quiz', $locale)],
            ['title' => __('materials.crossword_title', [], $locale), 'url' => Localization::path('/materials/crossword/create', $locale)],
            ['title' => __('navigation.videos', [], $locale), 'url' => Localization::path('/videos', $locale)],
        ];
    }
}
