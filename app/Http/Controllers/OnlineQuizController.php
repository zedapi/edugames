<?php

namespace App\Http\Controllers;

use App\Exceptions\MaterialLimitException;
use App\Http\Controllers\Concerns\GameControllerHelpers;
use App\Http\Controllers\Concerns\RespondsToGameSetQuota;
use App\Http\Requests\Games\OnlineQuizSaveQuestionRequest;
use App\Http\Requests\Games\OnlineQuizStoreSubjectRequest;
use App\Http\Requests\Games\OnlineQuizUpdateSubjectRequest;
use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Audit\UserAuditLogService;
use App\Services\Games\ContentFreeze;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use App\Services\Games\OnlineQuizReportService;
use App\Services\Games\OnlineQuizService;
use App\Services\Media\CdnMediaRefused;
use App\Support\ContentLanguages;
use App\Support\Localization;
use App\Support\MediaAssetUrl;
use App\Support\MediaIdentifier;
use App\Support\QueryParam;
use App\Support\ReturnPath;
use App\Support\StructuredData;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class OnlineQuizController extends Controller
{
    use GameControllerHelpers;
    use RespondsToGameSetQuota;

    public function __construct(
        private readonly OnlineQuizService $onlineQuiz,
        private readonly OnlineQuizReportService $onlineQuizReports,
        private readonly GameSetQuota $gameSets,
        private readonly ContentFreeze $freeze,
        private readonly UserAuditLogService $audit,
    ) {}

    public function live(Request $request): View|RedirectResponse
    {
        // A signed-in host who reaches this screen without a room has nothing to do
        // on it: a session starts from the question-set page. A guest keeps the page,
        // because it is the only Edu Quiz surface a crawler can read — the hub sends
        // one to login (see SitemapController).
        if ($request->user() && ! $this->liveRequestCarriesSession($request)) {
            return redirect()->route('games.online-quiz.hub', ['locale' => app()->getLocale()]);
        }

        return $this->renderLivePage($request, false);
    }

    private function liveRequestCarriesSession(Request $request): bool
    {
        if (max(0, QueryParam::int($request, 'subject')) > 0) {
            return true;
        }

        $pin = QueryParam::nullable($request, 'pin') ?? QueryParam::string($request, 'room');

        return preg_replace('/[^0-9]/', '', (string) $pin) !== '';
    }

    public function room(Request $request): View
    {
        return $this->renderLivePage($request, true);
    }

    public function token(Request $request): JsonResponse
    {
        try {
            return response()->json([
                'ok' => true,
                'token' => $this->onlineQuiz->buildSocketToken($request, $request->user()),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'ok' => false,
                'error' => __('online-quiz.errors.server_unavailable'),
            ], 503);
        }
    }

    public function subjectsJson(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401);

        // ?q= keeps every subject reachable once the public catalog outgrows
        // the picker cap; the response carries meta.truncated either way.
        return response()->json(
            $this->onlineQuiz->subjectCatalog($user, QueryParam::string($request, 'q')),
        );
    }

    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if (! $user) {
            return redirect()->guest(route('login', ['locale' => app()->getLocale()]));
        }

        $filters = $this->hubFilters($request);

        // Both visibility panels load in a single request; the tab toggle is
        // client-side, so switching never round-trips to the server. Each panel
        // paginates on its own page name so the two paginators never collide.
        $decorate = fn (LengthAwarePaginator $subjects): LengthAwarePaginator => $subjects
            ->through(function (OnlineQuizSubject $subject): array {
                $readiness = $this->onlineQuiz->readiness($subject, (int) ($subject->playable_questions_count ?? 0));

                return [
                    'model' => $subject,
                    'question_count' => $readiness['question_count'],
                    'minimum' => $readiness['minimum'],
                    'can_play' => $readiness['can_play'],
                ];
            });

        $publicSubjects = $decorate($this->onlineQuiz->paginateSubjectsForUser(
            $user,
            [...$filters, 'visibility' => GameContentService::VISIBILITY_PUBLIC],
            OnlineQuizService::SUBJECTS_PER_PAGE,
            'public_page',
        ));

        $privateSubjects = $decorate($this->onlineQuiz->paginateSubjectsForUser(
            $user,
            [...$filters, 'visibility' => GameContentService::VISIBILITY_PRIVATE],
            OnlineQuizService::SUBJECTS_PER_PAGE,
            'private_page',
        ));

        $subjects = $filters['visibility'] === GameContentService::VISIBILITY_PRIVATE
            ? $privateSubjects
            : $publicSubjects;

        return view('pages.games.online-quiz-subjects', [
            'title' => __('online-quiz.manage.index_title'),
            'subjects' => $subjects,
            'publicSubjects' => $publicSubjects,
            'privateSubjects' => $privateSubjects,
            'minimumQuestions' => $this->onlineQuiz->minQuestions(),
            'createUrl' => route('games.online-quiz.subjects.create', ['locale' => app()->getLocale()]),
            'createGate' => $this->gameSets->creationGate($user, GameSetQuota::SURFACE_ONLINE_QUIZ, false),
            'joinUrl' => route('games.online-quiz.room', ['locale' => app()->getLocale()]),
            'searchQuery' => $filters['q'],
            // Both panels are rendered, so the shared filter lists the languages
            // present in either of them (config order preserved).
            'languageOptions' => collect(ContentLanguages::map())
                ->only(array_keys(
                    $this->hubLanguageOptions($user, GameContentService::VISIBILITY_PUBLIC)
                    + $this->hubLanguageOptions($user, GameContentService::VISIBILITY_PRIVATE)
                ))
                ->all(),
            'selectedGradeId' => $filters['grade'] > 0 ? (string) $filters['grade'] : '',
            'selectedSubjectId' => $filters['subject'],
            'selectedLanguage' => $filters['language'],
            'selectedVisibility' => $filters['visibility'],
            'selectedStatus' => $filters['status'],
            'subjectAvailability' => $this->combinedSubjectAvailability($user),
            ...$this->subjectFormViewData($user),
        ]);
    }

    /**
     * @return array{q:string,grade:int,subject:string,language:string,visibility:string,status:string}
     */
    private function hubFilters(Request $request): array
    {
        $catalog = $this->educationCatalog();
        $requestedGrade = max(0, QueryParam::int($request, 'grade'));
        $grade = collect($catalog['grades'])->contains(fn (array $option): bool => (int) $option['id'] === $requestedGrade) ? $requestedGrade : 0;
        $requestedSubject = trim(QueryParam::string($request, 'subject'));
        $subject = '';

        if ($grade > 0 && $requestedSubject !== '') {
            $allowed = collect($catalog['subjects'])
                ->filter(fn (array $option): bool => ($option['is_fallback'] ?? false)
                    || in_array($grade, $option['grade_ids'] ?? [], true)
                    || (int) ($option['grade_id'] ?? 0) === $grade)
                ->map(fn (array $option): string => (string) $option['id'])
                ->all();
            $subject = in_array($requestedSubject, $allowed, true) ? $requestedSubject : '';
        }

        $language = ContentLanguages::normalize(QueryParam::string($request, 'language'));
        $visibility = QueryParam::string($request, 'visibility', GameContentService::VISIBILITY_PUBLIC);
        $status = QueryParam::string($request, 'status');

        return [
            'q' => mb_substr(trim(QueryParam::string($request, 'q')), 0, 100),
            'grade' => $grade,
            'subject' => $subject,
            'language' => ContentLanguages::isSupported($language) ? $language : '',
            'visibility' => $visibility === GameContentService::VISIBILITY_PRIVATE ? $visibility : GameContentService::VISIBILITY_PUBLIC,
            'status' => in_array($status, ['ready', 'draft'], true) ? $status : '',
        ];
    }

    /**
     * @return array<int, array<int, int|string>>
     */
    private function combinedSubjectAvailability(User $user): array
    {
        $merged = $this->onlineQuiz->subjectAvailabilityForHub($user, GameContentService::VISIBILITY_PUBLIC);

        foreach ($this->onlineQuiz->subjectAvailabilityForHub($user, GameContentService::VISIBILITY_PRIVATE) as $grade => $subjects) {
            $merged[$grade] = collect($merged[$grade] ?? [])->merge($subjects)->unique()->values()->all();
        }

        return $merged;
    }

    public function createSubject(Request $request): View
    {
        $user = $request->user();
        abort_unless($user, 403);

        $gate = $this->gameSets->creationGate($user, GameSetQuota::SURFACE_ONLINE_QUIZ);
        $title = (string) __('online-quiz.manage.new_subject_title');

        if ($this->showsCreationLimit($request, $gate)) {
            return $this->creationLimitView($user, $gate, $this->onlineQuizCreationMeta(), $title);
        }

        return view('pages.games.online-quiz-subject-create', [
            'title' => $title,
            'subject' => null,
            'gameMeta' => $this->onlineQuizCreationMeta(),
            'creationGate' => $gate,
            'creationLimit' => $this->creationLimitData($gate),
            ...$this->subjectFormViewData($user),
        ]);
    }

    public function storeSubject(OnlineQuizStoreSubjectRequest $request)
    {
        $user = $request->user();

        // A quiz subject draws on the same game-set allowance as every
        // set-creating game, under its own scope on a per-surface plan, and is
        // likewise never refunded on delete.
        try {
            $created = $this->gameSets->serializedCreation($user, function () use ($request, $user): RedirectResponse|OnlineQuizSubject {
                $gate = $this->gameSets->creationGate($user, GameSetQuota::SURFACE_ONLINE_QUIZ, false);

                if (! $gate->allowed) {
                    return $this->gameSetRefusalResponse($this->gameSets, $this->audit, $user, $gate, $request);
                }

                $metered = $gate->metered;

                if ($metered) {
                    try {
                        $this->gameSets->consume($user, GameSetQuota::SURFACE_ONLINE_QUIZ);
                    } catch (MaterialLimitException) {
                        return $this->gameSetConsumeRefusal($this->gameSets, $this->audit, $user, GameSetQuota::SURFACE_ONLINE_QUIZ, $request);
                    }
                }

                try {
                    return $this->onlineQuiz->createSubject($user, $request->validated());
                } catch (Throwable $exception) {
                    if ($metered) {
                        $this->gameSets->rollback($user, GameSetQuota::SURFACE_ONLINE_QUIZ);
                    }

                    throw $exception;
                }
            });
        } catch (LockTimeoutException) {
            return $this->gameSetBusyResponse($this->gameSets, $user, GameSetQuota::SURFACE_ONLINE_QUIZ);
        } catch (CdnMediaRefused $exception) {
            // The cover was refused, so the form comes back with that field named rather than a
            // 500 the operator can do nothing with.
            throw ValidationException::withMessages(['cover_image' => $exception->userMessage()]);
        }

        if ($created instanceof RedirectResponse) {
            return $created;
        }

        $subject = $created;

        return redirect()
            ->route('games.online-quiz.subjects.show', ['locale' => app()->getLocale(), 'subject' => $subject])
            ->with('success', __('online-quiz.manage.subject_created'));
    }

    public function editSubject(Request $request, string $locale, OnlineQuizSubject $subject): View
    {
        $user = $request->user();
        abort_unless($user, 403);
        $this->onlineQuiz->ensureOwnership($user, $subject);
        abort_if($this->freeze->subjectFrozen($user, $subject), 403, __('games.frozen.reason'));
        $this->loadBuilderRelations($subject);

        return view('pages.games.online-quiz-subject-edit', [
            'title' => __('online-quiz.manage.edit_subject_title', ['title' => $subject->name]),
            'subject' => $subject,
            ...$this->subjectFormViewData($user, $subject),
        ]);
    }

    public function updateSubject(OnlineQuizUpdateSubjectRequest $request, string $locale, OnlineQuizSubject $subject)
    {
        $user = $request->user();
        abort_unless($user, 403);
        $this->onlineQuiz->ensureOwnership($user, $subject);
        abort_if($this->freeze->subjectFrozen($user, $subject), 403);
        $this->onlineQuiz->updateSubject($subject, $request->validated());

        // O-395: saving the builder returns to the question-set list instead of
        // re-rendering the same builder page the save came from.
        return redirect()
            ->route('games.online-quiz.subjects.index', ['locale' => app()->getLocale()])
            ->with('success', __('online-quiz.manage.subject_updated'));
    }

    /**
     * Quick inline update of a subject's name and description from the hub card menu.
     */
    public function updateSubjectMeta(Request $request, string $locale, OnlineQuizSubject $subject): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user, 403);
        $this->onlineQuiz->ensureOwnership($user, $subject);
        abort_if($this->freeze->subjectFrozen($user, $subject), 403);

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:180'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $name = trim((string) $validated['title']);
        $description = trim((string) ($validated['description'] ?? ''));

        $this->onlineQuiz->changeMeta($subject, $name, $description !== '' ? $description : null);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => __('games.messages.meta_updated'),
                'data' => [
                    'title' => $subject->name,
                    'description' => (string) $subject->description,
                ],
            ]);
        }

        return back()->with('status', __('games.messages.meta_updated'));
    }

    public function destroySubject(Request $request, string $locale, OnlineQuizSubject $subject)
    {
        $user = $request->user();
        abort_unless($user, 403);
        $this->onlineQuiz->ensureOwnership($user, $subject);
        $this->onlineQuiz->deleteSubject($subject);

        return redirect()
            ->route('games.online-quiz.subjects.index', ['locale' => app()->getLocale()])
            ->with('success', __('online-quiz.manage.subject_deleted'));
    }

    public function showSubject(Request $request, string $locale, OnlineQuizSubject $subject): View
    {
        $user = $request->user();
        abort_unless($user, 403);
        $this->onlineQuiz->ensureOwnership($user, $subject);
        $this->loadBuilderRelations($subject);

        return view('pages.games.online-quiz-questions', [
            'title' => __('online-quiz.manage.questions_title', ['title' => $subject->name]),
            'subject' => $subject,
            ...$this->subjectFormViewData($user, $subject),
        ]);
    }

    public function reports(Request $request, string $locale, OnlineQuizSubject $subject): View
    {
        $user = $request->user();
        abort_unless($user, 403);
        $this->onlineQuiz->ensureOwnership($user, $subject);

        return view('pages.games.online-quiz-reports', [
            'title' => __('online-quiz.manage.reports_title', ['title' => $subject->name]),
            'subject' => $subject,
            'report' => $this->onlineQuizReports->subjectReport(
                $subject,
                $user,
                max(0, QueryParam::int($request, 'session')) ?: null,
            ),
        ]);
    }

    public function hostedReports(Request $request): View
    {
        $user = $request->user();
        abort_if($user === null, 403);

        return view('pages.games.online-quiz-reports', [
            'title' => __('online-quiz.manage.hosted_reports_title'),
            'subject' => null,
            'report' => $this->onlineQuizReports->hostedReport($user),
        ]);
    }

    public function hostedReport(Request $request, string $locale, string $room): View
    {
        $user = $request->user();
        abort_if($user === null, 403);
        $this->onlineQuiz->ensureSessionHost($user, (int) $room);
        $report = $this->onlineQuizReports->hostedSessionReport($user, (int) $room);

        return view('pages.games.online-quiz-reports', [
            'title' => __('online-quiz.manage.reports_title', ['title' => $report['selected_session']['set_name'] ?? '']),
            'subject' => null,
            'report' => $report,
        ]);
    }

    public function destroyHostedReport(Request $request, string $locale, string $room): RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null, 403);
        $this->onlineQuiz->ensureSessionHost($user, (int) $room);
        $this->onlineQuiz->deleteHostedSession($user, (int) $room);

        $subjectId = QueryParam::int($request, 'subject');
        $page = QueryParam::int($request, 'page');
        $query = ['locale' => app()->getLocale(), ...($page > 1 ? ['page' => $page] : [])];

        $reportsUrl = $subjectId > 0
            ? route('games.online-quiz.subjects.reports', [...$query, 'subject' => $subjectId])
            : route('games.online-quiz.reports.index', $query);

        return redirect($reportsUrl)->with('success', __('online-quiz.manage.session_deleted'));
    }

    public function saveQuestion(OnlineQuizSaveQuestionRequest $request, string $locale, OnlineQuizSubject $subject)
    {
        $user = $request->user();
        abort_unless($user, 403);
        $this->onlineQuiz->ensureOwnership($user, $subject);
        abort_if($this->freeze->subjectFrozen($user, $subject), 403);
        $validated = $request->validated();
        $question = $this->onlineQuiz->saveQuestion($subject, $validated);

        $message = (int) ($validated['question_id'] ?? 0) > 0
            ? __('online-quiz.manage.question_updated')
            : __('online-quiz.manage.question_created');

        return redirect()
            ->route('games.online-quiz.subjects.show', [
                'locale' => app()->getLocale(),
                'subject' => $subject,
            ])
            ->with('success', $message)
            ->with('highlight_online_quiz_question', (int) $question->getKey());
    }

    public function destroyQuestion(Request $request, string $locale, OnlineQuizSubject $subject, OnlineQuizQuestion $question)
    {
        $user = $request->user();
        abort_unless($user, 403);
        $this->onlineQuiz->ensureOwnership($user, $subject);
        abort_if($this->freeze->subjectFrozen($user, $subject), 403);
        abort_unless((int) $question->subject_id === (int) $subject->getKey(), 404);

        $this->onlineQuiz->deleteQuestion($subject, (int) $question->getKey());

        return redirect()
            ->route('games.online-quiz.subjects.show', [
                'locale' => app()->getLocale(),
                'subject' => $subject,
            ])
            ->with('success', __('online-quiz.manage.question_deleted'));
    }

    public function updateSubjectVisibility(Request $request, string $locale, OnlineQuizSubject $subject): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user, 403);
        $this->onlineQuiz->ensureOwnership($user, $subject);

        $validated = $request->validate([
            'visibility' => [
                'required',
                'string',
                Rule::in([
                    GameContentService::VISIBILITY_PUBLIC,
                    GameContentService::VISIBILITY_PRIVATE,
                ]),
            ],
        ]);

        $subject = $this->onlineQuiz->updateVisibility($subject, (string) $validated['visibility']);

        // A set may only go public once it has enough questions; otherwise the
        // toggle keeps it private and the response explains why, exactly as
        // GamePlayController::updateVisibility() answers for every other game.
        $wasDowngraded = $validated['visibility'] === GameContentService::VISIBILITY_PUBLIC
            && (string) $subject->visibility !== GameContentService::VISIBILITY_PUBLIC;

        $message = $wasDowngraded
            ? __('games.public_requires_min', ['min' => GameContentService::PUBLIC_MIN_ITEMS])
            : __('games.messages.visibility_updated');

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $message,
                'data' => [
                    'visibility' => (string) $subject->visibility,
                ],
            ], $wasDowngraded ? 422 : 200);
        }

        return back()->with('status', $message);
    }

    private function renderLivePage(Request $request, bool $joinOnly): View
    {
        $user = $request->user();
        $hostOnly = ! $joinOnly;
        $prefillSubjectId = max(0, QueryParam::int($request, 'subject'));
        $joinPin = QueryParam::nullable($request, 'pin') ?? QueryParam::string($request, 'room');
        $joinPin = preg_replace('/[^0-9]/', '', $joinPin);
        $joinPin = $joinPin !== '' ? substr($joinPin, 0, 6) : '';
        if (! $user && $hostOnly && $prefillSubjectId > 0 && $joinPin === '') {
            ReturnPath::remember($request, route('games.online-quiz.live', [
                'locale' => app()->getLocale(),
                'subject' => $prefillSubjectId,
            ]));
        }
        $wsAuthToken = '';
        $bootError = '';

        try {
            $wsAuthToken = $this->onlineQuiz->buildSocketToken($request, $user);
        } catch (Throwable $e) {
            report($e);
            $bootError = __('online-quiz.errors.server_unavailable');
        }

        return view('pages.games.online-quiz-live', [
            'title' => $joinOnly
                ? __('online-quiz.live.join_page_title')
                : __('online-quiz.live.page_title'),
            'seo' => $joinOnly ? [] : [
                'json_ld' => StructuredData::gameBreadcrumbs(
                    (string) __('online-quiz.live.page_title'),
                    route('games.online-quiz.live', ['locale' => app()->getLocale()]),
                ),
            ],
            'bootError' => $bootError,
            'currentUser' => $user ? [
                'id' => (int) $user->getAuthIdentifier(),
                'name' => (string) $user->name,
                'username' => (string) ($user->username ?: $user->name),
            ] : null,
            'joinOnly' => $joinOnly,
            'hostOnly' => $hostOnly,
            'joinPin' => $joinPin,
            'prefillSubjectId' => $prefillSubjectId,
            'wsAuthToken' => $wsAuthToken,
            'wsSocketUrl' => $this->onlineQuiz->socketUrl(),
            'wsSocketPath' => $this->onlineQuiz->socketPath(),
            'roomUrl' => route('games.online-quiz.room', ['locale' => app()->getLocale()]),
            'hostUrl' => route('games.online-quiz.live', ['locale' => app()->getLocale()]),
            'homeUrl' => $joinOnly
                ? route('games.online-quiz.room', ['locale' => app()->getLocale()])
                : route('games.online-quiz.live', ['locale' => app()->getLocale()]),
            'backUrl' => $user
                ? route('games.online-quiz.hub', ['locale' => app()->getLocale()])
                : route('games.index', ['locale' => app()->getLocale()]),
            'subjectsUrl' => route('games.online-quiz.subjects.json'),
            'tokenRefreshUrl' => route('games.online-quiz.token'),
            'manageUrl' => $user
                ? route('games.online-quiz.hub', ['locale' => app()->getLocale()])
                : route('login', ['locale' => app()->getLocale()]),
            'avatarOptions' => $this->onlineQuiz->avatarOptions(),
            'themePresets' => array_map(
                fn (array $preset): array => $preset + [
                    'label' => __("online-quiz.manage.theme_{$preset['id']}"),
                ],
                $this->onlineQuiz->themePresets(),
            ),
            'minQuestions' => $this->onlineQuiz->minQuestions(),
            'localeOptions' => collect(config('localization.enabled', []))
                ->map(function (array $language, string $locale): array {
                    $flagMap = [
                        'uz' => 'uz',
                        'ru' => 'ru',
                        'en' => 'gb',
                        'de' => 'de',
                        'es' => 'es',
                    ];

                    return [
                        'code' => $locale,
                        'label' => $language['native'] ?? strtoupper($locale),
                        'flag' => $flagMap[$locale] ?? $locale,
                        'url' => Localization::currentUrlFor($locale),
                    ];
                })
                ->values()
                ->all(),
        ]);
    }

    /**
     * Languages that actually have subjects in the current tab, so the filter never
     * offers a choice that returns nothing. Scoped exactly like
     * OnlineQuizService::subjectQueryForHub — the same scope as the subject list —
     * so the public tab only sees public subjects and the private tab only the
     * viewer's own. Deriving it from all rows would leak which languages other
     * owners author in.
     *
     * Grade/subject filters are intentionally not applied: the options stay stable
     * while the viewer adjusts the other filters.
     *
     * @return array<string, array{native: string, english: string}>
     */
    private function hubLanguageOptions(User $user, string $visibility): array
    {
        $supported = $this->onlineQuiz->subjectScopeForHub(OnlineQuizSubject::query(), $user, $visibility)
            ->distinct()
            ->pluck('language')
            ->map(fn ($code): ?string => ContentLanguages::normalize((string) $code))
            ->filter(fn (?string $code): bool => ContentLanguages::isSupported($code))
            ->unique()
            ->all();

        // only() keeps the config order (UI locales first, then alphabetical).
        return collect(ContentLanguages::map())->only($supported)->all();
    }

    /**
     * Question ceiling advertised to the subject builder. It mirrors the rule in
     * OnlineQuizStore/UpdateSubjectRequest and OnlineQuizSaveQuestionRequest: a
     * subject is one of the game-set surfaces and is capped per plan, while a
     * subject that already holds more keeps them.
     */
    private function maximumQuestions(?User $user, ?OnlineQuizSubject $subject): int
    {
        $max = (int) config('games.questions.max', 100);

        if (! $user instanceof User) {
            return $max;
        }

        return min($max, $this->gameSets->questionCeiling(
            $user,
            GameSetQuota::SURFACE_ONLINE_QUIZ,
            $subject instanceof OnlineQuizSubject ? (int) $subject->questions()->count() : 0,
        ));
    }

    private function subjectFormViewData(?User $user = null, ?OnlineQuizSubject $subject = null): array
    {
        $catalog = $this->educationCatalog();

        return [
            'gradeOptions' => $catalog['grades'],
            'subjectOptions' => $catalog['subjects'],
            'coverUploadUrl' => route('games.cover-image.upload', ['locale' => app()->getLocale()]),
            'questionImageUploadUrl' => route('games.question-image.upload', ['locale' => app()->getLocale()]),
            'imageReuseEnabled' => (bool) config('games.builder.image_reuse_enabled', false),
            'minimumQuestions' => $this->onlineQuiz->minQuestions(),
            'maximumQuestions' => $this->maximumQuestions($user, $subject),
            'defaultQuestionTimeLimit' => $this->onlineQuiz->defaultTimeLimit(),
            'defaultQuestionPoints' => $this->onlineQuiz->defaultPoints(),
            'themePresets' => $this->onlineQuiz->themePresets(),
            'defaultThemeConfig' => $this->onlineQuiz->normalizeThemeConfig(),
            'savedQuestionImages' => $this->savedQuestionImages($user),
            'storedRevision' => $subject ? $this->onlineQuiz->revision($subject, $subject->questions) : '',
        ];
    }

    /**
     * The saved picture behind each question the replayed form names, resolved from the owner's own
     * assets. A slot holding a temporary upload posts that upload's url as its current one, so the
     * saved url cannot be read back from the posted fields, and a refusal that fell back to the
     * posted url would restore an upload the server has already purged.
     *
     * @return array<string, array{url: string, name: string}>
     */
    private function savedQuestionImages(?User $user): array
    {
        $identifiers = collect(old('questions', []))
            ->filter(fn ($question): bool => is_array($question))
            ->map(fn (array $question): int|string|null => MediaIdentifier::fromInput($question, 'existing_media_uuid', 'existing_media_id'))
            ->filter()
            ->unique()
            ->values();

        if ($user === null || $identifiers->isEmpty()) {
            return [];
        }

        return MediaAsset::query()
            ->where(fn ($query) => $query
                ->whereIn('uuid', $identifiers->filter(fn (int|string $identifier): bool => is_string($identifier))->all())
                ->orWhereIn('id', $identifiers->filter(fn (int|string $identifier): bool => is_int($identifier))->all()))
            ->where('user_id', $user->getKey())
            ->get(['id', 'uuid', 'disk', 'path', 'original_name', 'mime_type', 'metadata'])
            ->mapWithKeys(fn (MediaAsset $asset): array => array_fill_keys([(string) $asset->uuid, (string) $asset->getKey()], [
                'url' => (string) (MediaAssetUrl::image($asset, app()->getLocale()) ?? ''),
                'name' => (string) $asset->original_name,
            ]))
            ->all();
    }

    private function loadBuilderRelations(OnlineQuizSubject $subject): void
    {
        $subject->load([
            'grade:id,name,name_ru,number',
            'subject:id,name,name_ru,name_en,name_de,name_es',
            'coverMedia:id,uuid,disk,path,original_name,mime_type',
            'questions' => fn ($query) => $query
                ->with('imageMedia:id,uuid,disk,path,original_name,mime_type,metadata')
                ->orderBy('sort_order')
                ->orderBy('id'),
        ]);

        $subject->questions->each->setRelation('subject', $subject);
    }
}
