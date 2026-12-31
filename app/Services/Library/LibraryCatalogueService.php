<?php

namespace App\Services\Library;

use App\Enums\LibraryBookType;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\LibraryBook;
use App\Models\User;
use App\Services\Search\BooleanModeQuery;
use App\Services\Search\FullTextAvailability;
use App\Support\ContentLanguages;
use App\Support\Localization;
use App\Support\QueryParam;
use App\Support\SearchText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LibraryCatalogueService
{
    public const SORTS = ['newest', 'popular', 'title'];

    public const ALL_LANGUAGES = 'all';

    private const OPTIONS_CACHE_SECONDS = 300;

    protected bool $fullTextAvailable = true;

    public function __construct(
        private readonly LibraryCoverUrlService $covers,
        private readonly LibraryAccessService $access,
    ) {}

    /**
     * Every filter is read from the query string and validated against the catalogue, not
     * trusted: an unknown or out-of-range value is dropped rather than error-ed, and never
     * reaches the query.
     *
     * @return array{language: string, grade: int|null, subject: string|null, type: string|null, q: string, sort: string}
     */
    public function filters(Request $request): array
    {
        return [
            'language' => $this->language($request),
            'grade' => $this->grade($request),
            'subject' => $this->subject($request),
            'type' => $this->type($request),
            'q' => trim(QueryParam::string($request, 'q')),
            'sort' => $this->sort($request),
        ];
    }

    /**
     * Whether the catalogue holds any listable book at all, regardless of filters.
     *
     * An empty page is ambiguous: it can mean the filters matched nothing, or that no
     * book has been published yet.
     * Only the caller that already knows the page is empty asks this, so the extra
     * `exists()` never runs on a populated catalogue.
     */
    public function hasPublishedBooks(): bool
    {
        return LibraryBook::query()->published()->exists();
    }

    /**
     * @param  array{language: string, grade: int|null, subject: string|null, type: string|null, q: string, sort: string}  $filters
     * @return LengthAwarePaginator<int, LibraryBook>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $this->fullTextAvailable = true;
        $attemptedFullText = $filters['q'] !== '' && $this->fullTextEligible($filters['q']);
        // The same string the search reader hashes, so one refused query is one
        // correlatable pair of lines rather than two unrelated incidents.
        $queryHash = hash('sha256', BooleanModeQuery::build($this->readerTerm($filters['q'])));

        try {
            return $this->paginateOnce($filters);
        } catch (QueryException $exception) {
            // The reader can be switched on ahead of its index; the search page degrades
            // to LIKE rather than answering 500, and the catalogue reads the same column.
            if (! $attemptedFullText || ! FullTextAvailability::rejected($exception)) {
                throw $exception;
            }

            Log::warning('library.fulltext_rejected', [
                'query_hash' => $queryHash,
                'sqlstate' => $exception->errorInfo[0] ?? null,
                'driver_code' => $exception->errorInfo[1] ?? null,
            ]);
            $this->fullTextAvailable = false;

            return $this->paginateOnce($filters);
        } finally {
            // The degradation belongs to this read alone. `query()` is public and does not
            // reset it, so leaving it false would silently hand the next caller on this
            // instance the LIKE predicate.
            $this->fullTextAvailable = true;
        }
    }

    /**
     * @param  array{language: string, grade: int|null, subject: string|null, type: string|null, q: string, sort: string}  $filters
     * @return LengthAwarePaginator<int, LibraryBook>
     */
    protected function paginateOnce(array $filters): LengthAwarePaginator
    {
        $perPage = max(1, (int) config('edugames.library.per_page', 12));

        return $this->query($filters)
            // Lazy loading throws outside production, and each card renders all three.
            ->with(['subject', 'grades.grade', 'coverMedia'])
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array{language: string, grade: int|null, subject: string|null, type: string|null, q: string, sort: string}  $filters
     * @return Builder<LibraryBook>
     */
    public function query(array $filters): Builder
    {
        $query = LibraryBook::query()->published();

        if ($filters['language'] !== self::ALL_LANGUAGES) {
            $query->where('language', $filters['language']);
        }

        if ($filters['grade'] !== null) {
            // Driven from the grade side, which is why that table's index leads on the
            // denormalised number.
            $query->whereHas('grades', fn (Builder $grades) => $grades->where('grade_number', $filters['grade']));
        }

        if ($filters['subject'] !== null) {
            $query->whereHas('subject', fn (Builder $subject) => $subject->where('slug', $filters['subject']));
        }

        if ($filters['type'] !== null) {
            $query->where('book_type', $filters['type']);
        }

        if ($filters['q'] !== '') {
            $this->intersectSearchDocuments($query, $filters['q']);
        }

        return $this->applySort($query, $filters['sort']);
    }

    /**
     * Every sort ends on a unique column. Without one, pagination duplicates and skips
     * rows — the defect the legacy listing shipped on every ordering it offered.
     *
     * @param  Builder<LibraryBook>  $query
     * @return Builder<LibraryBook>
     */
    private function applySort(Builder $query, string $sort): Builder
    {
        return match ($sort) {
            'popular' => $query->orderByDesc('views_count')->orderByDesc('id'),
            'title' => $query->orderBy('title')->orderByDesc('id'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };
    }

    /**
     * Grades that actually hold a published book in the chosen language: an option that
     * returns nothing is a dead end the visitor has to discover by clicking it.
     *
     * @return Collection<int, array{value: int, label: string}>
     */
    public function gradeOptions(string $language): Collection
    {
        return $this->rememberOptions('grades', $language, fn (): Collection => $this->gradeOptionsFresh($language));
    }

    /**
     * @return Collection<int, array{value: int, label: string}>
     */
    private function gradeOptionsFresh(string $language): Collection
    {
        $numbers = LibraryBook::query()
            ->published()
            ->when($language !== self::ALL_LANGUAGES, fn (Builder $query) => $query->where('language', $language))
            ->join('library_book_grades', 'library_book_grades.book_id', '=', 'library_books.id')
            ->whereNotNull('library_book_grades.grade_number')
            ->distinct()
            ->orderBy('library_book_grades.grade_number')
            ->pluck('library_book_grades.grade_number');

        $labels = EducationGrade::query()
            ->whereIn('number', $numbers->all())
            ->pluck('name', 'number');

        return $numbers->map(fn ($number): array => [
            'value' => (int) $number,
            'label' => (string) ($labels->get($number) ?? $number),
        ])->values();
    }

    /**
     * @return Collection<int, array{value: string, label: string}>
     */
    public function subjectOptions(string $language): Collection
    {
        return $this->rememberOptions('subjects', $language, fn (): Collection => $this->subjectOptionsFresh($language));
    }

    /**
     * @return Collection<int, array{value: string, label: string}>
     */
    private function subjectOptionsFresh(string $language): Collection
    {
        $ids = LibraryBook::query()
            ->published()
            ->when($language !== self::ALL_LANGUAGES, fn (Builder $query) => $query->where('language', $language))
            ->whereNotNull('subject_id')
            ->distinct()
            ->pluck('subject_id');

        return EducationSubject::query()
            ->whereIn('id', $ids->all())
            ->orderBy('name')
            ->get(['slug', 'name'])
            ->map(fn (EducationSubject $subject): array => [
                'value' => (string) $subject->slug,
                'label' => (string) $subject->name,
            ])
            ->values();
    }

    /**
     * @return Collection<int, array{value: string, label: string}>
     */
    public function typeOptions(): Collection
    {
        return collect(LibraryBookType::cases())
            ->map(fn (LibraryBookType $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
            ])
            ->values();
    }

    /**
     * @return Collection<int, array{value: string, label: string}>
     */
    public function languageOptions(): Collection
    {
        return $this->rememberOptions('languages', self::ALL_LANGUAGES, function (): Collection {
            $codes = LibraryBook::query()->published()->distinct()->pluck('language');

            return collect(ContentLanguages::all())
                ->filter(fn (array $language): bool => $codes->contains($language['code']))
                ->map(fn (array $language): array => [
                    'value' => (string) $language['code'],
                    'label' => (string) $language['native'],
                ])
                ->values();
        });
    }

    /**
     * The filter bar costs three `DISTINCT` scans over the catalogue on every request,
     * including every crawler hit, and answers with a list that changes only when a book
     * is published or withdrawn. A short window rather than an invalidation hook: a stale
     * filter option is a dead end for at most one window, and an entry the writer forgot
     * to bust is a dead end forever.
     *
     * @param  callable(): Collection<int, mixed>  $resolver
     * @return Collection<int, mixed>
     */
    private function rememberOptions(string $bucket, string $language, callable $resolver): Collection
    {
        $key = 'library:options:'.$bucket.':'.$language;

        $cached = Cache::remember($key, now()->addSeconds(self::OPTIONS_CACHE_SECONDS),
            fn (): array => $resolver()->all());

        return collect($cached);
    }

    /**
     * Built field by field. `$book->toArray()` would carry the uploader, the media ids and
     * the provenance columns that are never rendered to a visitor.
     *
     * @return array<string, mixed>
     */
    public function cardPayload(LibraryBook $book, string $locale, ?User $viewer = null): array
    {
        return [
            'id' => (string) $book->public_id,
            'slug' => (string) $book->active_slug,
            'title' => (string) $book->title,
            'type' => $book->type()->value,
            'typeLabel' => $book->type()->label($locale),
            'language' => (string) $book->language,
            'accessLevel' => $book->accessLevel()->value,
            'subject' => $book->subject === null ? null : [
                'slug' => (string) $book->subject->slug,
                'name' => (string) $book->subject->name,
                'icon' => $book->subject->icon,
                'color' => $book->subject->color,
            ],
            'grades' => $book->grades
                ->filter(fn ($grade): bool => $grade->grade_number !== null)
                ->map(fn ($grade): array => [
                    'number' => (int) $grade->grade_number,
                    'label' => (string) ($grade->grade->name ?? $grade->grade_number),
                ])
                ->values()
                ->all(),
            'authors' => is_array($book->authors) ? $book->authors : [],
            'pagesCount' => $book->pages_count,
            'viewsCount' => (int) $book->views_count,
            'coverUrl' => $this->covers->forBook($book),
            'detailUrl' => Localization::path('/library/'.$book->active_slug, $locale),
            // Resolved server-side once; a view that re-decides is a second gate that can
            // disagree with the first.
            'isEntitled' => $this->access->isEntitled($viewer, $book),
            // Null unless a guest may read a bounded preview of this book. The detail
            // view branches on this field and never re-derives the flag, the access
            // level or the cap.
            'previewPages' => $this->access->previewPages($viewer, $book),
            'readUrl' => Localization::path('/library/'.$book->active_slug.'/read', $locale),
        ];
    }

    private function language(Request $request): string
    {
        $requested = strtolower(trim(QueryParam::string($request, 'lang')));

        if ($requested === self::ALL_LANGUAGES) {
            return self::ALL_LANGUAGES;
        }

        $codes = array_column(ContentLanguages::all(), 'code');

        if (in_array($requested, $codes, true)) {
            return $requested;
        }

        return $this->defaultLanguage();
    }

    public function defaultLanguage(): string
    {
        $codes = array_column(ContentLanguages::all(), 'code');

        // The request locale is the default while it holds a book, and it is a UI locale rather
        // than a content language: the two lists overlap but are not the same list.
        $locale = Localization::normalize(app()->getLocale()) ?? Localization::defaultLocale();

        return in_array($locale, $codes, true) && LibraryBook::query()->published()->where('language', $locale)->exists()
            ? $locale
            : self::ALL_LANGUAGES;
    }

    private function grade(Request $request): ?int
    {
        $grade = QueryParam::int($request, 'grade');

        return $grade >= 1 && $grade <= 11 ? $grade : null;
    }

    private function subject(Request $request): ?string
    {
        $slug = trim(QueryParam::string($request, 'subject'));

        if ($slug === '') {
            return null;
        }

        return EducationSubject::query()->where('slug', $slug)->exists() ? $slug : null;
    }

    private function type(Request $request): ?string
    {
        return LibraryBookType::tryNormalize(QueryParam::nullable($request, 'type'))?->value;
    }

    private function sort(Request $request): string
    {
        $sort = strtolower(trim(QueryParam::string($request, 'sort')));

        return in_array($sort, self::SORTS, true) ? $sort : 'newest';
    }

    /**
     * The term each reader hands `supportsFullText()`, so the recovery leg asks the same
     * question the branch it is recovering from asked.
     */
    private function fullTextEligible(string $term): bool
    {
        $term = $this->readerTerm($term);

        return $this->supportsFullText($term, BooleanModeQuery::build($term));
    }

    /**
     * What the active branch searches on: folded while blob reads are on, the raw term on
     * the legacy leg. `SearchService` derives its own from the same two cases.
     */
    private function readerTerm(string $term): string
    {
        return config('search.blob_reads_enabled') ? SearchText::query($term) : $term;
    }

    /**
     * The one place the reader decides to use `MATCH`, so the recovery leg in paginate()
     * has a single switch to turn off. Reached from both the blob and the legacy branch.
     */
    protected function supportsFullText(string $term, string $boolean): bool
    {
        if (! $this->fullTextAvailable || mb_strlen($term) < 3 || $boolean === '') {
            return false;
        }

        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * @param  Builder<LibraryBook>  $query
     */
    private function intersectSearchDocuments(Builder $query, string $term): void
    {
        if (! config('search.blob_reads_enabled')) {
            $this->intersectLegacySearchDocuments($query, $term);

            return;
        }
        $original = $term;
        $term = SearchText::query($term);
        if ($term === '') {
            $query->whereRaw('1 = 0');

            return;
        }
        $escaped = $this->escapeLike($term);
        $boolean = BooleanModeQuery::build($term);
        $legacyBoolean = BooleanModeQuery::build($original);
        $fullText = $this->supportsFullText($term, $boolean);

        $query->whereIn('library_books.id', function ($sub) use ($term, $escaped, $fullText, $boolean, $legacyBoolean): void {
            $sub->select('searchable_id')
                ->from('search_documents')
                ->where('searchable_type', 'library_book')
                ->where('status', 'active');

            if ($fullText) {
                if (config('search.blob_only')) {
                    $sub->whereRaw('MATCH(search_blob) AGAINST (? IN BOOLEAN MODE)', [$boolean]);
                } else {
                    $sub->where(function ($inner) use ($boolean, $legacyBoolean): void {
                        $inner->whereRaw('MATCH(title, description, keywords) AGAINST (? IN BOOLEAN MODE)', [$legacyBoolean])
                            ->orWhereRaw('MATCH(search_blob) AGAINST (? IN BOOLEAN MODE)', [$boolean]);
                    });
                }

                return;
            }

            if (mb_strlen($term) < 3) {
                $sub->where(function ($inner) use ($term, $escaped): void {
                    $inner->whereRaw("LOWER(COALESCE(search_blob, title)) LIKE ? ESCAPE '!'", [mb_strtolower($escaped.'%')]);
                    if (preg_match('/^[\pL\pN]/u', $term) === 1) {
                        $inner->orWhereRaw("LOWER(search_blob) LIKE ? ESCAPE '!'", [mb_strtolower('% '.$escaped.'%')]);
                    }
                });

                return;
            }

            $binding = mb_strtolower('%'.$escaped.'%');
            $sub->where(function ($inner) use ($binding): void {
                $inner->whereRaw("LOWER(search_blob) LIKE ? ESCAPE '!'", [$binding])
                    ->orWhere(function ($legacy) use ($binding): void {
                        $legacy->whereNull('search_blob')->where(function ($text) use ($binding): void {
                            $text->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$binding])
                                ->orWhereRaw("LOWER(COALESCE(description, '')) LIKE ? ESCAPE '!'", [$binding])
                                ->orWhereRaw("LOWER(COALESCE(keywords, '')) LIKE ? ESCAPE '!'", [$binding]);
                        });
                    });
            });
        });
    }

    private function intersectLegacySearchDocuments(Builder $query, string $term): void
    {
        $escaped = $this->escapeLike($term);
        $boolean = BooleanModeQuery::build($term);
        $fullText = $this->supportsFullText($term, $boolean);
        $query->whereIn('library_books.id', function ($sub) use ($term, $escaped, $fullText, $boolean): void {
            $sub->select('searchable_id')->from('search_documents')
                ->where('searchable_type', 'library_book')->where('status', 'active');
            if ($fullText) {
                $sub->whereRaw('MATCH(title, description, keywords) AGAINST (? IN BOOLEAN MODE)', [$boolean]);

                return;
            }
            if (mb_strlen($term) < 3) {
                $sub->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [mb_strtolower($escaped.'%')]);

                return;
            }
            $binding = mb_strtolower('%'.$escaped.'%');
            $sub->where(function ($inner) use ($binding): void {
                $inner->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$binding])
                    ->orWhereRaw("LOWER(COALESCE(description, '')) LIKE ? ESCAPE '!'", [$binding])
                    ->orWhereRaw("LOWER(COALESCE(keywords, '')) LIKE ? ESCAPE '!'", [$binding]);
            });
        });
    }

    /**
     * `!` rather than a backslash, and paired with an explicit `ESCAPE` clause at the call
     * site: MySQL defaults to backslash and SQLite has no default at all, so an escaped
     * `%` matched as a wildcard in the one environment the behaviour is asserted in.
     * Same convention as `SearchService`.
     */
    private function escapeLike(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }
}
