<?php

namespace App\Http\Controllers;

use App\Exceptions\GameBuilderDraftContendedException;
use App\Exceptions\MaterialLimitException;
use App\Http\Controllers\Concerns\GameControllerHelpers;
use App\Http\Controllers\Concerns\RespondsToGameSetQuota;
use App\Http\Requests\Games\StoreGameContentSetRequest;
use App\Http\Requests\Games\UpdateGameContentSetRequest;
use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Audit\UserAuditLogService;
use App\Services\Games\ContentFreeze;
use App\Services\Games\GameBuilderDraftService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use App\Support\GameCatalogRoutes;
use App\Support\GroupPicture;
use App\Support\Localization;
use App\Support\MediaIdentifier;
use App\Support\QueryParam;
use App\Support\StructuredData;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\View;
use Throwable;

class GameContentController extends Controller
{
    use GameControllerHelpers;
    use RespondsToGameSetQuota;

    private const SAVED_VERSION = 'saved';

    public function __construct(
        private readonly GameContentService $games,
        private readonly GameBuilderDraftService $drafts,
        private readonly GameSetQuota $gameSets,
        private readonly ContentFreeze $freeze,
        private readonly UserAuditLogService $audit,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $games = $this->catalogGames($user);

        return view('pages.games.index', [
            'title' => __('games.page_title'),
            'games' => $games,
            'faqItems' => $this->hubFaqItems(),
            'seo' => [
                'json_ld' => [
                    $this->hubCollectionPage($games),
                    StructuredData::gamesHubBreadcrumbs(),
                ],
            ],
            'ownedGamesCount' => $user
                ? ContentSet::query()->where('owner_id', $user->getKey())->where('type', GameContentService::SET_TYPE)->count()
                    + OnlineQuizSubject::query()->where('user_id', $user->getKey())->count()
                : 0,
        ]);
    }

    public function create(Request $request): View
    {
        $requested = QueryParam::nullable($request, 'game') ?? old('game_key', GameContentService::GAME_TUG_OF_WAR);
        $gameKey = $this->games->normalizeGameKey(is_string($requested) ? $requested : null);
        $user = $request->user();
        $gate = $this->gameSets->creationGate($user, $gameKey);

        if ($this->showsCreationLimit($request, $gate)) {
            return $this->creationLimitView($user, $gate, $this->gameMeta($gameKey), (string) __('games.create_title'));
        }

        return $this->builderView($request, $gameKey)->with([
            'creationGate' => $gate,
            'creationLimit' => $this->creationLimitData($gate),
        ]);
    }

    private function builderView(Request $request, string $gameKey): View
    {
        $catalog = $this->educationCatalog();

        if ($gameKey === GameContentService::GAME_GROUPING) {
            return view('pages.games.grouping-create', [
                'title' => __('grouping.create_title'),
                'gradeOptions' => $catalog['grades'],
                'subjectOptions' => $catalog['subjects'],
                'languages' => config('localization.enabled', []),
                'imageUploadUrl' => route('games.question-image.upload', ['locale' => app()->getLocale()]),
                'coverUploadUrl' => route('games.cover-image.upload', ['locale' => app()->getLocale()]),
                'initialData' => $this->initialGroupingData($request, app()->getLocale()),
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'limits' => $this->groupingLimits($request->user()),
                'draftKey' => $this->draftKeyForGame($gameKey),
            ]);
        }

        if ($gameKey === GameContentService::GAME_MATCH_PAIRS) {
            return view('pages.games.match-pairs-create', [
                'title' => __('games.create_title'),
                'gradeOptions' => $catalog['grades'],
                'subjectOptions' => $catalog['subjects'],
                'languages' => config('localization.enabled', []),
                'imageUploadUrl' => route('games.question-image.upload', ['locale' => app()->getLocale()]),
                'coverUploadUrl' => route('games.cover-image.upload', ['locale' => app()->getLocale()]),
                'initialPairs' => $this->initialMatchPairsQuestions($request, app()->getLocale()),
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'draftKey' => $this->draftKeyForGame($gameKey),
                'limits' => [
                    'min' => (int) config('games.questions.min', 1),
                    'max' => $this->maxQuestions($request->user(), $gameKey),
                ],
            ]);
        }

        if ($gameKey === GameContentService::GAME_JEOPARDY) {
            return view('pages.games.jeopardy-create', [
                'title' => __('jeopardy.create_title'),
                'gradeOptions' => $catalog['grades'],
                'subjectOptions' => $catalog['subjects'],
                'languages' => config('localization.enabled', []),
                'imageUploadUrl' => route('games.question-image.upload', ['locale' => app()->getLocale()]),
                'coverUploadUrl' => route('games.cover-image.upload', ['locale' => app()->getLocale()]),
                'initialQuestions' => $this->initialJeopardyQuestions($request, app()->getLocale()),
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'jeopardyConfig' => $this->jeopardyConfig($request->user()),
                'draftKey' => $this->draftKeyForGame($gameKey),
            ]);
        }

        if ($gameKey === GameContentService::GAME_TICKETS) {
            return view('pages.games.tickets-create', [
                'title' => __('tickets.create_title'),
                'gradeOptions' => $catalog['grades'],
                'subjectOptions' => $catalog['subjects'],
                'languages' => config('localization.enabled', []),
                'initialQuestions' => $this->initialTicketsQuestions($request, app()->getLocale()),
                'imageUploadUrl' => route('games.question-image.upload', ['locale' => app()->getLocale()]),
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'ticketsConfig' => $this->ticketsConfig($request->user()),
                'draftKey' => $this->draftKeyForGame($gameKey),
            ]);
        }

        return view('pages.games.create', [
            'title' => __('games.create_title'),
            'gradeOptions' => $catalog['grades'],
            'subjectOptions' => $catalog['subjects'],
            'languages' => config('localization.enabled', []),
            'imageUploadUrl' => route('games.question-image.upload', ['locale' => app()->getLocale()]),
            'coverUploadUrl' => route('games.cover-image.upload', ['locale' => app()->getLocale()]),
            'initialQuestions' => $this->initialQuestions($request, app()->getLocale()),
            'imageReuseEnabled' => (bool) config('games.builder.image_reuse_enabled', false),
            'gameKey' => $gameKey,
            'gameMeta' => $this->gameMeta($gameKey),
            'draftKey' => $this->draftKeyForGame($gameKey),
            'limits' => [
                'min' => (int) config('games.questions.min', 1),
                'max' => $this->maxQuestions($request->user(), $gameKey),
            ],
        ]);
    }

