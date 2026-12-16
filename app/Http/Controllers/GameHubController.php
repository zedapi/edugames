<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GameControllerHelpers;
use App\Http\Controllers\Concerns\RedirectsPastLastPage;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\FreeGameLeaderboardService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameHubCacheService;
use App\Services\Games\GamePlayStatsService;
use App\Support\ContentLanguages;
use App\Support\QueryParam;
use App\Support\StructuredData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class GameHubController extends Controller
{
    use GameControllerHelpers;
    use RedirectsPastLastPage;

    /**
     * The key the Other level takes in the subject-availability map and in the
     * applied-filter chip. It is never a grade id, so it cannot collide.
     */
    public const GRADE_OTHER_KEY = 'other';

    public function __construct(
        private readonly GameContentService $games,
        private readonly GamePlayStatsService $stats,
        private readonly GameHubCacheService $hubCache,
        private readonly FreeGameLeaderboardService $leaderboards,
    ) {}

    public function tugOfWarHub(Request $request): RedirectResponse|View
    {
        $user = $request->user();
        $tab = $this->resolveHubTab($request);
        $catalog = $this->educationCatalog();
        $filters = $this->resolveHubFilters($request, $catalog);

        // Both panels load in a single request; the tab toggle is client-side.
        $demoSets = $filters['has_grade_subject_filters']
            ? collect()
            : $this->withDemoPlayCounts(
                collect($this->games->tugOfWarDemoCatalog(app()->getLocale()))
                    ->filter(fn (array $demo): bool => $this->demoMatchesLanguageFilter($demo, $filters['language'] ?? null))
                    ->values(),
                GameContentService::GAME_TUG_OF_WAR,
            );

        $publicSets = $this->hubPaginator($request, $user, 'public', GameContentService::GAME_TUG_OF_WAR, $filters, 'public_page');
        $mineSets = $user
            ? $this->hubPaginator($request, $user, 'me', GameContentService::GAME_TUG_OF_WAR, $filters, 'me_page')
            : null;
        $activeSets = $tab === 'me' && $mineSets ? $mineSets : $publicSets;

        if ($redirect = $this->redirectPastLastPage($activeSets)) {
            return $redirect;
        }

        return view('pages.games.tug-of-war-hub', [
            'title' => __('games.tug_of_war_hub_title'),
            'seo' => $this->hubSeo(GameContentService::GAME_TUG_OF_WAR, (string) __('games.tug_of_war_hub_title'), $activeSets),
            'sets' => $activeSets,
            'demoSets' => $demoSets,
            'publicSets' => $publicSets,
            'mineSets' => $mineSets,
            'currentTab' => $tab,
            'canViewPrivateTab' => (bool) $user,
            'gradeOptions' => $catalog['grades'],
            'subjectOptions' => $this->filterableSubjects($catalog['subjects'], $filters['grade_id'], $filters['subject_id'], ($filters['grade_other'] ?? false) === true),
            'subjectCatalog' => $catalog['subjects'],
            'subjectAvailability' => $this->combinedSubjectAvailability($user, GameContentService::GAME_TUG_OF_WAR),
            'languageOptions' => $this->hubLanguageOptions(
                $user,
                $tab,
                GameContentService::GAME_TUG_OF_WAR,
                // The demo catalog is listed on the public panel and honours the
                // language filter, so its languages must be filterable too.
                collect($this->games->tugOfWarDemoCatalog(app()->getLocale()))->pluck('language')->all(),
            ),
            'selectedGradeId' => $this->selectedGradeValue($filters),
            'selectedSubjectId' => (string) ($filters['subject_id'] ?? ''),
            'selectedLanguage' => (string) ($filters['language'] ?? ''),
        ]);
    }

    public function barabanHub(Request $request): RedirectResponse|View
    {
        return $this->renderSimpleHub($request, GameContentService::GAME_BARABAN, 'pages.games.baraban-hub', __('baraban.page_title'));
    }

    public function matchPairsHub(Request $request): RedirectResponse|View
    {
        return $this->renderSimpleHub($request, GameContentService::GAME_MATCH_PAIRS, 'pages.games.match-pairs-hub', __('games.match_pairs_hub_title'));
    }

    public function jeopardyHub(Request $request): RedirectResponse|View
    {
        return $this->renderSimpleHub($request, GameContentService::GAME_JEOPARDY, 'pages.games.jeopardy-hub', __('jeopardy.hub_title'));
    }

    public function ticketsHub(Request $request): RedirectResponse|View
    {
        return $this->renderSimpleHub($request, GameContentService::GAME_TICKETS, 'pages.games.tickets-hub', __('tickets.hub_title'));
    }

    public function trueFalseHub(Request $request): RedirectResponse|View
    {
        return $this->renderSimpleHub($request, GameContentService::GAME_TRUE_FALSE, 'pages.games.true-false-hub', __('true_false.hub_title'));
    }

    public function oddOneOutHub(Request $request): RedirectResponse|View
    {
        return $this->renderSimpleHub(
            $request,
            GameContentService::GAME_ODD_ONE_OUT,
            'pages.games.odd-one-out-hub',
            __('odd_one_out.hub_title'),
            ['boards' => $this->oddOneOutBoards()],
        );
    }

    /**
     * @return array<string, list<array{rank: int, username: string, score: int, time: int}>>
     */
    private function oddOneOutBoards(): array
    {
        $store = Cache::store((string) config('games.hub_cache.store', config('cache.default')));

        return $store->remember('games:odd-one-out:hub-boards', 60, function (): array {
            $boards = [];

            foreach (GameContentService::ODD_ONE_OUT_BOARDS as $level => $board) {
                $boards[$level] = array_slice($this->leaderboards->leaderboard($board['slug']), 0, 5);
            }

            return $boards;
        });
    }

    public function groupingHub(Request $request): RedirectResponse|View
    {
        return $this->renderSimpleHub($request, GameContentService::GAME_GROUPING, 'pages.games.grouping-hub', __('grouping.title'));
    }

    private function renderSimpleHub(Request $request, string $gameKey, string $view, string $title, array $extra = []): RedirectResponse|View
    {
        $user = $request->user();
        $tab = $this->resolveHubTab($request);
        $catalog = $this->educationCatalog();
        $filters = $this->resolveHubFilters($request, $catalog);

        $publicSets = $this->hubPaginator($request, $user, 'public', $gameKey, $filters, 'public_page');
        $mineSets = $user ? $this->hubPaginator($request, $user, 'me', $gameKey, $filters, 'me_page') : null;
        $activeSets = $tab === 'me' && $mineSets ? $mineSets : $publicSets;

        if ($redirect = $this->redirectPastLastPage($activeSets)) {
            return $redirect;
        }

        return view($view, [
            ...$extra,
            'title' => $title,
            'seo' => $this->hubSeo($gameKey, $title, $activeSets),
            'sets' => $activeSets,
            'publicSets' => $publicSets,
            'mineSets' => $mineSets,
            'currentTab' => $tab,
            'canViewPrivateTab' => (bool) $user,
            'gradeOptions' => $catalog['grades'],
            'subjectOptions' => $this->filterableSubjects($catalog['subjects'], $filters['grade_id'], $filters['subject_id'], ($filters['grade_other'] ?? false) === true),
            'subjectCatalog' => $catalog['subjects'],
            'subjectAvailability' => $this->combinedSubjectAvailability($user, $gameKey),
            'languageOptions' => $this->hubLanguageOptions($user, $tab, $gameKey),
            'selectedGradeId' => $this->selectedGradeValue($filters),
            'selectedSubjectId' => (string) ($filters['subject_id'] ?? ''),
            'selectedLanguage' => (string) ($filters['language'] ?? ''),
        ]);
    }

    /**
     * Subject availability across both hub panels (public + the viewer's own),
     * so the shared filter offers a subject when either panel has content for
     * the chosen grade. Falls back to the public map for guests.
     *
     * @return array<int, array<int, int|string>>
     */
    private function combinedSubjectAvailability(?User $user, string $gameKey): array
    {
        $merged = $this->hubSubjectAvailability($user, 'public', $gameKey);

        if (! $user) {
            return $merged;
        }

        foreach ($this->hubSubjectAvailability($user, 'me', $gameKey) as $grade => $subjects) {
            $merged[$grade] = collect($merged[$grade] ?? [])->merge($subjects)->unique()->values()->all();
        }

        return $merged;
    }

    // ── private helpers ───────────────────────────────────────────────────────

    /**
     * @return array{json_ld: array<string, mixed>, page: LengthAwarePaginator}
     */
    private function hubSeo(string $gameKey, string $title, LengthAwarePaginator $activeSets): array
    {
        return [
            'json_ld' => StructuredData::gameBreadcrumbs(
                $title,
                route($this->hubRouteName($gameKey), ['locale' => app()->getLocale()]),
            ),
            'page' => $activeSets,
        ];
    }

    private function hubPerPage(): int
    {
        return max(1, min(500, (int) config('games.hub_per_page', 24)));
    }

    private function hubPaginator(
        Request $request,
        ?User $user,
        string $tab,
        string $gameKey,
        array $filters,
        string $pageName = 'page',
    ): LengthAwarePaginator {
        $page = max(1, (int) $request->integer($pageName, 1));
        $perPage = $this->hubPerPage();
        $resolver = function () use ($user, $tab, $gameKey, $filters, $page, $perPage): array {
            $query = $this->visibleSetsQuery($user, $tab, $gameKey, $filters);

            if ($tab === 'public') {
                $query->orderByDesc($query->qualifyColumn('plays_count'));
            }

            $query->orderByDesc($query->qualifyColumn('updated_at'))
                ->orderByDesc($query->qualifyColumn('id'));

            return [
                'ids' => (clone $query)
                    ->forPage($page, $perPage)
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all(),
                'total' => (clone $query)->toBase()->getCountForPagination(),
            ];
        };

        $payload = $tab === 'public'
            ? $this->hubCache->rememberPublicPage($gameKey, $filters, $page, $perPage, $resolver)
            : $this->hubCache->rememberOwnerPage($gameKey, (int) $user?->getKey(), $filters, $page, $perPage, $resolver);

        $items = $this->hydrateHubSets((array) ($payload['ids'] ?? []));
        $this->stats->mergePendingCounts($items, $gameKey);

        return (new LengthAwarePaginator(
            $items,
            max(0, (int) ($payload['total'] ?? 0)),
            $perPage,
            $page,
            ['path' => $request->url()],
        ))->setPageName($pageName)
            ->appends($this->hubPageQuery($filters, $tab))
            ->fragment(self::hubPanelId($tab));
    }

    /**
     * @return array<string, string>
     */
    private function hubPageQuery(array $filters, string $tab): array
    {
        return array_filter([
            'tab' => $tab === 'public' ? 'public' : 'me',
            'grade' => $filters['grade_id'] ? (string) $filters['grade_id'] : '',
            'grade_other' => ($filters['grade_other'] ?? false) ? '1' : '',
            'subject' => (string) ($filters['subject_id'] ?? ''),
            'language' => (string) ($filters['language'] ?? ''),
        ], fn (string $value): bool => $value !== '');
    }

    public static function hubPanelId(string $tab): string
    {
        return $tab === 'public' ? 'hub-panel-public' : 'hub-panel-me';
    }

    private function hydrateHubSets(array $ids): \Illuminate\Support\Collection
    {
        if ($ids === []) {
            return collect();
        }

        $models = ContentSet::query()
            ->with([
                'owner:id,name,is_verified',
                'owner.profile:id,user_id,display_name',
                'grade:id,name,name_ru,number',
                'subject:id,name,name_ru,name_en,name_de,name_es',
                'coverMedia:id,disk,path,original_name',
            ])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy(fn (ContentSet $set): int => (int) $set->getKey());

        return collect($ids)
            ->map(fn ($id) => $models->get((int) $id))
            ->filter()
            ->values();
    }

    private function resolveHubTab(Request $request): string
    {
        if (! $request->user()) {
            return 'public';
        }

        return in_array(QueryParam::nullable($request, 'tab'), ['me', 'private'], true) ? 'me' : 'public';
    }

    /**
     * The languages that actually have sets in this hub tab, so the filter never
     * offers a choice that returns nothing. Deliberately scoped through
     * visibleSetsQuery — the same scope as the set list — so the public tab only
     * ever sees published public sets and the private tab only the viewer's own.
     * Deriving it from all rows would leak which languages other owners use.
     *
     * Grade/subject filters are intentionally not applied: the options stay
     * stable while the viewer adjusts the other filters.
     *
     * @param  array<int, string>  $extraCodes
     * @return array<string, array{native: string, english: string}>
     */
    private function hubLanguageOptions(?User $user, string $tab, string $gameKey, array $extraCodes = []): array
    {
        $codes = $this->hubCache->rememberLanguageOptions(
            $gameKey,
            $tab,
            $user ? (int) $user->getKey() : null,
            fn (): array => $this->visibleSetsQuery($user, $tab, $gameKey)
                ->distinct()
                ->pluck('language')
                ->all(),
        );

        $supported = collect([...$codes, ...$extraCodes])
            ->map(fn ($code): ?string => ContentLanguages::normalize((string) $code))
            ->filter(fn (?string $code): bool => ContentLanguages::isSupported($code))
            ->unique()
            ->all();

        // only() keeps the config order (UI locales first, then alphabetical).
        return collect(ContentLanguages::map())->only($supported)->all();
    }

    /**
     * The subjects that actually have sets per grade in this hub tab, so the
     * Fan dropdown only offers subjects that will return results for the chosen
     * grade. Scoped through visibleSetsQuery like hubLanguageOptions so the
     * public tab never leaks which subjects other owners use privately. A set
     * counts toward every grade it targets (the grade_id column plus any
     * config.grade_ids), and toward the 'other' fallback when it has no subject.
     *
     * @return array<int, array<int, int|string>> grade id => subject ids (+ 'other')
     */
    private function hubSubjectAvailability(?User $user, string $tab, string $gameKey): array
    {
        return $this->hubCache->rememberSubjectAvailability(
            $gameKey,
            $tab,
            $user ? (int) $user->getKey() : null,
            function () use ($user, $tab, $gameKey): array {
                $availability = [];

                $this->visibleSetsQuery($user, $tab, $gameKey)
                    ->get(['grade_id', 'subject_id', 'config'])
                    ->each(function (ContentSet $set) use (&$availability): void {
                        $config = (array) $set->config;

                        $grades = collect([(int) $set->grade_id])
                            ->merge(array_map('intval', (array) ($config['grade_ids'] ?? [])))
                            ->filter(fn (int $grade): bool => $grade > 0)
                            ->unique();

                        // A set whose level is the author's own text has no grade
                        // to count toward, so it counts toward the Other key the
                        // filter sends as its own parameter (O-366).
                        /** @var \Illuminate\Support\Collection<int, int|string> $grades */
                        if ($grades->isEmpty() && trim((string) ($config['grade_other'] ?? '')) !== '') {
                            $grades = collect([self::GRADE_OTHER_KEY]);
                        }

                        $subject = $set->subject_id
                            ? (int) $set->subject_id
                            : ((($config['subject_fallback'] ?? null) === 'other') ? 'other' : null);

                        if ($subject === null || $grades->isEmpty()) {
                            return;
                        }

                        foreach ($grades as $grade) {
                            $availability[$grade][(string) $subject] = $subject;
                        }
                    });

                return collect($availability)
                    ->map(fn (array $subjects): array => array_values($subjects))
                    ->all();
            },
        );
    }

    private function resolveHubFilters(Request $request, array $catalog): array
    {
        $gradeIds = collect($catalog['grades'])
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        $requestedGradeId = trim(QueryParam::string($request, 'grade'));
        $gradeId = in_array($requestedGradeId, $gradeIds, true) ? (int) $requestedGradeId : null;

        // The sentinel cannot ride on `grade`: that value is matched against the
        // catalogue and anything else becomes null, which is the unfiltered hub.
        $gradeOther = $gradeId === null && trim(QueryParam::string($request, 'grade_other')) === '1';

        $requestedSubjectId = trim(QueryParam::string($request, 'subject'));
        $subjectId = null;

        if (($gradeId !== null || $gradeOther) && $requestedSubjectId !== '') {
            $subjectIds = collect($this->filterableSubjects($catalog['subjects'], $gradeId, $requestedSubjectId, $gradeOther))
                ->pluck('id')
                ->map(fn ($id): string => (string) $id)
                ->all();

            if (in_array($requestedSubjectId, $subjectIds, true)) {
                $subjectId = $requestedSubjectId;
            }
        }

        $requestedLanguage = ContentLanguages::normalize(QueryParam::string($request, 'language'));
        $language = ContentLanguages::isSupported($requestedLanguage) ? $requestedLanguage : null;

        return [
            'grade_id' => $gradeId,
            'grade_other' => $gradeOther,
            'subject_id' => $subjectId,
            'language' => $language,
            'has_grade_subject_filters' => $gradeId !== null || $gradeOther || $subjectId !== null,
        ];
    }

    /**
     * The grade dropdown's own value: a catalogue id, the Other sentinel, or
     * empty. The sentinel never reaches the `grade` query parameter.
     */
    private function selectedGradeValue(array $filters): string
    {
        if ($filters['grade_id'] ?? null) {
            return (string) $filters['grade_id'];
        }

        return ($filters['grade_other'] ?? false) === true ? self::GRADE_OTHER_KEY : '';
    }

    private function filterableSubjects(array $subjects, ?int $gradeId, ?string $selectedSubjectId = null, bool $gradeOther = false): array
    {
        if (! $gradeId && ! $gradeOther) {
            return [];
        }

        $subjectCollection = collect($subjects);
        $fallback = $subjectCollection->first(fn (array $subject): bool => ($subject['is_fallback'] ?? false) === true);
        $real = $subjectCollection->reject(fn (array $subject): bool => ($subject['is_fallback'] ?? false) === true);

        // The Other level has no academic grade->subject association, so the
        // whitelist is the whole catalogue and the dropdown is faceted client
        // side from the availability map (O-366).
        $filtered = $gradeId === null
            ? $real->values()
            : $real
                ->filter(fn (array $subject): bool => $this->catalogSubjectMatchesGrade($subject, $gradeId))
                ->values();

        if ($fallback) {
            return [...$filtered->all(), $fallback];
        }

        return $filtered->all();
    }

    private function withDemoPlayCounts(\Illuminate\Support\Collection $demoSets, string $gameKey): \Illuminate\Support\Collection
    {
        if ($demoSets->isEmpty()) {
            return $demoSets;
        }

        $counts = $this->stats->demoPlayCounts(
            $demoSets->pluck('slug')->map(fn ($slug): string => (string) $slug)->all(),
            $gameKey,
        );

        return $demoSets
            ->map(function (array $demo) use ($counts): array {
                $demo['plays_count'] = (int) ($counts[(string) ($demo['slug'] ?? '')] ?? 0);

                return $demo;
            })
            ->values();
    }

    private function demoMatchesLanguageFilter(array $demo, ?string $language): bool
    {
        if (! is_string($language) || $language === '') {
            return true;
        }

        $demoLanguage = ContentLanguages::normalize((string) ($demo['language'] ?? ''));

        return $demoLanguage === $language;
    }

    private function catalogSubjectMatchesGrade(array $subject, int $gradeId): bool
    {
        $gradeIds = collect((array) ($subject['grade_ids'] ?? []))
            ->map(fn ($id): string => (string) $id)
            ->filter()
            ->all();

        if ($gradeIds !== []) {
            return in_array((string) $gradeId, $gradeIds, true);
        }

        return (int) ($subject['grade_id'] ?? 0) === $gradeId;
    }

    private function visibleSetsQuery(
        ?User $user,
        string $tab = 'public',
        string $gameKey = GameContentService::GAME_TUG_OF_WAR,
        array $filters = [],
    ): Builder {
        $query = ContentSet::query()
            ->where('type', GameContentService::SET_TYPE)
            ->where('status', 'published')
            ->where(function (Builder $builder) use ($gameKey): void {
                $builder
                    ->where('config->game_key', $gameKey)
                    ->orWhereJsonContains('config->supported_games', $gameKey);

                if ($gameKey === GameContentService::GAME_TUG_OF_WAR) {
                    $builder->orWhereNull('config->game_key');
                }
            });

        if (in_array($tab, ['me', 'private'], true)) {
            abort_unless($user, 403);

            $query->where('owner_id', $user->getKey());
        } else {
            $query->where('visibility', GameContentService::VISIBILITY_PUBLIC);
        }

        if (isset($filters['grade_id']) && (int) $filters['grade_id'] > 0) {
            $gradeId = (int) $filters['grade_id'];

            $query->where(function (Builder $builder) use ($gradeId): void {
                $builder
                    ->where('grade_id', $gradeId)
                    ->orWhereJsonContains('config->grade_ids', $gradeId)
                    ->orWhereJsonContains('config->grade_ids', (string) $gradeId);
            });
        }

        if (($filters['grade_other'] ?? false) === true) {
            // One rule for all three readers: the query, gradeOtherLabel() and the
            // availability map all treat an empty label as no level.
            $query
                ->whereNull('grade_id')
                ->whereNotNull('config->grade_other')
                ->where('config->grade_other', '!=', '');
        }

        $subjectId = trim((string) ($filters['subject_id'] ?? ''));

        if ($subjectId === 'other') {
            $query
                ->whereNull('subject_id')
                ->where('config->subject_fallback', 'other');
        } elseif ($subjectId !== '' && ctype_digit($subjectId)) {
            $query->where('subject_id', (int) $subjectId);
        }

        $language = trim((string) ($filters['language'] ?? ''));
        if ($language !== '') {
            $query->where('language', $language);
        }

        return $query;
    }
}
