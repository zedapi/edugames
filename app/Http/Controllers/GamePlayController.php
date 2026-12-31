<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GameControllerHelpers;
use App\Http\Middleware\RecordVisitorAnalytics;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\BarabanAnswerGrader;
use App\Services\Games\ContentFreeze;
use App\Services\Games\FreeGameLeaderboardService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameHubCacheService;
use App\Services\Games\GamePlayStatsService;
use App\Services\Games\GameSetQuota;
use App\Services\Games\GameProjectionService;
use App\Services\Games\GuestRoundQuota;
use App\Services\Games\TugOfWarRoundService;
use App\Services\Maths\MathsContent;
use App\Support\ApiResponse;
use App\Support\ContentSetRobots;
use App\Support\GameBackground;
use App\Support\GuestGateCopy;
use App\Support\Localization;
use App\Support\MediaAsset;
use App\Support\OpenLessons;
use App\Support\SafeExternalFailure;
use App\Support\StructuredData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class GamePlayController extends Controller
{
    use GameControllerHelpers;

    private const PAGE_COUNTED_GAMES = [
        GameContentService::GAME_JEOPARDY,
        GameContentService::GAME_TICKETS,
        GameContentService::GAME_TRUE_FALSE,
        GameContentService::GAME_ODD_ONE_OUT,
        GameContentService::GAME_MATCH_PAIRS,
        GameContentService::GAME_GROUPING,
        GameContentService::GAME_BARABAN,
    ];

    public function __construct(
        private readonly GameContentService $games,
        private readonly GamePlayStatsService $stats,
        private readonly DailyAnalyticsService $analytics,
        private readonly GameHubCacheService $hubCache,
        private readonly TugOfWarRoundService $tugRounds,
        private readonly GuestRoundQuota $quota,
        private readonly GameProjectionService $projection,
        private readonly ContentFreeze $freeze,
        private readonly FreeGameLeaderboardService $leaderboard,
        private readonly GameSetQuota $gameSets,
    ) {}

    /**
     * Play-time gate. Unlike `supportsGame()`, which still guards authoring and
     * the online game, this also allows a game the set can be projected into.
     */
    private function authorizePlay(Request $request, ContentSet $contentSet, string $gameKey): void
    {
        if (! $request->expectsJson() || ! $this->games->lessonContinues($request, $contentSet)) {
            $this->authorizeSetAccess($request, $contentSet);
        }

        abort_unless($this->projection->canPlayAs($contentSet, $gameKey, $request->user()), 404);
        OpenLessons::remember($request, $contentSet);
    }

    /**
     * Teachers paste a set link into a messenger before pressing publish, so an
     * unpublished set answers with a page that names that cause; every other
     * refusal is the ordinary not-found page and names nothing of the set.
     */
    private function authorizeSetAccess(Request $request, ContentSet $contentSet): void
    {
        // After the access check: a refusal must not disclose the set's language.
        if ($this->games->canView($request->user(), $contentSet)) {
            $this->redirectToContentLocale($request, $contentSet);

            return;
        }

        abort_if($request->expectsJson(), 403);

        $request->attributes->set('access.denied', true);

        abort_unless($this->games->awaitingPublication($contentSet), 404);

        if (! $request->user()) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        abort(response()->view('pages.games.unpublished-set', ['seo' => ['error_page' => true]], 404));
    }

    /** One set, one address: a foreign locale prefix answers 301 (O-309). */
    private function redirectToContentLocale(Request $request, ContentSet $contentSet): void
    {
        $routeName = $request->route()?->getName();

        if (! in_array($routeName, Localization::CONTENT_SET_ROUTES, true) || $request->expectsJson()) {
            return;
        }

        $contentLocale = Localization::contentSetLocale($contentSet);

        if ($request->route('locale') === $contentLocale) {
            return;
        }

        $target = route($routeName, ['locale' => $contentLocale, 'contentSet' => $contentSet]);
        $query = $request->getQueryString();

        abort(redirect()->to($query !== null && $query !== '' ? $target.'?'.$query : $target, 301));
    }

    /**
     * @return array{description: string, robots?: string}
     */
    private function setSeo(ContentSet $contentSet): array
    {
        $contentSet->loadMissing('subject:id,name,name_ru,name_en,name_de,name_es');

        $seo = ['description' => $contentSet->seoSummary()];

        if (! ContentSetRobots::isIndexed($contentSet)) {
            $seo['robots'] = ContentSetRobots::for($contentSet);
        }

        return $seo;
    }

    /**
     * @return array{json_ld: list<array<string, mixed>>, image: ?string}
     */
    private function setStructuredData(ContentSet $contentSet, string $canonical, string $gameKey): array
    {
        $locale = Localization::contentSetLocale($contentSet);
        $previousLocale = App::getLocale();
        // The node describes the canonical document, which is served in the set's own
        // language whatever the reader's kept preference says (O-310).
        App::setLocale($locale);

        try {
            return $this->composeSetStructuredData($contentSet, $canonical, $gameKey);
        } finally {
            App::setLocale($previousLocale);
        }
    }

    /**
     * @return array{json_ld: list<array<string, mixed>>, image: ?string}
     */
    private function composeSetStructuredData(ContentSet $contentSet, string $canonical, string $gameKey): array
    {
        $title = (string) $contentSet->title;

        $set = [
            '@context' => 'https://schema.org',
            '@type' => 'Game',
            'name' => $title,
            'description' => $contentSet->seoSummary(),
            'url' => Localization::configuredAbsoluteUrl($canonical),
            'publisher' => [
                '@type' => 'Organization',
                'name' => (string) __('seo.site_name'),
            ],
        ];

        $language = Localization::normalize($contentSet->language);

        if ($language !== null) {
            $set['inLanguage'] = $language;
        }

        $owner = $contentSet->relationLoaded('owner') ? $contentSet->owner : null;
        $author = $owner === null ? '' : trim((string) ($owner->profile?->display_name ?: $owner->name));

        if ($author !== '') {
            $set['author'] = ['@type' => 'Person', 'name' => $author];
        }

        $subject = $contentSet->relationLoaded('subject') ? $contentSet->subject?->localizedName() : null;

        if (is_string($subject) && trim($subject) !== '') {
            $set['about'] = ['@type' => 'Thing', 'name' => $subject];
        }

        $image = $contentSet->cover_url === null
            ? null
            : Localization::configuredAbsoluteUrl($contentSet->cover_url);

        if ($image !== null) {
            $set['image'] = [$image];
        }

        if ($contentSet->updated_at !== null) {
            $set['dateModified'] = $contentSet->updated_at->toAtomString();
        }

        $hub = $this->gameMeta($gameKey);

        return [
            'json_ld' => [$set, StructuredData::gameSetBreadcrumbs(
                (string) $hub['label'],
                (string) $hub['hub_url'],
                $title,
                $canonical,
            )],
            'image' => $image,
        ];
    }

    /**
     * @param  array<string, mixed>  $demo
     * @return array<string, mixed>|null
     */
    private function demoStructuredData(array $demo, string $canonical, string $locale): ?array
    {
        if (! config('edugames.seo.index', false)) {
            return null;
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'Game',
            'name' => (string) __('games.tug_of_war_title', ['title' => $demo['title']], $locale),
            'description' => (string) $demo['description'],
            'url' => Localization::configuredAbsoluteUrl($canonical),
            'publisher' => [
                '@type' => 'Organization',
                'name' => (string) __('seo.site_name', [], $locale),
            ],
            'inLanguage' => Localization::normalize((string) $demo['language']),
        ];
    }

    public function show(Request $request, string $locale, ContentSet $contentSet): View
    {
        $this->authorizeSetAccess($request, $contentSet);

        // Resolved once for every branch below: this page is the URL teachers
        // share with students, so each game's view must gate its answer key.
        $canSeeAnswers = $this->games->canSeeAnswers($request->user(), $contentSet);

        $contentSet->loadMissing([
            'owner:id,name,is_verified',
            'owner.profile:id,user_id,display_name,avatar_media_id',
            'owner.profile.avatar:id,disk,path,original_name',
            'grade:id,name,name_ru,number',
            'subject:id,name,name_ru,name_en,name_de,name_es',
            'coverMedia:id,disk,path,original_name',
            'items.options.media',
            'items.media',
        ]);
        $gameKey = $this->games->normalizeGameKey((string) data_get($contentSet->config, 'game_key'));
        $this->stats->mergePendingCounts(collect([$contentSet]), $gameKey);
        $playRouteName = $this->playRouteName($gameKey);
        $playLabel = $gameKey === GameContentService::GAME_BARABAN
            ? __('baraban.play')
            : ($gameKey === GameContentService::GAME_MATCH_PAIRS
                ? __('games.play_match_pairs')
                : ($gameKey === GameContentService::GAME_TRUE_FALSE
                    ? __('true_false.play_button')
                    : ($gameKey === GameContentService::GAME_ODD_ONE_OUT
                        ? __('odd_one_out.play_button')
                        : __('games.play_tug_of_war'))));

        // Without this every set page fell back to one platform-wide sentence,
        // so the description was byte-identical across the whole indexable set.
        $setSeo = $this->setSeo($contentSet) + [
            'canonical' => route('games.show', [
                'locale' => Localization::contentSetLocale($contentSet),
                'contentSet' => $contentSet,
            ]),
        ];
        $seoTitle = $contentSet->seoTitle();

        if ($seoTitle !== null) {
            $setSeo['title'] = $seoTitle;
        }

        // Only here: a play route canonicals to this page, so its structured data
        // would describe a document that is not the one it sits on.
        $structured = $this->setStructuredData($contentSet, (string) $setSeo['canonical'], $gameKey);
        $setSeo['json_ld'] = $structured['json_ld'];

        if ($structured['image'] !== null) {
            $setSeo['image'] = $structured['image'];
        }

        if ($gameKey === GameContentService::GAME_GROUPING) {
            return view('pages.games.grouping-show', [
                'title' => $contentSet->title,
                'seo' => $setSeo,
                'set' => $contentSet,
                'grouping' => $this->games->groupingData($contentSet, $locale),
                'canSeeAnswers' => $canSeeAnswers,
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'switchTargets' => $this->switchTargets($request, $locale, $contentSet),
                'playUrl' => route('games.grouping.play', [
                    'locale' => $locale,
                    'contentSet' => $contentSet,
                ]),
                'playLabel' => __('grouping.play'),
            ]);
        }

        if ($gameKey === GameContentService::GAME_MATCH_PAIRS) {
            return view('pages.games.match-pairs-show', [
                'title' => $contentSet->title,
                'seo' => $setSeo,
                'set' => $contentSet,
                'pairs' => $this->games->matchPairsCards($contentSet, $locale),
                'canSeeAnswers' => $canSeeAnswers,
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'switchTargets' => $this->switchTargets($request, $locale, $contentSet),
                'playUrl' => route('games.match-pairs.play', [
                    'locale' => $locale,
                    'contentSet' => $contentSet,
                ]),
                'playLabel' => $playLabel,
            ]);
        }

        if ($gameKey === GameContentService::GAME_JEOPARDY) {
            return view('pages.games.jeopardy-show', [
                'title' => $contentSet->title,
                'seo' => $setSeo,
                'set' => $contentSet,
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'switchTargets' => $this->switchTargets($request, $locale, $contentSet),
                'playUrl' => route('games.jeopardy.play', [
                    'locale' => $locale,
                    'contentSet' => $contentSet,
                ]),
                'playLabel' => __('jeopardy.play_button'),
                'board' => $this->games->jeopardyBoard($contentSet, $locale),
                'canSeeAnswers' => $canSeeAnswers,
            ]);
        }

        if ($gameKey === GameContentService::GAME_TICKETS) {
            return view('pages.games.tickets-show', [
                'title' => $contentSet->title,
                'seo' => $setSeo,
                'set' => $contentSet,
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'switchTargets' => $this->switchTargets($request, $locale, $contentSet),
                'playUrl' => route('games.tickets.play', [
                    'locale' => $locale,
                    'contentSet' => $contentSet,
                ]),
                'playLabel' => __('tickets.play_button'),
                'board' => $this->games->ticketsBoard($contentSet, $locale),
                'canSeeAnswers' => $canSeeAnswers,
            ]);
        }

        return view('pages.games.show', [
            'title' => $contentSet->title,
            'seo' => $setSeo,
            'set' => $contentSet,
            'questions' => $contentSet->items->sortBy('sort_order')->values(),
            'canSeeAnswers' => $canSeeAnswers,
            'gameKey' => $gameKey,
            'gameMeta' => $this->gameMeta($gameKey),
            'switchTargets' => $this->switchTargets($request, $locale, $contentSet),
            'playUrl' => route($playRouteName, [
                'locale' => $locale,
                'contentSet' => $contentSet,
            ]),
            'playLabel' => $playLabel,
        ]);
    }

    public function playJeopardy(Request $request, string $locale, ContentSet $contentSet): View
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_JEOPARDY);

        if (! $this->projection->isNative($contentSet, GameContentService::GAME_JEOPARDY)) {
            $this->projection->beginJeopardyBoard($contentSet, $request->session());
        }

        $board = $this->projection->payloadFor($contentSet, GameContentService::GAME_JEOPARDY, $locale, $request->session());

        $playRecord = null;

        if (($board['questions'] ?? []) !== []) {
            $playRecord = $this->playRecordBoot($request, $contentSet, GameContentService::GAME_JEOPARDY);
            $this->analytics->recordUserEvent(
                DailyAnalyticsService::EVENT_GAMEPLAY_START,
                $request->user(),
                GameContentService::GAME_JEOPARDY,
            );
        }

        return view('pages.games.jeopardy-play', [
            'seo' => $this->setSeo($contentSet),
            'projectionNote' => $this->projection->partialCoverage($contentSet, GameContentService::GAME_JEOPARDY),
            'playRecord' => $playRecord,
            'title' => __('jeopardy.play_title', ['title' => $contentSet->title]),
            'contentSet' => $contentSet,
            'board' => $board,
            'soundBaseUrl' => asset('assets/jeopardy/sound'),
            'newBoardUrl' => $this->projection->jeopardyHasMoreBoards($contentSet)
                ? route('games.jeopardy.play', ['locale' => $locale, 'contentSet' => $contentSet])
                : null,
            'gameConfig' => [
                'maxTeams' => (int) config('games.jeopardy.max_teams', 6),
            ],
        ]);
    }

    public function jeopardyBoard(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_JEOPARDY);

        $payload = $this->projection->payloadFor($contentSet, GameContentService::GAME_JEOPARDY, $locale, $request->session());

        return response()
            ->json($payload)
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function playTickets(Request $request, string $locale, ContentSet $contentSet): View
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_TICKETS);

        $board = $this->projection->payloadFor($contentSet, GameContentService::GAME_TICKETS, $locale);

        $playRecord = null;

        if (($board['tickets'] ?? []) !== []) {
            $playRecord = $this->playRecordBoot($request, $contentSet, GameContentService::GAME_TICKETS);
            $this->analytics->recordUserEvent(
                DailyAnalyticsService::EVENT_GAMEPLAY_START,
                $request->user(),
                GameContentService::GAME_TICKETS,
            );
        }

        return view('pages.games.tickets-play', [
            'seo' => $this->setSeo($contentSet),
            'projectionNote' => $this->projection->partialCoverage($contentSet, GameContentService::GAME_TICKETS),
            'playRecord' => $playRecord,
            'title' => __('tickets.play_title', ['title' => $contentSet->title]),
            'contentSet' => $contentSet,
            'board' => $board,
            // A play screen submits no form, so the shared fullscreen layout must
            // not pull in the third-party reCAPTCHA script here.
            'loadRecaptcha' => false,
        ]);
    }

    public function playTrueFalse(Request $request, string $locale, ContentSet $contentSet): View
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_TRUE_FALSE);

        $native = $this->projection->isNative($contentSet, GameContentService::GAME_TRUE_FALSE);

        if (! $native) {
            $this->projection->beginStatementPass($contentSet, $request->session());
        }

        $questions = $this->projection->payloadFor($contentSet, GameContentService::GAME_TRUE_FALSE, $locale, $request->session());

        // Loading the game starts a fresh pass, so every statement is gradable
        // again even if a previous pass was abandoned part-way.
        $this->games->resetTrueFalsePass($contentSet, $request->session());

        $playRecord = null;

        if ($questions !== []) {
            $playRecord = $this->playRecordBoot($request, $contentSet, GameContentService::GAME_TRUE_FALSE);
            $this->analytics->recordUserEvent(
                DailyAnalyticsService::EVENT_GAMEPLAY_START,
                $request->user(),
                GameContentService::GAME_TRUE_FALSE,
            );
        }

        return view('pages.games.true-false', [
            'seo' => $this->setSeo($contentSet),
            'projectionNote' => $this->projection->partialCoverage($contentSet, GameContentService::GAME_TRUE_FALSE),
            'playRecord' => $playRecord,
            'title' => __('true_false.play_title', ['title' => $contentSet->title]),
            'contentSet' => $contentSet,
            'questions' => $questions,
            'statementDay' => $native ? null : $this->projection->statementDay($contentSet, $request->session()),
            'checkUrl' => route('games.true-false.check', [
                'locale' => $locale,
                'contentSet' => $contentSet,
            ]),
            'restartUrl' => route('games.true-false.restart', [
                'locale' => $locale,
                'contentSet' => $contentSet,
            ]),
        ]);
    }

    /**
     * Replaying without a page load has to start a fresh pass, otherwise the
     * one-attempt-per-statement guard freezes the board on the first statement
     * the player already answered. A reload does the same thing today, so this
     * grants nothing new.
     */
    public function restartTrueFalsePass(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_TRUE_FALSE);

        $this->games->resetTrueFalsePass($contentSet, $request->session());

        return response()
            ->json(['data' => ['restarted' => true]])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function checkTrueFalseAnswer(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_TRUE_FALSE);

        $native = $this->projection->isNative($contentSet, GameContentService::GAME_TRUE_FALSE);
        $statementDay = $native ? null : $this->submittedStatementDay($request);

        if ($statementDay !== null && ! $this->projection->acceptsStatementDay($statementDay)) {
            return $this->closedStatementDay('true_false.play.check_stale');
        }

        $validated = $request->validate([
            'question_id' => ['required', 'integer'],
            'answer' => ['required', 'boolean'],
        ]);

        $correct = $this->games->gradeTrueFalseAttempt(
            $contentSet,
            $request->session(),
            (int) $validated['question_id'],
            (bool) $validated['answer'],
            $native
                ? null
                : $this->projection->projectedTrueFalseKey($contentSet, $request->session(), $statementDay),
        );

        // Already graded in this pass. Answering again would turn the endpoint
        // into an answer oracle, so the verdict is withheld rather than repeated.
        abort_if($correct === null, 409);

        return response()
            ->json(['data' => ['correct' => $correct]])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function playOddOneOut(Request $request, string $locale, ContentSet $contentSet): View
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_ODD_ONE_OUT);

        $keptIds = $this->games->openOddOneOutPassIds($contentSet, $request->session());
        $questions = $keptIds === null ? [] : $this->games->oddOneOutQuestions($contentSet, $locale, $keptIds);

        if ($keptIds === null || count($questions) !== count($keptIds)) {
            $questions = $this->games->oddOneOutQuestions($contentSet, $locale);
            $this->games->resetOddOneOutPass($contentSet, $request->session(), array_column($questions, 'id'));
        }

        $playRecord = null;

        if ($questions !== []) {
            $playRecord = $this->playRecordBoot($request, $contentSet, GameContentService::GAME_ODD_ONE_OUT);
            $this->analytics->recordUserEvent(
                DailyAnalyticsService::EVENT_GAMEPLAY_START,
                $request->user(),
                GameContentService::GAME_ODD_ONE_OUT,
            );
        }

        return view('pages.games.odd-one-out', [
            'seo' => $this->setSeo($contentSet),
            'playRecord' => $playRecord,
            'title' => __('odd_one_out.play_title', ['title' => $contentSet->title]),
            'contentSet' => $contentSet,
            'questions' => $questions,
            'checkUrl' => route('games.odd-one-out.check', [
                'locale' => $locale,
                'contentSet' => $contentSet,
            ]),
            'resultUrl' => route('games.odd-one-out.result', [
                'locale' => $locale,
                'contentSet' => $contentSet,
            ]),
            'rankable' => $this->games->oddOneOutBoard($contentSet) !== null,
        ]);
    }

    public function submitOddOneOutResult(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_ODD_ONE_OUT);

        $validated = $request->validate([
            'username' => ['nullable', 'string', 'max:255'],
        ]);

        $settled = $this->games->settleOddOneOutResult(
            $contentSet,
            $request->session(),
            fn (array $board, int $score, int $duration): array => $this->leaderboard->recordServerScoredResult(
                $board['slug'],
                $request->user(),
                (string) ($validated['username'] ?? ''),
                $board['level'],
                $score,
                $duration,
                $request->session(),
            ),
        );

        $data = ['ranked' => $settled['ranked'], 'duration' => $settled['duration']];

        if ($settled['result'] !== null) {
            $data['updated'] = (bool) $settled['result']['updated'];
            $data['rankings'] = $settled['result']['rankings'];
            $data['personal_best'] = $settled['result']['personal_best'];
        } else {
            $data['reason'] = $settled['reason'];
        }

        return response()
            ->json(['data' => $data])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function checkOddOneOutAnswer(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_ODD_ONE_OUT);

        $validated = $request->validate([
            'question_id' => ['required', 'integer'],
            'option_id' => ['required', 'integer'],
        ]);

        $result = $this->games->gradeOddOneOutAttempt(
            $contentSet,
            $request->session(),
            (int) $validated['question_id'],
            (int) $validated['option_id'],
        );

        abort_if($result === null, 409);

        $data = ['correct' => $result['correct'], 'correct_option_id' => $result['correct_option_id']];

        if (array_key_exists('duration', $result)) {
            $data['duration'] = $result['duration'];
        }

        return response()
            ->json(['data' => $data])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function updateVisibility(Request $request, string $locale, ContentSet $contentSet): JsonResponse|RedirectResponse
    {
        $user = $request->user();

        abort_unless($this->games->canManage($user, $contentSet), 403);

        abort_unless($contentSet->type === GameContentService::SET_TYPE, 404);

        $validated = $request->validate([
            'visibility' => ['required', 'string', Rule::in([
                GameContentService::VISIBILITY_PRIVATE,
                GameContentService::VISIBILITY_PUBLIC,
            ])],
        ]);
        $previousVisibility = (string) $contentSet->visibility;

        // A set may only go public once it has enough questions; otherwise the
        // toggle keeps it private and the response explains why.
        $gameKey = $this->games->normalizeGameKey((string) data_get($contentSet->config, 'game_key'));
        $enforcedVisibility = $this->games->visibilityForItemCount($validated['visibility'], (int) $contentSet->items_count, $gameKey);
        $wasDowngraded = $validated['visibility'] === GameContentService::VISIBILITY_PUBLIC
            && $enforcedVisibility !== GameContentService::VISIBILITY_PUBLIC;

        $contentSet->forceFill([
            'visibility' => $enforcedVisibility,
        ])->save();

        $this->hubCache->invalidateForMutation(
            $gameKey,
            (int) $contentSet->owner_id,
            (string) $contentSet->visibility,
            (int) $contentSet->owner_id,
            $previousVisibility,
        );
        $this->games->invalidateOnlineGameCaches(
            (int) $contentSet->owner_id,
            (int) $contentSet->getKey(),
        );

        $message = $wasDowngraded
            ? __('games.public_requires_min', ['min' => $this->games->publicMinItems($gameKey)])
            : __('games.messages.visibility_updated');

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $message,
                'data' => [
                    'visibility' => (string) $contentSet->visibility,
                ],
            ], $wasDowngraded ? 422 : 200);
        }

        return back()->with('status', $message);
    }

    public function updateJeopardyCategory(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $user = $request->user();

        abort_unless($user && $this->freeze->canEdit($user, $contentSet), 403);
        abort_unless($this->games->supportsGame($contentSet, GameContentService::GAME_JEOPARDY), 404);

        $validated = $request->validate([
            'old_name' => ['required', 'string', 'max:120'],
            'new_name' => ['required', 'string', 'max:120'],
        ]);

        $categories = $this->games->renameJeopardyCategory(
            $user,
            $contentSet,
            (string) $validated['old_name'],
            (string) $validated['new_name'],
        );

        return response()->json([
            'message' => __('games.messages.updated'),
            'data' => [
                'categories' => $categories,
            ],
        ]);
    }

    public function playTugOfWar(Request $request, string $locale, ContentSet $contentSet): View
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_TUG_OF_WAR);

        return view('pages.games.tug-of-war', [
            'seo' => $this->setSeo($contentSet),
            'projectionNote' => $this->projection->partialCoverage($contentSet, GameContentService::GAME_TUG_OF_WAR),
            'title' => __('games.tug_of_war_title', ['title' => $contentSet->title]),
            'contentSet' => $contentSet,
            'questionsUrl' => route('games.tug-of-war.questions', [
                'locale' => $locale,
                'contentSet' => $contentSet,
            ]),
            'audioConfig' => $this->audioConfig(),
            'tugI18n' => $this->tugOfWarI18n(),
            'groundI18n' => $this->tugOfWarGroundI18n(),
            'createOfferUrl' => $this->tugOfWarCreateOfferUrl($request->user()),
            'gameConfig' => [
                'mode' => 'quiz',
                'guestGate' => $this->quota->pageState($request->user(), $request),
                'playToken' => $this->tugRounds->playTokenForContentSet($contentSet, $request->session()),
                'playTokenUrl' => route('games.tug-of-war.play-token', [
                    'locale' => $locale,
                    'contentSet' => $contentSet,
                ]),
                'startRoundUrl' => route('games.tug-of-war.rounds.start', [
                    'locale' => $locale,
                    'contentSet' => $contentSet,
                ]),
                'submitResultUrl' => route('games.tug-of-war.rounds.complete', [
                    'locale' => $locale,
                    'contentSet' => $contentSet,
                ]),
                'roundTtlSeconds' => TugOfWarRoundService::ROUND_TTL_SECONDS,
                'resultViewer' => $this->tugRounds->resultViewer($request->user()),
                'previousResultViewers' => $this->tugRounds->previousResultViewers($request->user()),
                'securityEnabled' => (bool) config('edugames.security.frontend_enabled', false),
            ],
        ]);
    }

    public function playBaraban(Request $request, string $locale, ContentSet $contentSet): View
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_BARABAN);
        $signedIn = $request->user() !== null;
        $bundle = $this->projection->payloadFor($contentSet, GameContentService::GAME_BARABAN, $locale);
        $questions = $bundle['questions'] ?? [];

        return view('pages.games.baraban', [
            'readable' => [
                'count' => count($questions),
                'prompts' => collect($questions)
                    ->map(fn (array $question): string => trim((string) ($question['prompt'] ?? '')))
                    ->filter(fn (string $prompt): bool => $prompt !== '')
                    ->take(5)
                    ->values()
                    ->all(),
            ],
            'seo' => $this->setSeo($contentSet),
            'projectionNote' => $this->projection->partialCoverage($contentSet, GameContentService::GAME_BARABAN),
            'title' => __('baraban.title', ['title' => $contentSet->title]),
            'contentSet' => $contentSet,
            'questionsUrl' => route('games.baraban.questions', [
                'locale' => $locale,
                'contentSet' => $contentSet,
            ]).'?v='.urlencode((string) $contentSet->updated_at?->timestamp),
            'rostersIndexUrl' => $signedIn ? route('games.baraban.rosters.index', ['locale' => $locale]) : null,
            'rostersStoreUrl' => $signedIn ? route('games.baraban.rosters.store', ['locale' => $locale]) : null,
            'playRecord' => ($bundle['questions'] ?? []) !== []
                ? $this->playRecordBoot($request, $contentSet, GameContentService::GAME_BARABAN)
                : null,
        ]);
    }

    public function playMatchPairs(Request $request, string $locale, ContentSet $contentSet): View
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_MATCH_PAIRS);

        $cards = $this->projection->payloadFor($contentSet, GameContentService::GAME_MATCH_PAIRS, $locale);

        $playRecord = null;

        if ($cards !== []) {
            $playRecord = $this->playRecordBoot($request, $contentSet, GameContentService::GAME_MATCH_PAIRS);
            $this->analytics->recordUserEvent(
                DailyAnalyticsService::EVENT_GAMEPLAY_START,
                $request->user(),
                GameContentService::GAME_MATCH_PAIRS,
            );
        }

        return view('pages.games.match-pairs', [
            'seo' => $this->setSeo($contentSet),
            'projectionNote' => $this->projection->partialCoverage($contentSet, GameContentService::GAME_MATCH_PAIRS),
            'playRecord' => $playRecord,
            'title' => __('games.match_pairs_title', ['title' => $contentSet->title]),
            'contentSet' => $contentSet,
            'cards' => $cards,
        ]);
    }

    public function playGrouping(Request $request, string $locale, ContentSet $contentSet): View
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_GROUPING);

        // The player is the one being graded, so the answer key stays server-side
        // and placements are scored through games.grouping.check.
        $grouping = $this->projection->groupingRound($contentSet, $locale, $request->session());

        $playRecord = null;

        if ($grouping['groups'] !== [] && $grouping['elements'] !== []) {
            $playRecord = $this->playRecordBoot($request, $contentSet, GameContentService::GAME_GROUPING);
            $this->analytics->recordUserEvent(
                DailyAnalyticsService::EVENT_GAMEPLAY_START,
                $request->user(),
                GameContentService::GAME_GROUPING,
            );
        }

        return view('pages.games.grouping-play', [
            'seo' => $this->setSeo($contentSet),
            'projectionNote' => $this->projection->partialCoverage($contentSet, GameContentService::GAME_GROUPING),
            'playRecord' => $playRecord,
            'title' => __('grouping.play_title', ['title' => $contentSet->title]),
            'contentSet' => $contentSet,
            'grouping' => $grouping,
            'statementDay' => $grouping['statement_day'],
            'checkUrl' => route('games.grouping.check', [
                'locale' => app()->getLocale(),
                'contentSet' => $contentSet,
            ]),
            'loadRecaptcha' => false,
        ]);
    }

    public function storePlay(Request $request, ContentSet $contentSet): JsonResponse
    {
        $validated = $request->validate([
            'game' => ['required', 'string', Rule::in(self::PAGE_COUNTED_GAMES)],
            'play_token' => ['required', 'string', 'size:40'],
        ]);

        $this->authorizePlay($request, $contentSet, (string) $validated['game']);

        // The token is read before the quota and spent after it: a forged token must not
        // cost a guest a play, and a refused play must not spend the token. The unit
        // itself is spent only once the play is recorded, which can still fail.
        if (! $this->stats->hasOutstandingPlayToken($contentSet, (string) $validated['game'], (string) $validated['play_token'], $request->session())) {
            return ApiResponse::error('invalid_play_token', 'auth.messages.request_rejected', 403);
        }

        $gate = $this->quota->enforce($request->user(), $request, GuestRoundQuota::SHAPE_API, spend: false);

        if (! $this->stats->recordTokenedPlay($contentSet, (string) $validated['game'], (string) $validated['play_token'], $request->session())) {
            return ApiResponse::error('invalid_play_token', 'auth.messages.request_rejected', 403);
        }

        $this->quota->spend($request->user(), $request);

        if ($validated['game'] === GameContentService::GAME_BARABAN && $request->user() !== null) {
            $this->analytics->recordUserEvent(
                DailyAnalyticsService::EVENT_GAMEPLAY_START,
                $request->user(),
                GameContentService::GAME_BARABAN,
            );
        }

        return response()->json(['data' => array_filter([
            'counted' => true,
            'guest_gate' => $gate,
        ], static fn (mixed $value): bool => $value !== null)]);
    }

    public function playCountToken(Request $request, ContentSet $contentSet): JsonResponse
    {
        $validated = $request->validate([
            'game' => ['required', 'string', Rule::in(self::PAGE_COUNTED_GAMES)],
        ]);

        $this->authorizePlay($request, $contentSet, (string) $validated['game']);

        if (RecordVisitorAnalytics::isBotAgent($request->userAgent())) {
            return ApiResponse::error('invalid_play_token', 'auth.messages.request_rejected', 403);
        }

        return response()->json(['data' => [
            'play_token' => $this->stats->issuePlayToken($contentSet, (string) $validated['game'], $request->session()),
            'csrf_token' => $request->session()->token(),
        ]]);
    }

    public function checkGroupingPlacement(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_GROUPING);

        try {
            $response = $this->gradeGrouping($request, $contentSet);
        } catch (ValidationException $exception) {
            throw_unless($request->expectsJson(), $exception);

            $response = ApiResponse::validation($exception);
        }

        return $response->header('Cache-Control', 'private, no-store, max-age=0');
    }

    private function gradeGrouping(Request $request, ContentSet $contentSet): JsonResponse
    {
        $native = $this->projection->isNative($contentSet, GameContentService::GAME_GROUPING);
        $statementDay = $native ? null : $this->submittedStatementDay($request);

        if ($statementDay !== null && ! $this->projection->acceptsStatementDay($statementDay)) {
            return $this->closedStatementDay('grouping.play_ui.check_stale');
        }

        $state = $this->projection->groupingState($contentSet, $request->session(), $statementDay);
        $partial = $request->exists('scope');
        $pinned = $partial || $request->exists('play_revision');

        if ($pinned && ! $state->hasRevision($request->validate(['play_revision' => ['required', 'string']])['play_revision'])) {
            return ApiResponse::error('set_changed', 'grouping.round.set_changed', 409);
        }

        if ($partial) {
            $request->validate(['scope' => ['required', 'string', Rule::in(['partial'])]]);
        }

        if ($partial || $request->exists('placements')) {
            $request->validate([
                'placements' => ['required', 'array', 'min:1', 'max:'.(int) config('games.grouping.max_elements', 100)],
            ]);
            $placements = $request->validate([
                'placements.*.element_id' => ['required', 'integer', 'distinct:strict'],
                'placements.*.group_key' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            ])['placements'];
            $cardIds = array_values(array_map(static fn (array $placement): int => (int) $placement['element_id'], $placements));
            $knownGroups = collect($placements)->every(static fn (array $placement): bool => $state->hasGroup($placement['group_key']));

            if (! ($partial ? $state->isPartOfDeck($cardIds) : $state->isWholeDeck($cardIds)) || (($native || $pinned) && ! $knownGroups)) {
                throw ValidationException::withMessages([
                    'placements' => $partial
                        ? __('validation.exists', ['attribute' => 'placements'])
                        : __('grouping.validation.complete_submission'),
                ]);
            }

            $result = $state->grade($placements);

            return response()->json(['data' => $partial ? $result : [...$result, 'all_correct' => $result['incorrect_count'] === 0]]);
        }

        $validated = $request->validate([
            'element_id' => ['required', 'integer'],
            'group_key' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);
        $cardId = (int) $validated['element_id'];

        if ($pinned) {
            $unknown = array_filter([
                'element_id' => $state->hasCard($cardId) ? null : __('validation.exists', ['attribute' => 'element_id']),
                'group_key' => $state->hasGroup($validated['group_key']) ? null : __('grouping.validation.group_invalid'),
            ]);

            if ($unknown !== []) {
                throw ValidationException::withMessages($unknown);
            }
        }

        return response()->json(['data' => ['correct' => $state->isRight($cardId, $validated['group_key'])]]);
    }

    public function playTugOfWarDemo(Request $request, string $locale, string $slug, MathsContent $maths): View|RedirectResponse
    {
        $demo = $this->games->tugOfWarDemo($slug, $locale);
        abort_unless($demo !== null, 404);

        // An alias serves the same demo, so leaving it at 200 would publish two
        // indexable URLs per subject; the canonical slug is the only one indexed.
        if ($slug !== $demo['slug']) {
            $query = (string) $request->getQueryString();

            return redirect()->to(
                Localization::path('/games/tug-of-war/'.$demo['slug'], $locale).($query !== '' ? '?'.$query : ''),
                301,
            );
        }

        $isMathMode = ($demo['mode'] ?? 'quiz') === 'math';

        // Without this the twelve subject demos are one template with the subject
        // name swapped, and Google clusters them into a single canonical. The
        // questions are the only text that actually differs, so they are rendered
        // rather than left to the fetch that populates the board.
        $demoQuestions = $isMathMode ? [] : $this->games->tugOfWarDemoSampleQuestions($demo['slug'], $locale);
        $mathSamples = $isMathMode ? require resource_path('data/tug-of-war-demo/tug-math-samples.php') : [];
        $mathsLessons = $isMathMode && $locale === 'uz'
            ? array_map(fn (array $lesson): array => [
                'url' => route('maths.topic', ['locale' => $locale, 'slug' => $lesson['slug']]),
                'heading' => (string) $lesson['heading'],
            ], $maths->published())
            : [];

        $questionLanguageName = (string) config('localization.enabled.'.strtolower((string) $demo['language']).'.native', (string) $demo['language']);

        return view('pages.games.tug-of-war', [
            'seo' => [
                'description' => (string) $demo['description'],
                'json_ld' => $this->demoStructuredData($demo, $request->url(), $locale),
            ],
            'title' => __('games.tug_of_war_title', ['title' => $demo['title']]),
            'demoAbout' => [
                'title' => (string) $demo['title'],
                'description' => (string) $demo['description'],
                'language' => (string) $demo['language'],
                'languageName' => $questionLanguageName,
                'questions' => $demoQuestions,
                'mathSamples' => $mathSamples,
            ],
            'mathsLessons' => $mathsLessons,
            'contentSet' => new Fluent([
                'title' => $demo['title'],
                'description' => $demo['description'],
                'visibility' => GameContentService::VISIBILITY_PUBLIC,
            ]),
            'questionsUrl' => $isMathMode
                ? null
                : route('games.tug-of-war.demo.questions', [
                    'locale' => $locale,
                    'slug' => $demo['slug'],
                ]),
            'audioConfig' => $this->audioConfig(),
            'tugI18n' => $this->tugOfWarI18n(),
            'groundI18n' => $this->tugOfWarGroundI18n(),
            'createOfferUrl' => $this->tugOfWarCreateOfferUrl($request->user()),
            'demoAboutI18n' => $this->tugOfWarDemoAboutI18n($demo['slug'], count($isMathMode ? $mathSamples : $demoQuestions), $questionLanguageName),
            'gameConfig' => [
                'mode' => $isMathMode ? 'math' : 'quiz',
                'guestGate' => $this->quota->pageState($request->user(), $request),
                'demoSlug' => $demo['slug'],
                'freshQuestionsEachRound' => ! $isMathMode,
                ...($isMathMode ? [] : ['questionLang' => strtolower((string) $demo['language'])]),
                'playToken' => $this->tugRounds->playTokenForDemo((string) $demo['slug'], $request->session()),
                'playTokenUrl' => route('games.tug-of-war.demo.play-token', [
                    'locale' => $locale,
                    'slug' => $demo['slug'],
                ]),
                'startRoundUrl' => route('games.tug-of-war.demo.rounds.start', [
                    'locale' => $locale,
                    'slug' => $demo['slug'],
                ]),
                'submitResultUrl' => route('games.tug-of-war.demo.rounds.complete', [
                    'locale' => $locale,
                    'slug' => $demo['slug'],
                ]),
                'roundTtlSeconds' => TugOfWarRoundService::ROUND_TTL_SECONDS,
                'resultViewer' => $this->tugRounds->resultViewer($request->user()),
                'previousResultViewers' => $this->tugRounds->previousResultViewers($request->user()),
                'securityEnabled' => (bool) config('edugames.security.frontend_enabled', false),
            ],
        ]);
    }

    public function tugOfWarQuestions(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_TUG_OF_WAR);
        // No play is recorded here. Unlike the other games, tug-of-war owns a
        // round lifecycle: TugOfWarRoundService records GAMEPLAY_START on
        // startContentSetRound() and the play itself on
        // completeContentSetRound(). Recording on the questions fetch as well
        // would double-count every session.
        $questions = $this->projection->payloadFor($contentSet, GameContentService::GAME_TUG_OF_WAR, $locale);

        return response()
            ->json($questions)
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function tugOfWarPlayToken(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_TUG_OF_WAR);

        return response()
            ->json([
                'ok' => true,
                'play_token' => $this->tugRounds->playTokenForContentSet($contentSet, $request->session()),
                'csrf_token' => $request->session()->token(),
            ])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function startTugOfWarRound(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_TUG_OF_WAR);

        $validated = $request->validate([
            'play_token' => ['required', 'string', 'min:16', 'max:128'],
        ]);

        return response()
            ->json($this->tugRounds->startContentSetRound(
                $contentSet,
                GameContentService::GAME_TUG_OF_WAR,
                $request->user(),
                $request->session(),
                (string) $validated['play_token'],
                (string) ($request->userAgent() ?: ''),
            ))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function completeTugOfWarRound(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_TUG_OF_WAR);

        $validated = $request->validate([
            'play_token' => ['required', 'string', 'min:16', 'max:128'],
            'round_token' => ['required', 'string', 'min:16', 'max:128'],
            'winner' => ['required', 'string', Rule::in(['left', 'right'])],
            'reason' => ['required', 'string', Rule::in(['rope', 'score', 'time'])],
            'elapsed_ms' => ['nullable', 'integer', 'min:0', 'max:7200000'],
            'left_score' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'right_score' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'mode' => ['nullable', 'string', 'max:32'],
        ]);

        return response()
            ->json($this->tugRounds->completeContentSetRound(
                $contentSet,
                GameContentService::GAME_TUG_OF_WAR,
                $request->user(),
                $request->session(),
                $validated,
                (string) ($request->userAgent() ?: ''),
            ))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function barabanQuestions(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        $this->authorizePlay($request, $contentSet, GameContentService::GAME_BARABAN);

        $bundle = $this->projection->payloadFor($contentSet, GameContentService::GAME_BARABAN, $locale);

        return response()
            ->json([
                'success' => true,
                'answer_salt' => $bundle['answer_salt'],
                'questions' => $bundle['questions'],
                'total' => count($bundle['questions']),
                'title' => (string) $contentSet->title,
            ])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function barabanAnswer(Request $request, BarabanAnswerGrader $grader): JsonResponse
    {
        $validated = $request->validate([
            'grade_token' => ['required', 'string', 'size:40'],
            'option_id' => ['required', 'string', 'max:64'],
        ]);

        $result = $grader->grade($validated['grade_token'], $validated['option_id']);

        if ($result === null) {
            return response()
                ->json(['success' => false, 'error' => __('games.errors.answer_expired')], 409)
                ->header('Cache-Control', 'private, no-store, max-age=0');
        }

        return response()
            ->json([
                'success' => true,
                'correct' => $result['correct'],
                'correct_option_ids' => $result['correctOptionIds'],
            ])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function tugOfWarDemoQuestions(Request $request, string $locale, string $slug): JsonResponse
    {
        $demo = $this->games->tugOfWarDemo($slug, $locale);
        abort_unless($demo !== null, 404);
        $questions = $this->games->tugOfWarDemoRoundQuestions($demo['slug'], $locale);

        return response()
            ->json($questions)
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function tugOfWarDemoPlayToken(Request $request, string $locale, string $slug): JsonResponse
    {
        $demo = $this->games->tugOfWarDemo($slug, $locale);
        abort_unless($demo !== null, 404);

        return response()
            ->json([
                'ok' => true,
                'play_token' => $this->tugRounds->playTokenForDemo((string) $demo['slug'], $request->session()),
                'csrf_token' => $request->session()->token(),
            ])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function startTugOfWarDemoRound(Request $request, string $locale, string $slug): JsonResponse
    {
        $demo = $this->games->tugOfWarDemo($slug, $locale);
        abort_unless($demo !== null, 404);

        $validated = $request->validate([
            'play_token' => ['required', 'string', 'min:16', 'max:128'],
        ]);

        return response()
            ->json($this->tugRounds->startDemoRound(
                (string) $demo['slug'],
                GameContentService::GAME_TUG_OF_WAR,
                $request->user(),
                $request->session(),
                (string) $validated['play_token'],
                (string) ($request->userAgent() ?: ''),
            ))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function completeTugOfWarDemoRound(Request $request, string $locale, string $slug): JsonResponse
    {
        $demo = $this->games->tugOfWarDemo($slug, $locale);
        abort_unless($demo !== null, 404);

        $validated = $request->validate([
            'play_token' => ['required', 'string', 'min:16', 'max:128'],
            'round_token' => ['required', 'string', 'min:16', 'max:128'],
            'winner' => ['required', 'string', Rule::in(['left', 'right'])],
            'reason' => ['required', 'string', Rule::in(['rope', 'score', 'time'])],
            'elapsed_ms' => ['nullable', 'integer', 'min:0', 'max:7200000'],
            'left_score' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'right_score' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'mode' => ['nullable', 'string', 'max:32'],
        ]);

        return response()
            ->json($this->tugRounds->completeDemoRound(
                (string) $demo['slug'],
                GameContentService::GAME_TUG_OF_WAR,
                $request->user(),
                $request->session(),
                $validated,
                (string) ($request->userAgent() ?: ''),
            ))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    // ── private helpers ───────────────────────────────────────────────────────

    /**
     * The games this set can be played as, ready for the switch panel. The
     * native game is always first and is never presented as a switch target.
     *
     * @return list<array{game_key: string, native: bool, label: string, image: string, url: string}>
     */
    /**
     * @return array{url:string,game:string,token:string,csrf:string}
     */
    private function playRecordBoot(Request $request, ContentSet $contentSet, string $gameKey): array
    {
        return [
            'url' => route('api.games.plays.store', ['contentSet' => $contentSet]),
            'token_url' => route('api.games.plays.token', ['contentSet' => $contentSet, 'game' => $gameKey]),
            'game' => $gameKey,
            'token' => $this->stats->issuePlayToken($contentSet, $gameKey, $request->session()),
            'csrf' => csrf_token(),
            // The board starts before any round-start answer lands on this rail, so the
            // refusal has to be on screen before Play is pressed.
            'guest_gate' => $this->quota->pageState($request->user(), $request),
        ];
    }

    private function switchTargets(Request $request, string $locale, ContentSet $contentSet): array
    {
        return array_map(function (array $entry) use ($locale, $contentSet): array {
            $meta = (array) config('games.supported_games.'.$entry['game_key'], []);

            return [
                'game_key' => $entry['game_key'],
                'native' => $entry['native'],
                'label' => __((string) ($meta['label'] ?? $entry['game_key'])),
                'image' => asset((string) ($meta['image'] ?? '')),
                'url' => route($this->playRouteName($entry['game_key']), [
                    'locale' => $locale,
                    'contentSet' => $contentSet,
                ]),
            ];
        }, $this->projection->playableGames($contentSet, $request->user()));
    }

    private function tugOfWarCreateOfferUrl(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        try {
            if (! $this->gameSets->creationGate($user, GameContentService::GAME_TUG_OF_WAR, false)->allowed) {
                return null;
            }
        } catch (Throwable $failure) {
            Log::error('tug_offer.lookup_failed', SafeExternalFailure::context($failure));

            return null;
        }

        return Localization::path('/games/create?game='.GameContentService::GAME_TUG_OF_WAR);
    }

    /**
     * Every enabled locale's tug-of-war UI dictionary. The board switches
     * language without a reload, so the browser needs all of them.
     *
     * @return array<string, array<string, mixed>>
     */
    private function tugOfWarI18n(): array
    {
        $dictionaries = [];

        foreach (Localization::enabledLocales() as $locale) {
            $dictionaries[$locale] = (array) trans('tug_of_war', [], $locale);
        }

        return $dictionaries;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function tugOfWarGroundI18n(): array
    {
        $locales = Localization::enabledLocales();

        return array_combine($locales, array_map(GameBackground::words(...), $locales));
    }

    /**
     * The demo explainer is page data, not dictionary text: merging it into the
     * `tug_of_war` payload would make one locale's key set differ from the rest.
     *
     * @return array<string, array<string, mixed>>
     */
    private function tugOfWarDemoAboutI18n(string $slug, int $questionCount, string $languageName): array
    {
        $dictionaries = [];

        foreach (Localization::enabledLocales() as $locale) {
            $demo = $this->games->tugOfWarDemo($slug, $locale);

            if ($demo === null) {
                continue;
            }

            $dictionaries[$locale] = [
                'demoAboutTitle' => (string) trans('games.demo_about.title', ['subject' => $demo['title']], $locale),
                'demoAboutLead' => (string) $demo['description'],
                'demoAboutMeta' => (string) trans('games.demo_about.meta', [
                    'count' => $questionCount,
                    'language' => $languageName,
                ], $locale),
                'demoAboutSamples' => (string) trans('games.demo_about.samples', [], $locale),
            ];

            if (($demo['mode'] ?? 'quiz') === 'math') {
                $dictionaries[$locale]['demoAboutHowTitle'] = (string) trans('games.demo_about.how_title', [], $locale);
                $dictionaries[$locale]['demoAboutHow'] = (string) trans('games.demo_about.how', [], $locale);
                $dictionaries[$locale]['demoAboutGuest'] = (string) trans('games.demo_about.guest', [], $locale);
                $dictionaries[$locale]['demoAboutLessonsTitle'] = (string) trans('maths.lessons', [], $locale);
            } else {
                $dictionaries[$locale]['page'] = $this->tugOfWarDemoPageI18n((string) $demo['title'], $locale);
            }
        }

        return $dictionaries;
    }

    /**
     * @return array<string, mixed>
     */
    private function tugOfWarDemoPageI18n(string $title, string $locale): array
    {
        $audio = [];

        foreach ($this->audioConfig()['audios'] as $track) {
            $audio[$track['id']] = [
                'label' => (string) trans('games.audio.'.$track['id'], [], $locale),
                'description' => (string) trans('games.audio.'.$track['id'].'_description', [], $locale),
            ];
        }

        return [
            'title' => trans('games.tug_of_war_title', ['title' => $title], $locale).' - EduGames.uz',
            'heading' => $title,
            'imageUnavailable' => (string) trans('uploads.image_unavailable', [], $locale),
            'audio' => $audio,
            'guestGate' => [
                'copy' => GuestGateCopy::for($locale),
                'actions' => GuestGateCopy::actions($locale),
                'urls' => [
                    'google' => route('games.guest-gate.google', ['locale' => $locale]),
                    'register' => route('games.guest-gate.register', ['locale' => $locale]),
                    'login' => route('games.guest-gate.login', ['locale' => $locale]),
                ],
            ],
        ];
    }

    private function audioConfig(): array
    {
        return [
            'storageKey' => 'edugames:tug-of-war:settings',
            'selectedField' => 'selectedAudioId',
            'defaultAudioId' => 'default',
            'audioElementId' => 'backgroundMusic',
            'audios' => [
                [
                    'id' => 'default',
                    'src' => MediaAsset::url('tug-of-war/audio.mp3'),
                    'label' => __('games.audio.default'),
                    'description' => __('games.audio.default_description'),
                    'file' => MediaAsset::file('tug-of-war/audio.mp3'),
                    'accent' => '#2563eb',
                ],
                [
                    'id' => 'energy',
                    'src' => MediaAsset::url('tug-of-war/audio-1.mp3'),
                    'label' => __('games.audio.energy'),
                    'description' => __('games.audio.energy_description'),
                    'file' => MediaAsset::file('tug-of-war/audio-1.mp3'),
                    'accent' => '#16a34a',
                ],
            ],
        ];
    }

    private function submittedStatementDay(Request $request): ?string
    {
        return $request->validate([
            'statement_day' => ['nullable', 'string', 'date_format:Y-m-d'],
        ])['statement_day'] ?? null;
    }

    private function closedStatementDay(string $messageKey): JsonResponse
    {
        return ApiResponse::error(
            'statement_day_closed',
            $messageKey,
            409,
            headers: ['Cache-Control' => 'private, no-store, max-age=0'],
        );
    }
}
