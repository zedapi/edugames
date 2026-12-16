<?php

namespace App\Http\Controllers;

use App\Models\ContentSet;
use App\Models\OnlineQuizSubject;
use App\Services\Games\GameContentService;
use App\Services\Games\GamePlayStatsService;
use App\Services\Games\OnlineQuizService;
use App\Support\QueryParam;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class MyGamesController extends Controller
{
    public const TAB_SETS = 'sets';

    public const TAB_QUIZ = 'quiz';

    private const SORT_DEFAULT = 'recent';

    private const SORT_POPULAR = 'popular';

    /**
     * @var list<string>
     */
    private const SET_SORTS = ['recent', 'newest', 'oldest', 'popular'];

    /**
     * @var list<string>
     */
    private const QUIZ_SORTS = ['recent', 'newest', 'oldest'];

    /**
     * @var array<string, array{play_text: string, count_key?: string, launch_attribute?: string}>
     */
    private const CARD_PRESENTATION = [
        'tug_of_war' => ['play_text' => 'games.play_tug_of_war'],
        'baraban' => ['play_text' => 'baraban.play', 'launch_attribute' => 'baraban-launch'],
        'match_pairs' => ['play_text' => 'games.play_match_pairs', 'count_key' => 'games.match_pairs.pair_count'],
        'grouping' => ['play_text' => 'games.start_game', 'count_key' => 'grouping.element_count'],
        'jeopardy' => ['play_text' => 'jeopardy.play_button'],
        'tickets' => ['play_text' => 'tickets.play_button'],
        'true_false' => ['play_text' => 'true_false.play_button'],
        'odd_one_out' => ['play_text' => 'odd_one_out.play_button'],
    ];

    public function __construct(
        private readonly GamePlayStatsService $stats,
        private readonly OnlineQuizService $onlineQuiz,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        $games = $this->gameOptions();
        $game = QueryParam::string($request, 'game');
        $visibility = QueryParam::string($request, 'visibility');
        $filters = [
            'game' => array_key_exists($game, $games) ? $game : '',
            'visibility' => in_array($visibility, [GameContentService::VISIBILITY_PUBLIC, GameContentService::VISIBILITY_PRIVATE], true) ? $visibility : '',
            'q' => mb_substr(trim(QueryParam::string($request, 'q')), 0, 100),
        ];
        $hasFilters = $filters['game'] !== '' || $filters['visibility'] !== '' || $filters['q'] !== '';
        $sort = $this->resolveSort($request, 'sort', self::SET_SORTS);
        $quizSort = $this->resolveSort($request, 'quiz_sort', self::QUIZ_SORTS);
        $requestedTab = QueryParam::string($request, 'tab');
        $keptTab = in_array($requestedTab, [self::TAB_SETS, self::TAB_QUIZ], true) ? $requestedTab : null;
        $perPage = max(1, min(500, (int) config('games.hub_per_page', 24)));

        $page = $this->requestedPage($request, 'page', $perPage);

        $sets = $sort === self::SORT_POPULAR
            ? $this->playedSetsPage($request, (int) $user->getKey(), $filters, $perPage, $page)
            : $this->setsQuery((int) $user->getKey(), $filters, $sort)->paginate($perPage, ['*'], 'page', $page);

        $sets = $sets->withQueryString()
            ->appends('tab', self::TAB_SETS)
            ->fragment('hub-panel-'.self::TAB_SETS);

        if ($sets->isEmpty() && $sets->currentPage() > 1) {
            return redirect()->to($this->lastPageUrl($sets, $keptTab ?? self::TAB_SETS));
        }

        $this->mergePlayCounts($sets->getCollection());

        $quizQuery = OnlineQuizSubject::query()
            ->where('user_id', $user->getKey())
            ->with('user:id,name,is_verified')
            ->with(['grade:id,name,name_ru,number', 'subject:id,name,name_ru,name_en,name_de,name_es', 'coverMedia:id,uuid,disk,path,original_name,mime_type,metadata'])
            ->withCount(OnlineQuizService::playableQuestionCount());

        $quizSubjects = $this->applyQuizOrdering($quizQuery, $quizSort)
            ->paginate($perPage, ['*'], 'quiz_page')
            ->withQueryString()
            ->appends('tab', self::TAB_QUIZ)
            ->fragment('hub-panel-'.self::TAB_QUIZ);

        if ($quizSubjects->isEmpty() && $quizSubjects->currentPage() > 1) {
            return redirect()->to($this->lastPageUrl($quizSubjects, $keptTab ?? self::TAB_QUIZ));
        }

        $quizSubjects->through(fn (OnlineQuizSubject $subject): array => [
            'model' => $subject,
            ...$this->onlineQuiz->readiness($subject, (int) ($subject->playable_questions_count ?? 0)),
        ]);

        $hasQuiz = $quizSubjects->total() > 0;
        $tab = $hasQuiz && ($requestedTab === self::TAB_QUIZ || ($requestedTab === '' && ! $hasFilters && $sets->total() === 0))
            ? self::TAB_QUIZ
            : self::TAB_SETS;

        return view('pages.games.my-games', [
            'title' => __('games.my_games.title'),
            'sets' => $sets,
            'quizSubjects' => $quizSubjects,
            'currentTab' => $tab,
            'gameOptions' => $games,
            'filters' => $filters,
            'hasFilters' => $hasFilters,
            'sort' => $sort,
            'quizSort' => $quizSort,
            'sortOptions' => self::SET_SORTS,
            'quizSortOptions' => self::QUIZ_SORTS,
            'cardPresentation' => $this->cardPresentation(),
            'createOptions' => $this->createOptions(),
        ]);
    }

    /**
     * `plays_count` is raised once a day by the analytics fold, while each card prints the
     * live merged figure, so ranking on the column alone would contradict the numbers on
     * screen. The scope is one owner's own library, so the merged value is computed for
     * every matching row and the page is cut from that order.
     *
     * @param  array{game: string, visibility: string, q: string}  $filters
     * @return Paginator<int, ContentSet>
     */
    private function playedSetsPage(Request $request, int $userId, array $filters, int $perPage, int $page): Paginator
    {
        $ranked = $this->setsQuery($userId, $filters, self::SORT_DEFAULT)
            ->select(['id', 'plays_count', 'updated_at', 'config'])
            ->withOnly([])
            ->get();

        $this->mergePlayCounts($ranked);

        $ids = $ranked
            ->sortByDesc(fn (ContentSet $set): array => [
                (int) ($set->display_plays_count ?? $set->plays_count ?? 0),
                (string) $set->updated_at,
                (int) $set->getKey(),
            ])
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $total = count($ids);
        $lastPage = (int) max(1, ceil($total / $perPage));
        $pageIds = $page > $lastPage ? [] : array_slice($ids, ($page - 1) * $perPage, $perPage);
        $items = $pageIds === []
            ? collect()
            : $this->setsQuery($userId, $filters, self::SORT_DEFAULT)
                ->whereIn('id', $pageIds)
                ->get()
                ->sortBy(fn (ContentSet $set): int => array_search((int) $set->getKey(), $pageIds, true))
                ->values();

        return new Paginator($items, $total, $perPage, $page, ['path' => $request->url()]);
    }

    private function mergePlayCounts(Collection $sets): void
    {
        $sets->groupBy(fn (ContentSet $set): string => $this->gameKeyOf($set))
            ->each(fn (Collection $group, string $gameKey) => $this->stats->mergePendingCounts($group, $gameKey));
    }

    private function requestedPage(Request $request, string $key, int $perPage): int
    {
        // The page times the page size must stay inside the integer range: a float offset
        // reaches array_slice() as a TypeError and Builder::offset() casts it back to zero.
        return max(1, min($request->integer($key, 1), intdiv(PHP_INT_MAX, max(1, $perPage))));
    }

    /**
     * @param  list<string>  $allowed
     */
    private function resolveSort(Request $request, string $key, array $allowed): string
    {
        $sort = strtolower(trim(QueryParam::string($request, $key)));

        return in_array($sort, $allowed, true) ? $sort : self::SORT_DEFAULT;
    }

    private function lastPageUrl(LengthAwarePaginator $paginator, string $tab): string
    {
        return $paginator->appends('tab', $tab)->fragment('hub-panel-'.$tab)->url($paginator->lastPage());
    }

    /**
     * @return list<array{label: string, url: string}>
     */
    private function createOptions(): array
    {
        $locale = app()->getLocale();

        return collect($this->cardPresentation())
            ->map(fn (array $presentation, string $gameKey): array => [
                'label' => $presentation['label'],
                'url' => route('games.create', ['locale' => $locale, 'game' => str_replace('_', '-', $gameKey)]),
            ])
            ->values()
            ->push([
                'label' => (string) __('games.my_games.tab_quiz'),
                'url' => route('games.online-quiz.subjects.create', ['locale' => $locale]),
            ])
            ->all();
    }

    /**
     * @param  array{game: string, visibility: string, q: string}  $filters
     * @return Builder<ContentSet>
     */
    private function setsQuery(int $userId, array $filters, string $sort): Builder
    {
        $query = ContentSet::query()
            ->where('owner_id', $userId)
            ->where('type', GameContentService::SET_TYPE)
            ->where('status', 'published')
            ->with([
                'owner:id,name,is_verified',
                'owner.profile:id,user_id,display_name',
                'grade:id,name,name_ru,number',
                'subject:id,name,name_ru,name_en,name_de,name_es',
                'coverMedia:id,disk,path,original_name',
            ]);

        if ($filters['game'] !== '') {
            $query->where(function (Builder $builder) use ($filters): void {
                $builder->where('config->game_key', $filters['game']);

                if ($filters['game'] === GameContentService::GAME_TUG_OF_WAR) {
                    $builder->orWhereNull('config->game_key');
                }
            });
        }

        if ($filters['visibility'] !== '') {
            $query->where('visibility', $filters['visibility']);
        }

        if ($filters['q'] !== '') {
            $query->whereRaw("title like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']).'%']);
        }

        return $this->applySetOrdering($query, $sort);
    }

    /**
     * @param  Builder<ContentSet>  $query
     * @return Builder<ContentSet>
     */
    private function applySetOrdering(Builder $query, string $sort): Builder
    {
        return match ($sort) {
            'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
            'oldest' => $query->orderByRaw('created_at is null')->orderBy('created_at')->orderBy('id'),
            default => $query->orderByDesc('updated_at')->orderByDesc('id'),
        };
    }

    /**
     * @param  Builder<OnlineQuizSubject>  $query
     * @return Builder<OnlineQuizSubject>
     */
    private function applyQuizOrdering(Builder $query, string $sort): Builder
    {
        return match ($sort) {
            'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
            'oldest' => $query->orderBy('created_at')->orderBy('id'),
            default => $query->orderByDesc('updated_at')->orderByDesc('id'),
        };
    }

    /**
     * @return array<string, string>
     */
    private function gameOptions(): array
    {
        return collect((array) config('games.supported_games', []))
            ->filter(fn ($game, $key): bool => isset(self::CARD_PRESENTATION[$key]))
            ->map(fn (array $game): string => (string) __((string) ($game['label'] ?? '')))
            ->all();
    }

    /**
     * @return array<string, array{label: string, play_route_name: string, play_text: string, count_key: string, launch_attribute: ?string}>
     */
    private function cardPresentation(): array
    {
        $games = (array) config('games.supported_games', []);

        return collect(self::CARD_PRESENTATION)
            ->filter(fn ($presentation, string $key): bool => isset($games[$key]['play_route_name']))
            ->map(fn (array $presentation, string $key): array => [
                'label' => (string) __((string) ($games[$key]['label'] ?? '')),
                'play_route_name' => (string) $games[$key]['play_route_name'],
                'play_text' => (string) __($presentation['play_text']),
                'count_key' => $presentation['count_key'] ?? 'games.questions_count',
                'launch_attribute' => $presentation['launch_attribute'] ?? null,
            ])
            ->all();
    }

    private function gameKeyOf(ContentSet $set): string
    {
        $key = (string) data_get($set->config, 'game_key', '');

        return isset(self::CARD_PRESENTATION[$key]) ? $key : GameContentService::GAME_TUG_OF_WAR;
    }
}