    public function store(StoreGameContentSetRequest $request): RedirectResponse
    {
        $user = $request->user();

        // A metered allowance is consumed on creation and never refunded on
        // delete, so a deleted set cannot be swapped for a fresh one. The key is
        // the validated game_key, which is what separates the free buckets.
        $surface = (string) $request->validated('game_key');

        try {
            $created = $this->gameSets->serializedCreation($user, function () use ($request, $user, $surface): RedirectResponse|ContentSet {
                $gate = $this->gameSets->creationGate($user, $surface, false);

                if (! $gate->allowed) {
                    return $this->gameSetRefusalResponse($this->gameSets, $this->audit, $user, $gate, $request);
                }

                $metered = $gate->metered;

                if ($metered) {
                    try {
                        $this->gameSets->consume($user, $surface);
                    } catch (MaterialLimitException) {
                        return $this->gameSetConsumeRefusal($this->gameSets, $this->audit, $user, $surface, $request);
                    }
                }

                try {
                    return $this->games->create(
                        $user,
                        [
                            ...$request->validated(),
                            'cover_image' => $request->file('cover_image'),
                        ],
                        $request->file('questions', []),
                    );
                } catch (Throwable $exception) {
                    if ($metered) {
                        $this->gameSets->rollback($user, $surface);
                    }

                    throw $exception;
                }
            });
        } catch (LockTimeoutException) {
            return $this->gameSetBusyResponse($this->gameSets, $user, $surface);
        }

        if ($created instanceof RedirectResponse) {
            return $created;
        }

        $set = $created;

        $this->drafts->retire($request->user(), (string) data_get($set->config, 'game_key'));
        $this->audit->recordAction($user, 'game.content_set.created', $request, $this->contentSetAuditMetadata($set));

        return redirect()
            ->to(Localization::path('/games/'.$set->uuid))
            ->with('status', __('games.my_games.created_flash'))
            ->with('status_action', ['label' => __('navigation.my_games'), 'url' => route('games.mine', ['locale' => app()->getLocale()])])
            ->with('clear_draft', $this->draftKeyForGame((string) data_get($set->config, 'game_key')));
    }

    /**
     * Question ceiling advertised to a builder UI. It must mirror the
     * server-side rule in Store/UpdateGameContentSetRequest: every game caps one
     * set at games.questions.free_max on the free plan and at
     * games.questions.paid_max on every other plan, while an existing larger set
     * keeps its current size so it is never truncated.
     */
    private function maxQuestions(?User $user, string $gameKey, ?ContentSet $contentSet = null): int
    {
        $max = (int) config('games.questions.max', 100);

        if (! $user instanceof User) {
            return $max;
        }

        return min($max, $this->gameSets->questionCeiling(
            $user,
            $gameKey,
            $contentSet instanceof ContentSet ? (int) $contentSet->items_count : 0,
        ));
    }

    public function edit(Request $request, string $locale, ContentSet $contentSet): View
    {
        // The reason is only safe once ownership holds; a stranger reaching this route
        // is told nothing about whose plan lapsed.
        abort_unless($this->games->canManage($request->user(), $contentSet), 403);
        abort_if($this->freeze->frozen($request->user(), $contentSet), 403, __('games.frozen.reason'));

        $contentSet->loadMissing(['grade', 'subject', 'coverMedia', 'items.options.media', 'items.media']);
        $gameKey = $this->games->normalizeGameKey(data_get($contentSet->config, 'game_key'));
        $catalog = $this->educationCatalog();
        $editing = $this->editingState($request, $contentSet);

        if ($gameKey === GameContentService::GAME_GROUPING) {
            return view('pages.games.grouping-edit', [
                'title' => __('grouping.edit_title', ['title' => $contentSet->title]),
                'set' => $contentSet,
                'gradeOptions' => $catalog['grades'],
                'subjectOptions' => $catalog['subjects'],
                'languages' => config('localization.enabled', []),
                'imageUploadUrl' => route('games.question-image.upload', ['locale' => app()->getLocale()]),
                'coverUploadUrl' => route('games.cover-image.upload', ['locale' => app()->getLocale()]),
                'initialData' => $this->initialGroupingData($request, app()->getLocale(), $contentSet),
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'limits' => $this->groupingLimits($request->user(), $contentSet),
                'draftKey' => $this->draftKeyForGame($gameKey, $contentSet),
                'editing' => $editing,
            ]);
        }

        if ($gameKey === GameContentService::GAME_MATCH_PAIRS) {
            return view('pages.games.match-pairs-edit', [
                'title' => __('games.edit_title', ['title' => $contentSet->title]),
                'set' => $contentSet,
                'gradeOptions' => $catalog['grades'],
                'subjectOptions' => $catalog['subjects'],
                'languages' => config('localization.enabled', []),
                'imageUploadUrl' => route('games.question-image.upload', ['locale' => app()->getLocale()]),
                'coverUploadUrl' => route('games.cover-image.upload', ['locale' => app()->getLocale()]),
                'initialPairs' => $this->initialMatchPairsQuestions($request, app()->getLocale(), $contentSet),
                'existingPairs' => $this->games->matchPairsEditorPairs($contentSet, app()->getLocale()),
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'draftKey' => $this->draftKeyForGame($gameKey, $contentSet),
                'editing' => $editing,
                'limits' => [
                    'min' => (int) config('games.questions.min', 1),
                    'max' => $this->maxQuestions($request->user(), $gameKey, $contentSet),
                ],
            ]);
        }

        if ($gameKey === GameContentService::GAME_JEOPARDY) {
            return view('pages.games.jeopardy-edit', [
                'title' => __('jeopardy.edit_title', ['title' => $contentSet->title]),
                'set' => $contentSet,
                'gradeOptions' => $catalog['grades'],
                'subjectOptions' => $catalog['subjects'],
                'languages' => config('localization.enabled', []),
                'imageUploadUrl' => route('games.question-image.upload', ['locale' => app()->getLocale()]),
                'coverUploadUrl' => route('games.cover-image.upload', ['locale' => app()->getLocale()]),
                'initialQuestions' => $this->initialJeopardyQuestions($request, app()->getLocale(), $contentSet),
                'existingQuestions' => $this->games->jeopardyEditorQuestions($contentSet, app()->getLocale()),
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'jeopardyConfig' => $this->jeopardyConfig($request->user(), $contentSet),
                'draftKey' => $this->draftKeyForGame($gameKey, $contentSet),
                'editing' => $editing,
            ]);
        }

        if ($gameKey === GameContentService::GAME_TICKETS) {
            return view('pages.games.tickets-edit', [
                'title' => __('tickets.edit_title', ['title' => $contentSet->title]),
                'set' => $contentSet,
                'gradeOptions' => $catalog['grades'],
                'subjectOptions' => $catalog['subjects'],
                'languages' => config('localization.enabled', []),
                'initialQuestions' => $this->initialTicketsQuestions($request, app()->getLocale(), $contentSet),
                'existingQuestions' => $this->games->ticketsEditorQuestions($contentSet, app()->getLocale()),
                'imageUploadUrl' => route('games.question-image.upload', ['locale' => app()->getLocale()]),
                'gameKey' => $gameKey,
                'gameMeta' => $this->gameMeta($gameKey),
                'ticketsConfig' => $this->ticketsConfig($request->user(), $contentSet),
                'draftKey' => $this->draftKeyForGame($gameKey, $contentSet),
                'editing' => $editing,
            ]);
        }

        return view('pages.games.edit', [
            'title' => __('games.edit_title', ['title' => $contentSet->title]),
            'set' => $contentSet,
            'gradeOptions' => $catalog['grades'],
            'subjectOptions' => $catalog['subjects'],
            'languages' => config('localization.enabled', []),
            'imageUploadUrl' => route('games.question-image.upload', ['locale' => app()->getLocale()]),
            'coverUploadUrl' => route('games.cover-image.upload', ['locale' => app()->getLocale()]),
            'initialQuestions' => $this->initialQuestions($request, app()->getLocale(), $contentSet),
            'imageReuseEnabled' => (bool) config('games.builder.image_reuse_enabled', false),
            'gameKey' => $gameKey,
            'gameMeta' => $this->gameMeta($gameKey),
            'draftKey' => $this->draftKeyForGame($gameKey, $contentSet),
            'editing' => $editing,
            'limits' => [
                'min' => (int) config('games.questions.min', 1),
                'max' => $this->maxQuestions($request->user(), $gameKey, $contentSet),
            ],
        ]);
    }

