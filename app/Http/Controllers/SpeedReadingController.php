<?php

namespace App\Http\Controllers;

use App\Http\Requests\Reading\CorrectReadingProbeRequest;
use App\Http\Requests\Reading\StoreReadingPassageRequest;
use App\Http\Requests\Reading\SubmitReadingProbeRequest;
use App\Models\ReadingPassage;
use App\Models\ReadingProbe;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Games\GamePlayStatsService;
use App\Services\Media\CdnMediaRefused;
use App\Services\Reading\ReadingPassageService;
use App\Services\Reading\ReadingPassageText;
use App\Services\Reading\ReadingProbeScorer;
use App\Services\Reading\ReadingProbeSession;
use App\Services\Reading\UzbekSyllableSplitter;
use App\Services\Speech\ReadAloudAvailability;
use App\Services\Speech\SpeechEndpoints;
use App\Services\Speech\SpeechTokenService;
use App\Support\ApiResponse;
use App\Support\Localization;
use App\Support\MediaAssetUrl;
use App\Support\OpenLessons;
use App\Support\QueryParam;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class SpeedReadingController extends Controller
{
    public const GAME_KEY = 'speed-reading';

    private const PLAY_CEILING_PER_ADDRESS_HOUR = 300;

    public function __construct(
        private readonly ReadingPassageService $passages,
        private readonly ReadingProbeSession $probeSession,
        private readonly ReadingProbeScorer $scorer,
        private readonly GamePlayStatsService $playStats,
        private readonly SpeechTokenService $speechTokens,
        private readonly AdminImpersonationService $impersonation,
    ) {}

    public function hub(Request $request, string $locale): View
    {
        $tab = $request->user() !== null && QueryParam::string($request, 'tab') === ReadingPassageService::SCOPE_MINE
            ? ReadingPassageService::SCOPE_MINE
            : ReadingPassageService::SCOPE_PUBLIC;

        $passages = $this->passages->catalogue(
            $request->user(),
            QueryParam::string($request, 'language'),
            QueryParam::string($request, 'q'),
            QueryParam::string($request, 'grade'),
            24,
            $tab,
        );

        return view('pages.games.speed-reading-hub', [
            'tab' => $tab,
            'title' => __('speed_reading.hub_title'),
            'passages' => $passages,
            'locale' => $locale,
            'language' => QueryParam::string($request, 'language'),
            'search' => QueryParam::string($request, 'q'),
            'grade' => QueryParam::string($request, 'grade'),
            'grades' => $this->passages->gradeOptions(
                $request->user(),
                QueryParam::string($request, 'language'),
                $tab,
                $locale,
                QueryParam::string($request, 'grade'),
            ),
            'cardImages' => collect($passages->items())
                ->mapWithKeys(fn (ReadingPassage $passage): array => [
                    $passage->public_id => $this->passages->cardImageUrl($passage, $locale),
                ])
                ->all(),
            'playCounts' => $this->playStats->demoPlayCounts(
                collect($passages->items())->map(fn (ReadingPassage $passage): string => (string) $passage->public_id)->all(),
                self::GAME_KEY,
                DailyAnalyticsService::CONTEXT_READING_PASSAGE,
            ),
        ]);
    }

    public function board(Request $request, string $locale, ReadingPassage $passage): View
    {
        abort_unless($passage->isReadableBy($request->user()), 404);

        OpenLessons::remember($request, $passage);
        $passage->loadMissing('grade');

        $readAloud = ReadAloudAvailability::for($passage, $request->user());

        return view('pages.games.speed-reading-board', [
            'title' => $passage->title,
            'passage' => $passage,
            'paragraphs' => ReadingPassageText::paragraphs($passage->body),
            'syllableSplit' => $passage->syllable_split && UzbekSyllableSplitter::supports($passage->language),
            'startUrl' => route('games.speed-reading.start', ['locale' => $locale, 'passage' => $passage->public_id]),
            'clockUrl' => route('games.speed-reading.clock', ['locale' => $locale, 'passage' => $passage->public_id]),
            'submitUrl' => route('games.speed-reading.probes.store', ['locale' => $locale, 'passage' => $passage->public_id]),
            'hubUrl' => route('games.speed-reading.hub', ['locale' => $locale]),
            'historyUrl' => route('games.speed-reading.history', ['locale' => $locale]),
            'isGuest' => $request->user() === null,
            'readAloud' => $readAloud,
            'readAloudConfig' => $readAloud === ReadAloudAvailability::ABSENT ? null : [
                'token_url' => route('games.speech.token', ['locale' => $locale]),
                'release_url' => route('games.speech.release', ['locale' => $locale]),
                'socket_url' => SpeechEndpoints::socketUrl(),
                'speak_path' => SpeechEndpoints::speakPath(),
                'passage' => $passage->public_id,
                'language' => strtolower((string) $passage->language),
                'voice' => (string) config('speech.voice'),
                'matcher' => (array) config('speech.matcher'),
                'run_end' => (array) config('speech.run_end'),
                'microphone_allowed' => (bool) config('speech.enabled'),
                'pricing_url' => $readAloud === ReadAloudAvailability::LOCKED ? Localization::path('/pricing') : null,
            ],
            'words' => ReadingPassageText::words($passage->body),
            'durations' => ReadingProbeSession::durations(),
            'languageName' => \App\Support\ContentLanguages::map()[$passage->language]['native']
                ?? strtoupper((string) $passage->language),
        ]);
    }

    public function start(Request $request, string $locale, ReadingPassage $passage): JsonResponse
    {
        abort_unless($passage->isReadableBy($request->user()) || OpenLessons::continues($request, $passage), 404);

        // An unrecognised mode is refused at the boundary and never stored; an absent one
        // is a cached older bundle, which resolves to tap rather than being refused.
        $declared = $request->validate([
            'marking_mode' => ['sometimes', 'nullable', Rule::in(ReadingProbeSession::MODES)],
            'duration' => ['sometimes', 'nullable', 'integer', Rule::in(ReadingProbeSession::durations())],
        ]);

        $run = $this->probeSession->start(
            $passage,
            $request->session(),
            $request->user(),
            isset($declared['marking_mode']) ? (string) $declared['marking_mode'] : null,
            $declared['duration'] ?? null,
        );

        return ApiResponse::success('reading_probe_started', 'speed_reading.messages.started', [
            'play_token' => $run['token'],
            'word_count' => $passage->word_count,
        ]);
    }

    public function clock(Request $request, string $locale, ReadingPassage $passage): JsonResponse|Response
    {
        abort_unless($passage->isReadableBy($request->user()) || OpenLessons::continues($request, $passage), 404);

        $validated = $request->validate([
            'play_token' => ['required', 'string', 'size:40'],
            'event' => ['required', Rule::in(ReadingProbeSession::CLOCK_EVENTS)],
        ]);

        $answer = $this->probeSession->clock(
            $passage,
            (string) $validated['play_token'],
            (string) $validated['event'],
            $request->session(),
            $request->user(),
        );

        return match ($answer) {
            ReadingProbeSession::CLOCK_SET => response()->noContent(),
            ReadingProbeSession::CLOCK_LATE => ApiResponse::error('reading_clock_late', 'speed_reading.errors.start_failed', 409),
            default => ApiResponse::error('invalid_play_token', 'auth.messages.request_rejected', 403),
        };
    }

    public function storeProbe(SubmitReadingProbeRequest $request, string $locale, ReadingPassage $passage): JsonResponse
    {
        abort_unless($passage->isReadableBy($request->user()) || OpenLessons::continues($request, $passage), 404);

        $user = $request->user();
        $validated = $request->validated();

        if ($this->scorer->wordsRead((array) $validated['marks'], $passage->word_count) < 1) {
            return ApiResponse::error('no_words_marked', 'speed_reading.errors.no_words_marked', 422);
        }

        $run = $this->probeSession->spend(
            $passage,
            (string) $validated['play_token'],
            $request->session(),
            $user,
            (bool) ($validated['clock_lost'] ?? false),
        );

        if ($run === null) {
            return ApiResponse::error('invalid_play_token', 'auth.messages.request_rejected', 403);
        }

        if ($run['age'] > ReadingProbeSession::MAX_ELAPSED_SECONDS) {
            return ApiResponse::error('reading_run_too_long', 'speed_reading.errors.run_too_long', 422);
        }

        $transcript = trim((string) ($validated['transcript'] ?? ''));
        $requestId = trim((string) ($validated['speech_request_id'] ?? ''));

        // A tap reading produces no recognition, so either field on one is the client
        // claiming a reading it did not make: refused, not ignored.
        if (($transcript !== '' || $requestId !== '') && $run['mode'] !== ReadingProbeSession::MODE_READ_ALOUD) {
            return ApiResponse::error('transcript_not_expected', 'auth.messages.request_rejected', 422);
        }

        // DB-01: the start records the mode the reader *chose*, and openSpeech() can still
        // fall back to tapping afterwards — a refused microphone, a token the service would
        // not mint, a socket that never opened. A reading the recognizer never ran carries
        // no request id, so the stored mode is downgraded to what actually marked it rather
        // than badging a hand-tapped reading as recognizer-marked for good.
        $markingMode = $run['mode'] === ReadingProbeSession::MODE_READ_ALOUD && $requestId === ''
            ? ReadingProbeSession::MODE_TAP
            : $run['mode'];

        if ($user !== null) {
            $this->speechTokens->release($user, (string) $validated['play_token']);
        }

        $this->recordPlay($request, $passage);

        $score = $this->scorer->score((array) $validated['marks'], $passage->word_count, $run['elapsed']);

        // A guest reads the passage like anyone else, so the reading is scored and shown;
        // only the row that would belong to an account is not written.
        if ($user === null) {
            return $this->scoredNotSaved($score, null, $run['time_is_limit']);
        }

        if ($this->impersonation->isActive($request)) {
            return $this->scoredNotSaved($score, $validated['reader_name'] ?? null, $run['time_is_limit']);
        }

        // The play token is spent above, so a retry answers 403: a throwing insert must
        // not cost the reader a round it already read.
        try {
            $probe = $this->passages->storeProbe(
                $passage,
                $user,
                $score,
                $run['started_at'],
                $validated['reader_name'] ?? null,
                $markingMode,
                $transcript === '' ? null : $transcript,
                $requestId === '' ? null : $requestId,
            );
        } catch (Throwable $exception) {
            report(new RuntimeException('reading.probe_store_failed: '.$exception::class));

            return $this->scoredNotSaved($score, $validated['reader_name'] ?? null, $run['time_is_limit'], 'reading_probe_not_stored');
        }

        return ApiResponse::success('reading_probe_stored', 'speed_reading.messages.saved', [
            ...$this->storedProbe($probe),
            'time_is_limit' => $run['time_is_limit'],
        ]);
    }

    public function correctProbe(CorrectReadingProbeRequest $request, string $locale, ReadingPassage $passage, ReadingProbe $probe): JsonResponse
    {
        $user = $request->user();

        abort_unless(($passage->isReadableBy($user) || OpenLessons::continues($request, $passage)) && (int) $probe->user_id === (int) $user->getKey(), 404);

        if (! $this->passages->isProbeCorrectable($probe)) {
            return ApiResponse::error('reading_correction_closed', 'speed_reading.errors.correction_closed', 403, replace: [
                'minutes' => ReadingPassageService::CORRECTION_MINUTES,
            ]);
        }

        $marks = (array) $request->validated('marks');

        if ($this->scorer->wordsRead($marks, $passage->word_count) < 1) {
            return ApiResponse::error('no_words_marked', 'speed_reading.errors.no_words_marked', 422);
        }

        if ($this->scorer->hasGap($marks, $passage->word_count)) {
            return ApiResponse::error('reading_marks_gap', 'speed_reading.errors.correction_failed', 422);
        }

        $this->passages->correctProbe(
            $probe,
            $this->scorer->score($marks, $passage->word_count, $probe->elapsed_seconds),
        );

        return ApiResponse::success('reading_probe_corrected', 'speed_reading.messages.saved', $this->storedProbe($probe));
    }

    /**
     * @return array<string, mixed>
     */
    private function storedProbe(ReadingProbe $probe): array
    {
        return [
            'saved' => true,
            'probe_id' => $probe->public_id,
            'wcpm' => $probe->wcpm,
            'accuracy' => $probe->accuracy,
            'words_read' => $probe->words_read,
            'errors_count' => $probe->errors_count,
            'correct_count' => $probe->correct_count,
            'elapsed_seconds' => $probe->elapsed_seconds,
            'reader_name' => $probe->reader_name,
        ];
    }

    /**
     * @param  array{
     *     marks: list<array{index: int, state: string, label: string|null}>,
     *     words_read: int,
     *     errors_count: int,
     *     correct_count: int,
     *     elapsed_seconds: int,
     *     wcpm: int,
     *     accuracy: int
     * }  $score
     */
    private function scoredNotSaved(array $score, ?string $readerName, bool $timeIsLimit, string $code = 'reading_probe_scored'): JsonResponse
    {
        return ApiResponse::success($code, 'speed_reading.messages.scored_not_saved', [
            'saved' => false,
            'probe_id' => null,
            'wcpm' => $score['wcpm'],
            'accuracy' => $score['accuracy'],
            'words_read' => $score['words_read'],
            'errors_count' => $score['errors_count'],
            'correct_count' => $score['correct_count'],
            'elapsed_seconds' => $score['elapsed_seconds'],
            'time_is_limit' => $timeIsLimit,
            'reader_name' => $readerName === null || trim($readerName) === '' ? null : trim($readerName),
        ]);
    }

    /**
     * A scored round counts once, for a guest as for a signed-in reader. The probe
     * token is minted per run, so the floor against a farmed counter is the shared
     * per-reader cooldown on the same passage rather than the token itself. The token
     * is spent before this runs, so every cache fault here costs the counter tick and
     * never the reader's result.
     */
    private function recordPlay(Request $request, ReadingPassage $passage): void
    {
        $this->playStats->tryRecordDemoPlay(
            (string) $passage->public_id,
            self::GAME_KEY,
            DailyAnalyticsService::CONTEXT_READING_PASSAGE,
            fn (): bool => $this->withinAddressCeiling($request, $passage),
            'a'.sha1((string) ($request->ip() ?: 'unknown')),
        );
    }

    /**
     * A guest identity a visitor can discard is not a bound one, so the address carries
     * the ceiling: it is not the client's to choose. One passage takes at most this many
     * counted plays an hour from one address, which carries a class of thirty behind a
     * shared gateway at ten counted rounds each. Every cache fault reads as over the
     * ceiling: the caller has already spent the play token, so a lost counter tick is
     * the cheap outcome and a thrown fault would cost the reader the score. The first
     * refusal of an address-hour is logged without the address, so a class the ceiling
     * truncates is visible without storing who it was; one the cooldown cut never
     * reaches this line.
     */
    private function withinAddressCeiling(Request $request, ReadingPassage $passage): bool
    {
        $key = 'reading:play:address:'.$passage->public_id.':'
            .sha1((string) ($request->ip() ?: 'unknown')).':'.now()->format('YmdH');

        try {
            Cache::add($key, 0, now()->addHour());

            $taken = Cache::increment($key);

            if (! is_int($taken)) {
                return false;
            }

            // An increment landing on an evicted key recreates it without the window's expiry.
            if ($taken === 1) {
                Cache::put($key, $taken, now()->addHour());
            }

            if ($taken === self::PLAY_CEILING_PER_ADDRESS_HOUR + 1) {
                Log::warning('reading.play_ceiling_reached', [
                    'passage' => (string) $passage->public_id,
                    'hour' => now()->format('YmdH'),
                    'ceiling' => self::PLAY_CEILING_PER_ADDRESS_HOUR,
                ]);
            }

            return $taken <= self::PLAY_CEILING_PER_ADDRESS_HOUR;
        } catch (Throwable) {
            return false;
        }
    }

    public function history(Request $request, string $locale): View
    {
        return view('pages.games.speed-reading-history', [
            'title' => __('speed_reading.history_title'),
            'probes' => $this->passages->history($request->user()),
            'locale' => $locale,
            // The flag gates the marker, never the page: these rows pre-date the feature
            // and a reader's whole history would otherwise disappear on the day it ships.
            'readAloudMarker' => (bool) config('speech.enabled'),
        ]);
    }

    public function destroyProbe(Request $request, string $locale, string $probe): RedirectResponse
    {
        $user = $request->user();

        $this->passages->deleteProbe($user, $probe);

        $page = min(QueryParam::int($request, 'page'), $this->passages->history($user)->lastPage());

        return redirect()
            ->route('games.speed-reading.history', ['locale' => $locale, ...($page > 1 ? ['page' => $page] : [])])
            ->with('status', __('speed_reading.messages.reading_deleted'));
    }

    public function create(Request $request, string $locale): View
    {
        return view('pages.games.speed-reading-form', [
            'title' => __('speed_reading.create_title'),
            'passage' => null,
            'locale' => $locale,
            'action' => route('games.speed-reading.store', ['locale' => $locale]),
            'generateUrl' => route('api.reading.passages.generate', [], false),
            'attemptStatusUrlTemplate' => route('api.materials.attempts.show', ['attempt' => '__ATTEMPT__'], false),
            'coverUrl' => null,
            'gradeVocabulary' => $this->passages->gradeVocabulary($locale),
        ]);
    }

    public function store(StoreReadingPassageRequest $request, string $locale): RedirectResponse
    {
        try {
            $passage = $this->passages->create($request->user(), $request->validated() + [
                'cover_image' => $request->file('cover_image'),
            ]);
        } catch (CdnMediaRefused $exception) {
            return back()->withInput()->withErrors(['cover_image' => $exception->userMessage()]);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withInput()->withErrors(['cover_image' => __('uploads.image_unavailable')]);
        }

        return redirect()
            ->route('games.speed-reading.play', ['locale' => $locale, 'passage' => $passage->public_id])
            ->with('status', __('speed_reading.messages.passage_saved'));
    }

    public function edit(Request $request, string $locale, ReadingPassage $passage): View
    {
        abort_unless($passage->isEditableBy($request->user()), 404);

        return view('pages.games.speed-reading-form', [
            'title' => __('speed_reading.edit_title'),
            'passage' => $passage,
            'locale' => $locale,
            'action' => route('games.speed-reading.update', ['locale' => $locale, 'passage' => $passage->public_id]),
            'generateUrl' => route('api.reading.passages.generate', [], false),
            'attemptStatusUrlTemplate' => route('api.materials.attempts.show', ['attempt' => '__ATTEMPT__'], false),
            'coverUrl' => $this->passages->coverUrl($passage, $locale),
            'storedRevision' => $this->passages->revision($passage),
            'gradeVocabulary' => $this->passages->gradeVocabulary($locale),
        ]);
    }

    public function update(StoreReadingPassageRequest $request, string $locale, ReadingPassage $passage): RedirectResponse
    {
        abort_unless($passage->isEditableBy($request->user()), 404);

        try {
            $this->passages->update($passage, $request->user(), $request->validated() + [
                'cover_image' => $request->file('cover_image'),
            ]);
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (CdnMediaRefused $exception) {
            return back()->withInput()->withErrors(['cover_image' => $exception->userMessage()]);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withInput()->withErrors(['cover_image' => __('uploads.image_unavailable')]);
        }

        return redirect()
            ->route('games.speed-reading.play', ['locale' => $locale, 'passage' => $passage->public_id])
            ->with('status', __('speed_reading.messages.passage_saved'));
    }

    public function destroy(Request $request, string $locale, ReadingPassage $passage): RedirectResponse
    {
        abort_unless($passage->isEditableBy($request->user()), 404);

        $this->passages->delete($passage);

        $query = collect($request->only(['tab', 'page', 'q', 'language', 'grade']))
            ->filter(fn ($value): bool => is_scalar($value) && trim((string) $value) !== '')
            ->map(fn ($value): string => (string) $value)
            ->all();

        return redirect()
            ->route('games.speed-reading.hub', ['locale' => $locale, ...$query])
            ->with('status', __('speed_reading.messages.passage_deleted'));
    }

    public function coverImage(Request $request, string $locale, ReadingPassage $passage): StreamedResponse|RedirectResponse
    {
        abort_unless($passage->isReadableBy($request->user()), 404);

        $passage->loadMissing('coverMedia');
        $media = $passage->coverMedia;

        abort_unless($media !== null, 404);

        $cacheControl = $passage->isPublic()
            ? 'public, max-age=86400, immutable'
            : 'private, max-age=3600';

        if (MediaAssetUrl::isCdnBacked($media)) {
            $url = MediaAssetUrl::cdnPreviewUrl($media);

            abort_unless($url !== null, 404);

            return redirect()->away($url, 302, [
                'Cache-Control' => $cacheControl,
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $disk = Storage::disk($media->disk ?? 'local');

        abort_unless($disk->exists($media->path), 404);

        return $disk->response($media->path, null, ['Cache-Control' => $cacheControl]);
    }
}