    public function update(UpdateGameContentSetRequest $request, string $locale, ContentSet $contentSet): RedirectResponse
    {
        $set = $this->games->update(
            $request->user(),
            $contentSet,
            [
                ...$request->validated(),
                'cover_image' => $request->file('cover_image'),
            ],
            $request->file('questions', []),
            revision: (string) $request->validated('revision'),
        );

        $this->drafts->retire($request->user(), (string) data_get($set->config, 'game_key'), $set);
        $this->audit->recordAction($request->user(), 'game.content_set.updated', $request, $this->contentSetAuditMetadata($set));

        return redirect()
            ->to(Localization::path('/games/'.$set->uuid))
            ->with('status', __('games.messages.updated'))
            ->with('clear_draft', $this->draftKeyForGame((string) data_get($set->config, 'game_key'), $set));
    }

    /**
     * Quick inline update of a set's title and description from the hub card menu.
     */
    public function updateMeta(Request $request, string $locale, ContentSet $contentSet): JsonResponse
    {
        abort_unless($this->freeze->canEdit($request->user(), $contentSet), 403);

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:150'],
            'description' => ['required', 'string', 'min:20', 'max:300'],
        ]);

        $this->games->changeMeta($contentSet, trim((string) $validated['title']), trim((string) $validated['description']));
        $this->audit->recordAction($request->user(), 'game.content_set.updated', $request, $this->contentSetAuditMetadata($contentSet));

        return response()->json([
            'message' => __('games.messages.meta_updated'),
            'data' => [
                'title' => $contentSet->title,
                'description' => (string) $contentSet->description,
            ],
        ]);
    }

    public function showDraft(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'game_key' => ['required', 'string', 'max:40'],
            'content_set_uuid' => ['nullable', 'string', 'uuid'],
        ]);

        $contentSet = $this->resolveDraftContentSet(
            $request->user(),
            (string) $validated['game_key'],
            isset($validated['content_set_uuid']) ? (string) $validated['content_set_uuid'] : null,
        );

        $draft = $this->drafts->load($request->user(), (string) $validated['game_key'], $contentSet);

        return response()->json([
            'data' => [
                'draft_key' => $this->draftKeyForGame((string) $validated['game_key'], $contentSet),
                'payload' => $draft?->payload,
                'updated_at' => $draft?->updated_at?->toIso8601String(),
            ],
        ]);
    }

    public function saveDraft(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'game_key' => ['required', 'string', 'max:40'],
            'content_set_uuid' => ['nullable', 'string', 'uuid'],
            'payload' => ['required', 'array'],
            GameBuilderDraftService::ISSUED_PARAMETER => ['required', 'integer', 'min:1'],
        ]);

        $contentSet = $this->resolveDraftContentSet(
            $request->user(),
            (string) $validated['game_key'],
            isset($validated['content_set_uuid']) ? (string) $validated['content_set_uuid'] : null,
        );

        try {
            $draft = $this->drafts->save(
                $request->user(),
                (string) $validated['game_key'],
                (array) $validated['payload'],
                $contentSet,
                (int) $validated[GameBuilderDraftService::ISSUED_PARAMETER],
            );
        } catch (GameBuilderDraftContendedException) {
            return response()->json(['message' => __('errors.server_error')], 503);
        }

        if ($draft === null) {
            return response()->json(['message' => __('games.draft_superseded')], 409);
        }

        return response()->json([
            'message' => __('games.draft_saved'),
            'data' => [
                'draft_key' => $draft->draft_key,
                'payload' => $draft->payload,
                'updated_at' => $draft->updated_at?->toIso8601String(),
            ],
        ]);
    }

    public function destroyDraft(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'game_key' => ['required', 'string', 'max:40'],
            'content_set_uuid' => ['nullable', 'string', 'uuid'],
        ]);

        $contentSet = $this->resolveDraftContentSet(
            $request->user(),
            (string) $validated['game_key'],
            isset($validated['content_set_uuid']) ? (string) $validated['content_set_uuid'] : null,
        );

        $this->drafts->clear($request->user(), (string) $validated['game_key'], $contentSet);

        return response()->json([
            'message' => __('games.draft_clear'),
        ]);
    }

    public function destroy(Request $request, string $locale, ContentSet $contentSet): RedirectResponse
    {
        abort_unless($this->games->canManage($request->user(), $contentSet), 403);
        $gameKey = $this->games->normalizeGameKey((string) data_get($contentSet->config, 'game_key'));
        $redirectTab = (string) $contentSet->visibility === GameContentService::VISIBILITY_PRIVATE
            ? 'me'
            : 'public';

        $this->games->delete($contentSet);
        $this->audit->recordAction($request->user(), 'game.content_set.deleted', $request, $this->contentSetAuditMetadata($contentSet));

        $previous = url()->previous();
        $fromMyGames = parse_url($previous, PHP_URL_PATH) === parse_url(route('games.mine', ['locale' => $locale]), PHP_URL_PATH);
        parse_str((string) parse_url($previous, PHP_URL_QUERY), $previousQuery);
        $myGamesQuery = array_filter(
            array_intersect_key($previousQuery, array_flip(['game', 'visibility', 'q', 'tab', 'page', 'quiz_page', 'sort', 'quiz_sort'])),
            'is_string',
        );

        return ($fromMyGames
            ? redirect()->route('games.mine', ['locale' => $locale, ...$myGamesQuery])
            : redirect()->route($this->hubRouteName($gameKey), ['locale' => $locale, 'tab' => $redirectTab]))
            ->with('status', __('games.messages.deleted'));
    }

    // ── private helpers ───────────────────────────────────────────────────────

    /**
     * @return list<array{key: string, label: string, description: string, image: string, url: string, public_url: string, guest_playable: bool}>
     */
    private function catalogGames(?User $user): array
    {
        return collect((array) config('games.catalog', []))
            ->map(function (array $game, string $key) use ($user): array {
                $routeParams = [
                    'locale' => app()->getLocale(),
                    ...((array) ($game['route_params'] ?? [])),
                ];

                return [
                    'key' => $key,
                    'label' => (string) __((string) ($game['label'] ?? 'games.page_title')),
                    'description' => (string) __((string) ($game['description'] ?? 'games.page_subtitle')),
                    'image' => asset((string) ($game['image'] ?? 'images/games/b12d909c-863c-54ce-8bbb-5a06231abc40.webp')),
                    'url' => route(GameCatalogRoutes::routeName($game, $user !== null), $routeParams),
                    'public_url' => route(GameCatalogRoutes::routeName($game, false), $routeParams),
                    'guest_playable' => ($game['guest_playable'] ?? false) === true,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  list<array{label: string, public_url: string}>  $games
     * @return array<string, mixed>
     */
    private function hubCollectionPage(array $games): array
    {
        $items = [];

        foreach ($games as $index => $game) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $game['label'],
                'url' => Localization::configuredAbsoluteUrl($game['public_url']),
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            'name' => (string) __('games.hub_heading'),
            'description' => (string) __('seo.pages.games_index.description'),
            'url' => Localization::configuredAbsoluteUrl(route('games.index', ['locale' => app()->getLocale()])),
            'inLanguage' => app()->getLocale(),
            'mainEntity' => [
                '@type' => 'ItemList',
                'numberOfItems' => count($items),
                'itemListElement' => $items,
            ],
        ];
    }

    /**
     * @return list<array{question: string, answer: string, link: array{url: string, label: string}|null}>
     */
    private function hubFaqItems(): array
    {
        $locale = app()->getLocale();
        $links = [
            'free' => ['url' => route('pricing.index', ['locale' => $locale]), 'label' => (string) __('games.hub_faq.pricing_link')],
            'own_set' => ['url' => route('games.mine', ['locale' => $locale]), 'label' => (string) __('games.hub_faq.create_link')],
        ];

        return array_map(
            fn (string $key): array => [
                'question' => (string) __('games.hub_faq.items.'.$key.'.question'),
                'answer' => (string) __('games.hub_faq.items.'.$key.'.answer'),
                'link' => $links[$key] ?? null,
            ],
            ['free', 'account', 'own_set', 'whole_class', 'phone'],
        );
    }

    private function contentSetAuditMetadata(ContentSet $set): array
    {
        return [
            'entity_type' => 'content_set',
            'entity_id' => $set->getKey(),
            'uuid' => $set->uuid,
            'public_id' => $set->public_id,
            'game_key' => $this->games->normalizeGameKey((string) data_get($set->config, 'game_key')),
            'visibility' => $set->visibility,
            'status' => $set->status,
            'items_count' => (int) $set->items_count,
        ];
    }

    /**
     * @return array{revision: string, draftRevision: string, returned: bool, changedMeanwhile: bool, savedVersion: bool, restoreDraft: bool, savedUrl: string, coverMediaUuid: string}
     */
    private function editingState(Request $request, ContentSet $set): array
    {
        $stored = $this->games->revision($set, $set->items);
        $returned = $request->session()->hasOldInput();
        $errors = $request->session()->get('errors');
        $changed = $errors instanceof ViewErrorBag && $errors->has('revision');
        $old = static function (string $key) use ($request): ?string {
            $value = $request->session()->getOldInput($key);

            return is_string($value) ? $value : null;
        };
        $posted = $old('revision') ?? '';
        $savedVersion = QueryParam::nullable($request, self::SAVED_VERSION) !== null;

        return [
            'revision' => $changed || ! $returned ? $stored : $posted,
            'draftRevision' => match (true) {
                ! $returned => $stored,
                $changed => $posted,
                array_key_exists('draft_revision', (array) $request->session()->getOldInput()) => $old('draft_revision') ?? '',
                default => $posted,
            },
            'returned' => $returned,
            'changedMeanwhile' => $changed,
            'savedVersion' => $savedVersion,
            'restoreDraft' => ! $returned && ! $savedVersion,
            'savedUrl' => route('games.edit', ['locale' => app()->getLocale(), 'contentSet' => $set, self::SAVED_VERSION => 1]),
            'coverMediaUuid' => $this->returnedCoverMediaUuid($request, $set),
        ];
    }

    private function returnedCoverMediaUuid(Request $request, ContentSet $set): string
    {
        $row = Arr::only((array) $request->session()->getOldInput(), ['cover_media_uuid', 'cover_media_id']);
        $cover = $this->oldInputMediaAsset(
            $this->oldInputMediaAssets($request, [$row], [['cover_media_uuid', 'cover_media_id']]),
            $row,
            'cover_media_uuid',
            'cover_media_id',
        );

        return $cover === null || (int) $cover->getKey() === (int) $set->cover_media_id ? '' : (string) $cover->uuid;
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @param  iterable<array<string, mixed>>  $storedRows
     * @param  list<string>  $names
     * @return array<array-key, mixed>
     */
    private function withStoredMedia(array $rows, iterable $storedRows, array $names, string $key = 'persistedId'): array
    {
        $stored = collect($storedRows)->keyBy(fn (array $row): string => (string) $row[$key]);

        return array_map(function (mixed $row) use ($stored, $names): mixed {
            $id = is_array($row) && is_scalar($row['id'] ?? null) ? trim((string) $row['id']) : '';

            return $stored->has($id) ? $this->withMediaOf($row, $stored[$id], $names) : $row;
        }, $rows);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $stored
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private function withMediaOf(array $row, array $stored, array $names): array
    {
        foreach ($names as $name) {
            unset($row[$name.'_id']);
            $row[$name.'_uuid'] = (string) ($stored[$name.'_uuid'] ?? '');
        }

        if (is_array($row['options'] ?? null) && isset($stored['options'])) {
            $attached = array_filter(array_column($stored['options'], 'existing_media_uuid'));

            foreach ($row['options'] as $index => $option) {
                if (is_array($option) && ! in_array($option['existing_media_uuid'] ?? '', $attached, true)) {
                    $row['options'][$index] = $this->withMediaOf($option, $stored['options'][$index] ?? [], $names);
                }
            }
        }

        return $row;
    }

    /**
     * @return array<string, int>
     */
    private function ticketsConfig(?User $user = null, ?ContentSet $contentSet = null): array
    {
        return [
            'minTickets' => (int) config('games.tickets.min_tickets', 1),
            'maxTickets' => (int) config('games.tickets.max_tickets', 60),
            'minQuestionsPerTicket' => (int) config('games.tickets.min_questions_per_ticket', 1),
            'maxQuestionsPerTicket' => (int) config('games.tickets.max_questions_per_ticket', 5),
            'maxQuestions' => $this->maxQuestions($user, GameContentService::GAME_TICKETS, $contentSet),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function initialTicketsQuestions(
        Request $request,
        string $locale,
        ?ContentSet $contentSet = null,
    ): ?array {
        $questions = $request->session()->getOldInput('questions');

        if (! is_array($questions) || $questions === []) {
            return null;
        }

        if ($contentSet !== null) {
            $questions = $this->withStoredMedia($questions, $this->games->ticketsEditorQuestions($contentSet, $locale), ['existing_media']);
        }

        $mediaAssets = $this->oldInputMediaAssets($request, $questions, [
            ['existing_media_uuid', 'existing_media_id'],
            ['temp_image_uuid', 'temp_image_id'],
        ]);

        return collect($questions)
            ->values()
            ->map(function (array $question) use ($contentSet, $mediaAssets, $locale): array {
                $existingMedia = $this->oldInputMediaAsset($mediaAssets, $question, 'existing_media_uuid', 'existing_media_id');
                $tempMedia = $this->oldInputMediaAsset($mediaAssets, $question, 'temp_image_uuid', 'temp_image_id');
                $media = $tempMedia ?? $existingMedia;

                return [
                    'persistedId' => isset($question['id']) ? (string) $question['id'] : '',
                    'ticket' => max(1, (int) ($question['ticket'] ?? 1)),
                    'question' => trim((string) ($question['question'] ?? '')),
                    'answer' => trim((string) ($question['answer'] ?? '')),
                    'existing_media_uuid' => (string) ($existingMedia->uuid ?? ''),
                    'temp_image_uuid' => (string) ($tempMedia->uuid ?? ''),
                    'imagePreviewUrl' => $this->games->questionImageUrl($media, $contentSet, $locale) ?? '',
                    'imageName' => (string) ($media->original_name ?? ''),
                    // The saved picture stays nameable while a temporary upload sits over it, so a
                    // refusal the CDN reports after the replaced upload was purged has something
                    // to fall back to.
                    'existingImagePreviewUrl' => $this->games->questionImageUrl($existingMedia, $contentSet, $locale) ?? '',
                    'existingImageName' => (string) ($existingMedia->original_name ?? ''),
                    'remove_image' => filter_var($question['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ];
            })
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function jeopardyConfig(?User $user = null, ?ContentSet $contentSet = null): array
    {
        return [
            'minCategories' => (int) config('games.jeopardy.min_categories', 3),
            'maxCategories' => (int) config('games.jeopardy.max_categories', 8),
            'minRows' => (int) config('games.jeopardy.min_rows', 3),
            'defaultRows' => (int) config('games.jeopardy.default_rows', 5),
            'maxRows' => (int) config('games.jeopardy.max_rows', 8),
            'pointStep' => (int) config('games.jeopardy.point_step', 100),
            'maxCells' => $this->maxQuestions($user, GameContentService::GAME_JEOPARDY, $contentSet),
        ];
    }

    /**
     * Grouping states its ceiling as max_elements, so the plan cap lands there:
     * the builder stops adding elements at the same number the form request
     * refuses.
     */
    private function groupingLimits(?User $user, ?ContentSet $contentSet = null): array
    {
        $limits = Arr::except((array) config('games.grouping', []), ['pictures']);
        $limits['max_elements'] = min(
            (int) ($limits['max_elements'] ?? 100),
            $this->maxQuestions($user, GameContentService::GAME_GROUPING, $contentSet),
        );

        return $limits;
    }

    private function initialQuestions(
        Request $request,
        string $locale,
        ?ContentSet $contentSet = null,
    ): ?array {
        $questions = $request->session()->getOldInput('questions');

        if (! is_array($questions) || $questions === []) {
            return null;
        }

        if (! array_is_list($questions) && array_filter(array_keys($questions), 'is_int') === array_keys($questions)) {
            ksort($questions, SORT_NUMERIC);
        }

        if ($contentSet !== null) {
            $questions = $this->withStoredMedia($questions, $contentSet->items->map(fn (ContentItem $item): array => [
                'persistedId' => $item->getKey(),
                'existing_media_uuid' => $item->media?->uuid,
                'options' => $item->options->sortBy('sort_order')->values()
                    ->map(fn (ContentItemOption $option): array => ['existing_media_uuid' => $option->media?->uuid])
                    ->all(),
            ]), ['existing_media']);
        }

        $mediaAssets = $this->oldInputMediaAssets($request, $questions, [
            ['existing_media_uuid', 'existing_media_id'],
            ['temp_image_uuid', 'temp_image_id'],
        ]);

        $optionRows = collect($questions)
            ->flatMap(fn (mixed $question): array => is_array($question) && is_array($question['options'] ?? null) ? $question['options'] : [])
            ->filter(fn (mixed $option): bool => is_array($option))
            ->values()
            ->all();
        $optionMediaAssets = $this->oldInputMediaAssets($request, $optionRows, [
            ['existing_media_uuid', 'existing_media_id'],
            ['temp_image_uuid', 'temp_image_id'],
        ]);

        $errors = $request->session()->get('errors');

        return collect($questions)
            ->values()
            ->map(function (array $question, int $index) use ($contentSet, $mediaAssets, $optionMediaAssets, $locale, $errors): array {
                $existingMedia = $this->oldInputMediaAsset($mediaAssets, $question, 'existing_media_uuid', 'existing_media_id');
                $tempMedia = $this->oldInputMediaAsset($mediaAssets, $question, 'temp_image_uuid', 'temp_image_id');
                $media = $tempMedia ?? $existingMedia;

                $options = is_array($question['options'] ?? null)
                    ? collect($question['options'])
                        ->map(function (mixed $option) use ($optionMediaAssets, $contentSet, $locale): mixed {
                            if (! is_array($option)) {
                                return $option;
                            }

                            $optionExistingMedia = $this->oldInputMediaAsset($optionMediaAssets, $option, 'existing_media_uuid', 'existing_media_id');
                            $optionTempMedia = $this->oldInputMediaAsset($optionMediaAssets, $option, 'temp_image_uuid', 'temp_image_id');
                            $optionMedia = $optionTempMedia ?? $optionExistingMedia;

                            return [
                                ...$this->withoutLegacyMediaKeys($option),
                                'existing_media_uuid' => (string) ($optionExistingMedia->uuid ?? ''),
                                'temp_image_uuid' => (string) ($optionTempMedia->uuid ?? ''),
                                'imageName' => (string) ($option['imageName'] ?? ($optionMedia ? $optionMedia->original_name : '')),
                                'imagePreviewUrl' => $this->games->questionImageUrl($optionMedia, $contentSet, $locale) ?? '',
                                'existing_image_preview_url' => $this->games->questionImageUrl($optionExistingMedia, $contentSet, $locale) ?? '',
                                'existing_image_name' => (string) ($optionExistingMedia->original_name ?? ''),
                            ];
                        })
                        ->all()
                    : ($question['options'] ?? null);

                return [
                    ...$this->withoutLegacyMediaKeys($question),
                    ...($options !== null ? ['options' => $options] : []),
                    'persistedId' => isset($question['id']) ? (string) $question['id'] : '',
                    'imageName' => (string) ($question['imageName'] ?? $question['image_name'] ?? $media?->original_name ?? ''),
                    'imagePreviewUrl' => $this->games->questionImageUrl($media, $contentSet, $locale) ?? '',
                    'existing_media_uuid' => (string) ($existingMedia->uuid ?? ''),
                    'temp_image_uuid' => (string) ($tempMedia->uuid ?? ''),
                    'existing_image_preview_url' => $this->games->questionImageUrl($existingMedia, $contentSet, $locale) ?? '',
                    'existing_image_name' => (string) ($existingMedia->original_name ?? ''),
                    'remove_image' => filter_var($question['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'imageError' => $errors instanceof ViewErrorBag ? (string) $errors->first('questions.'.$index.'.image') : '',
                ];
            })
            ->all();
    }

    /**
     * Old input may carry either the current uuid fields or, from a stale bundle or
     * draft, the deprecated integer keys. Both are resolved owner-scoped and echoed
     * back to the builder as uuids only.
     *
     * @param  array<int, mixed>  $rows
     * @param  array<int, array{0: string, 1: string}>  $keys
     * @return Collection<string, MediaAsset>
     */
    private function oldInputMediaAssets(Request $request, array $rows, array $keys): Collection
    {
        $identifiers = collect($rows)
            ->filter(fn (mixed $row): bool => is_array($row))
            ->flatMap(fn (array $row): array => collect($keys)
                ->map(fn (array $pair): int|string|null => MediaIdentifier::fromInput($row, $pair[0], $pair[1]))
                ->all())
            ->filter(fn (int|string|null $identifier): bool => $identifier !== null)
            ->unique()
            ->values();

        if ($identifiers->isEmpty()) {
            return collect();
        }

        $uuids = $identifiers->filter(fn (int|string $identifier): bool => is_string($identifier))->values()->all();
        $ids = $identifiers->filter(fn (int|string $identifier): bool => is_int($identifier))->values()->all();

        /** @var Collection<string, MediaAsset> $map */
        $map = collect();

        MediaAsset::query()
            ->where('user_id', $request->user()?->getKey())
            ->where(function ($query) use ($uuids, $ids): void {
                $query
                    ->when($uuids !== [], fn ($nested) => $nested->orWhereIn('uuid', $uuids))
                    ->when($ids !== [], fn ($nested) => $nested->orWhereIn('id', $ids));
            })
            ->get()
            ->each(function (MediaAsset $asset) use ($map): void {
                $map->put((string) $asset->uuid, $asset);
                $map->put((string) $asset->getKey(), $asset);
            });

        return $map;
    }

    /**
     * @param  Collection<string, MediaAsset>  $mediaAssets
     * @param  array<string, mixed>  $row
     */
    private function oldInputMediaAsset(Collection $mediaAssets, array $row, string $uuidKey, string $legacyKey): ?MediaAsset
    {
        $identifier = MediaIdentifier::fromInput($row, $uuidKey, $legacyKey);

        return $identifier === null ? null : $mediaAssets->get((string) $identifier);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withoutLegacyMediaKeys(array $row): array
    {
        return array_diff_key($row, array_flip([
            'temp_image_id',
            'existing_media_id',
            'left_temp_image_id',
            'left_existing_media_id',
            'right_temp_image_id',
            'right_existing_media_id',
            'temp_background_id',
            'existing_background_id',
        ]));
    }

    private function initialMatchPairsQuestions(
        Request $request,
        string $locale,
        ?ContentSet $contentSet = null,
    ): ?array {
        $pairs = $request->session()->getOldInput('questions');

        if (! is_array($pairs) || $pairs === []) {
            return null;
        }

        if ($contentSet !== null) {
            $pairs = $this->withStoredMedia($pairs, $this->games->matchPairsEditorPairs($contentSet, $locale), ['left_existing_media', 'right_existing_media']);
        }

        $mediaAssets = $this->oldInputMediaAssets($request, $pairs, [
            ['left_existing_media_uuid', 'left_existing_media_id'],
            ['left_temp_image_uuid', 'left_temp_image_id'],
            ['right_existing_media_uuid', 'right_existing_media_id'],
            ['right_temp_image_uuid', 'right_temp_image_id'],
        ]);

        return collect($pairs)
            ->values()
            ->map(function (array $pair) use ($contentSet, $mediaAssets, $locale): array {
                $leftExistingMedia = $this->oldInputMediaAsset($mediaAssets, $pair, 'left_existing_media_uuid', 'left_existing_media_id');
                $leftTempMedia = $this->oldInputMediaAsset($mediaAssets, $pair, 'left_temp_image_uuid', 'left_temp_image_id');
                $leftMedia = $leftTempMedia ?? $leftExistingMedia;
                $rightExistingMedia = $this->oldInputMediaAsset($mediaAssets, $pair, 'right_existing_media_uuid', 'right_existing_media_id');
                $rightTempMedia = $this->oldInputMediaAsset($mediaAssets, $pair, 'right_temp_image_uuid', 'right_temp_image_id');
                $rightMedia = $rightTempMedia ?? $rightExistingMedia;

                return [
                    'persistedId' => isset($pair['id']) ? (string) $pair['id'] : '',
                    'left_type' => (string) ($pair['left_type'] ?? 'text'),
                    'left_text' => trim((string) ($pair['left_text'] ?? '')),
                    'left_imageName' => (string) ($pair['left_imageName'] ?? $leftMedia?->original_name ?? ''),
                    'left_imagePreviewUrl' => $this->games->questionImageUrl($leftMedia, $contentSet, $locale) ?? '',
                    'left_existing_media_uuid' => (string) ($leftExistingMedia->uuid ?? ''),
                    'left_temp_image_uuid' => (string) ($leftTempMedia->uuid ?? ''),
                    'left_existing_image_preview_url' => $this->games->questionImageUrl($leftExistingMedia, $contentSet, $locale) ?? '',
                    'left_existing_image_name' => (string) ($leftExistingMedia->original_name ?? ''),
                    'left_remove_image' => filter_var($pair['left_remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'right_type' => (string) ($pair['right_type'] ?? 'text'),
                    'right_text' => trim((string) ($pair['right_text'] ?? '')),
                    'right_imageName' => (string) ($pair['right_imageName'] ?? $rightMedia?->original_name ?? ''),
                    'right_imagePreviewUrl' => $this->games->questionImageUrl($rightMedia, $contentSet, $locale) ?? '',
                    'right_existing_media_uuid' => (string) ($rightExistingMedia->uuid ?? ''),
                    'right_temp_image_uuid' => (string) ($rightTempMedia->uuid ?? ''),
                    'right_existing_image_preview_url' => $this->games->questionImageUrl($rightExistingMedia, $contentSet, $locale) ?? '',
                    'right_existing_image_name' => (string) ($rightExistingMedia->original_name ?? ''),
                    'right_remove_image' => filter_var($pair['right_remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ];
            })
            ->all();
    }

    /**
     * @return array{groups: array<int, array<string, mixed>>, elements: array<int, array<string, mixed>>}
     */
    private function initialGroupingData(
        Request $request,
        string $locale,
        ?ContentSet $contentSet = null,
    ): array {
        $oldGroups = $request->session()->getOldInput('groups');
        $oldElements = $request->session()->getOldInput('questions');

        if (! is_array($oldGroups) || ! is_array($oldElements)) {
            return $contentSet
                ? $this->games->groupingEditorData($contentSet, $locale)
                : ['groups' => [], 'elements' => []];
        }

        $stored = $contentSet ? $this->games->groupingEditorData($contentSet, $locale) : ['groups' => [], 'elements' => []];

        if ($contentSet !== null) {
            $oldGroups = $this->withStoredMedia($oldGroups, $stored['groups'], ['existing_background'], 'id');
            $oldElements = $this->withStoredMedia($oldElements, $stored['elements'], ['existing_media'], 'id');
        }

        $groupMedia = $this->oldInputMediaAssets($request, $oldGroups, [
            ['existing_background_uuid', 'existing_background_id'],
            ['temp_background_uuid', 'temp_background_id'],
        ]);
        $elementMedia = $this->oldInputMediaAssets($request, $oldElements, [
            ['existing_media_uuid', 'existing_media_id'],
            ['temp_image_uuid', 'temp_image_id'],
        ]);

        $storedPictures = array_column($stored['groups'], 'picture', 'id');
        $attached = [...array_column($stored['groups'], 'existing_background_uuid'), ...array_column($stored['elements'], 'existing_media_uuid')];
        $stillAttached = static fn (?MediaAsset $asset): ?MediaAsset => $contentSet === null || in_array($asset?->uuid, $attached, true) ? $asset : null;

        $groups = collect($oldGroups)->values()->map(function (array $group) use ($contentSet, $locale, $groupMedia, $storedPictures, $stillAttached): array {
            $temp = $this->oldInputMediaAsset($groupMedia, $group, 'temp_background_uuid', 'temp_background_id');
            $existing = $stillAttached($this->oldInputMediaAsset($groupMedia, $group, 'existing_background_uuid', 'existing_background_id'));
            $removed = filter_var($group['remove_background'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $asset = $temp ?? ($removed ? null : $existing);
            $picture = array_key_exists('picture', $group)
                ? $group['picture']
                : ($storedPictures[(int) ($group['id'] ?? 0)] ?? null);

            return [
                ...$this->withoutLegacyMediaKeys($group),
                'temp_background_uuid' => (string) ($temp->uuid ?? ''),
                'existing_background_uuid' => (string) ($existing->uuid ?? ''),
                'background_url' => $this->games->questionImageUrl($asset, $contentSet, $locale) ?? '',
                'background_name' => $asset instanceof MediaAsset ? (string) $asset->original_name : '',
                'existing_background_url' => $this->games->questionImageUrl($existing, $contentSet, $locale) ?? '',
                'existing_background_name' => $existing instanceof MediaAsset ? (string) $existing->original_name : '',
                'remove_background' => $removed,
                'picture' => $asset instanceof MediaAsset ? '' : (string) GroupPicture::resolve($picture),
            ];
        })->all();
        $elements = collect($oldElements)->values()->map(function (array $element) use ($contentSet, $locale, $elementMedia, $stillAttached): array {
            $temp = $this->oldInputMediaAsset($elementMedia, $element, 'temp_image_uuid', 'temp_image_id');
            $existing = $stillAttached($this->oldInputMediaAsset($elementMedia, $element, 'existing_media_uuid', 'existing_media_id'));
            $asset = $temp ?? $existing;

            return [
                ...$this->withoutLegacyMediaKeys($element),
                'temp_image_uuid' => (string) ($temp->uuid ?? ''),
                'existing_media_uuid' => (string) ($existing->uuid ?? ''),
                'image_url' => $this->games->questionImageUrl($asset, $contentSet, $locale) ?? '',
                'image_name' => $asset instanceof MediaAsset ? (string) $asset->original_name : '',
                'existing_image_url' => $this->games->questionImageUrl($existing, $contentSet, $locale) ?? '',
                'existing_image_name' => $existing instanceof MediaAsset ? (string) $existing->original_name : '',
                'remove_image' => filter_var($element['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        })->all();

        return ['groups' => $groups, 'elements' => $elements];
    }

    private function initialJeopardyQuestions(
        Request $request,
        string $locale,
        ?ContentSet $contentSet = null,
    ): ?array {
        $questions = $request->session()->getOldInput('questions');

        if (! is_array($questions) || $questions === []) {
            return null;
        }

        if ($contentSet !== null) {
            $questions = $this->withStoredMedia($questions, $this->games->jeopardyEditorQuestions($contentSet, $locale), ['existing_media']);
        }

        $mediaAssets = $this->oldInputMediaAssets($request, $questions, [
            ['existing_media_uuid', 'existing_media_id'],
            ['temp_image_uuid', 'temp_image_id'],
        ]);

        $text = static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';

        return collect($questions)
            ->filter(fn (mixed $question): bool => is_array($question))
            ->values()
            ->map(function (array $question) use ($contentSet, $mediaAssets, $locale, $text): array {
                $existingMedia = $this->oldInputMediaAsset($mediaAssets, $question, 'existing_media_uuid', 'existing_media_id');
                $tempMedia = $this->oldInputMediaAsset($mediaAssets, $question, 'temp_image_uuid', 'temp_image_id');
                $media = $tempMedia ?? $existingMedia;
                $imageName = $question['imageName'] ?? $question['image_name'] ?? $media?->original_name ?? '';

                return [
                    'persistedId' => isset($question['id']) && is_scalar($question['id']) ? (string) $question['id'] : '',
                    'category' => $text($question['category'] ?? ''),
                    'points' => (int) ($question['points'] ?? 0),
                    'content_type' => $text($question['content_type'] ?? 'text'),
                    'prompt' => $text($question['prompt'] ?? ''),
                    'caption' => $text($question['caption'] ?? ''),
                    'answer' => $text($question['answer'] ?? ''),
                    'imageName' => is_scalar($imageName) ? (string) $imageName : '',
                    'imagePreviewUrl' => $this->games->questionImageUrl($media, $contentSet, $locale) ?? '',
                    'existing_media_uuid' => (string) ($existingMedia->uuid ?? ''),
                    'temp_image_uuid' => (string) ($tempMedia->uuid ?? ''),
                    'existing_preview_url' => $this->games->questionImageUrl($existingMedia, $contentSet, $locale) ?? '',
                    'existing_image_name' => (string) ($existingMedia->original_name ?? ''),
                    'remove_image' => filter_var($question['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ];
            })
            ->all();
    }

    private function draftKeyForGame(string $gameKey, ?ContentSet $contentSet = null): string
    {
        return $this->games->draftKeyForGame($gameKey, $contentSet);
    }

    private function resolveDraftContentSet(?User $user, string $gameKey, ?string $contentSetUuid = null): ?ContentSet
    {
        if (! $contentSetUuid) {
            return null;
        }

        $contentSet = ContentSet::query()
            ->where('uuid', $contentSetUuid)
            ->firstOrFail();

        abort_unless($user && $this->games->canManage($user, $contentSet), 403);
        abort_unless($this->games->supportsGame($contentSet, $gameKey), 404);

        return $contentSet;
    }
}
