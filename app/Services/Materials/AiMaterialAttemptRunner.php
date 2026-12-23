<?php

namespace App\Services\Materials;

use App\Events\AiMaterialAttemptUpdated;
use App\Exceptions\AiAttemptFenceLostException;
use App\Exceptions\MaterialGenerationException;
use App\Exceptions\MaterialLimitException;
use App\Exceptions\PresentationUpstreamException;
use App\Models\AiMaterialAttempt;
use App\Models\ReadingPassage;
use App\Models\SavedItem;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Audit\UserAuditLogService;
use App\Services\Presentation\PresentationDeckGenerator;
use App\Services\Reading\ReadingPassageGenerator;
use App\Services\Reading\ReadingPassageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AiMaterialAttemptRunner
{
    public function __construct(
        private readonly CrosswordGeneratorService $crosswords,
        private readonly TopicGeneratorService $topics,
        private readonly SavedMaterialService $savedMaterials,
        private readonly MaterialUsageService $materialUsage,
        private readonly UserAuditLogService $audit,
        private readonly DailyAnalyticsService $analytics,
        private readonly AiGenerationMeter $meter,
        private readonly AiMaterialAttemptState $attemptState,
        private readonly PresentationDeckGenerator $presentations,
        private readonly ReadingPassageGenerator $readingPassages,
        private readonly ReadingPassageService $readingPassageService,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     */
    public function run(int $attemptId, array $input, array $context): void
    {
        $token = (string) Str::uuid();

        if (! $this->claim($attemptId, $token)) {
            return;
        }

        $attempt = AiMaterialAttempt::query()->find($attemptId);

        if (! $attempt instanceof AiMaterialAttempt) {
            return;
        }

        Log::info('materials.ai.attempt_claimed', [
            'attempt_id' => $attempt->public_id,
            'user_id' => $attempt->user_id,
            'kind' => $attempt->kind,
        ]);

        $previousLocale = App::getLocale();
        App::setLocale($attempt->locale);

        try {
            $this->execute($attempt, $token, $input, $context);
        } catch (Throwable $exception) {
            Log::error('materials.ai.attempt_error', [
                'attempt_id' => $attempt->public_id,
                'user_id' => $attempt->user_id,
                'error' => $exception::class,
            ]);
            $this->fail($attempt, $token, 'internal_error', __('materials.errors.unexpected'));
        } finally {
            App::setLocale($previousLocale);
        }
    }

    /**
     * Laravel's failed() hook. Fenced on a non-terminal status, so a premature delivery
     * cannot overwrite a completed row or refund a second time.
     */
    public function failedJob(int $attemptId): void
    {
        // Only the identifier is cleared. `reset()` would also drop the provider flags that
        // `refund()` logs, and on this path they are the ones `execute()` just wrote.
        $this->attemptState->setAttemptId(null);
        $attempt = AiMaterialAttempt::query()->find($attemptId);

        if ($attempt instanceof AiMaterialAttempt) {
            $this->withLocale($attempt, fn () => $this->terminate(
                $attempt,
                null,
                AiMaterialAttempt::STATUS_FAILED,
                'job_failed',
                __('materials.errors.ai_timeout'),
            ));
        }
    }

    /**
     * The sweeper is age-based, and a job can be claimed long after it was accepted, so a
     * row older than max_wait may still be held by a live worker. Only a queued row or an
     * expired lease is swept, or the sweep refunds a generation about to be delivered.
     */
    public function timedOut(int $attemptId): void
    {
        $this->attemptState->setAttemptId(null);
        $attempt = AiMaterialAttempt::query()->find($attemptId);

        if ($attempt instanceof AiMaterialAttempt) {
            $this->withLocale($attempt, fn () => $this->terminate(
                $attempt,
                null,
                AiMaterialAttempt::STATUS_FAILED,
                'timeout_sweeper',
                __('materials.errors.ai_timeout'),
                true,
            ));
        }
    }

    /**
     * Every message this class stores is read back by the teacher who asked for the
     * generation, not by the worker's default locale.
     */
    private function withLocale(AiMaterialAttempt $attempt, callable $work): void
    {
        $previous = App::getLocale();
        App::setLocale($attempt->locale);

        try {
            $work();
        } finally {
            App::setLocale($previous);
        }
    }

    private function claim(int $attemptId, string $token): bool
    {
        $now = now();

        return DB::table('ai_material_attempts')
            ->where('id', $attemptId)
            ->where(fn ($query) => $query
                ->where('status', AiMaterialAttempt::STATUS_QUEUED)
                ->orWhere(fn ($expired) => $expired
                    ->where('status', AiMaterialAttempt::STATUS_RUNNING)
                    ->where('lease_expires_at', '<', $now)
                    // A re-delivered or operator-retried attempt whose provider call was
                    // already paid for is never re-claimed; the sweep resolves the row.
                    ->whereNull('meter_spent_at')))
            ->update([
                // Changed-rows fence: the fresh lease token is what MySQL counts here.
                'status' => AiMaterialAttempt::STATUS_RUNNING,
                'lease_token' => $token,
                'lease_expires_at' => $now->copy()->addSeconds(AiGenerationConfig::leaseSeconds()),
                'started_at' => $now,
                'updated_at' => $now,
            ]) === 1;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     */
    private function execute(AiMaterialAttempt $attempt, string $token, array $input, array $context): void
    {
        $user = User::query()->find($attempt->user_id);

        if (! $user instanceof User) {
            $this->supersede($attempt, $token, 'user_gone');

            return;
        }

        if (! AiGenerationConfig::timingChainIsValid()) {
            $this->fail($attempt, $token, 'config_invalid', __('materials.errors.ai_not_configured'));

            return;
        }

        // OD-6: work not yet past the provider dispatch is cancelled when the switch goes
        // off or the day fills, with the quota refunded and no meter spent.
        if (AiGenerationGate::decide($attempt->kind, $input) !== AiGenerationGate::DECISION_QUEUE) {
            $this->supersede($attempt, $token, 'generation_disabled');

            return;
        }

        if ($this->meter->accountSpent($attempt->user_id) >= AiGenerationMeter::accountLimit()) {
            $this->supersede($attempt, $token, 'account_day_spent', __('materials.errors.daily_ai_limit_reached'));

            return;
        }

        if ($this->meter->platformSpent() >= AiGenerationMeter::platformLimit()) {
            $this->supersede($attempt, $token, 'platform_day_spent');

            return;
        }

        $this->attemptState->reset();
        $this->attemptState->setAttemptId($attempt->public_id);
        $restore = $this->bindCapturedRequest($context);

        try {
            // The provider call first, then the meter, then the material: a hard-killed
            // worker loses the spend anywhere between the provider's answer and this
            // line — decode, validation, and for crossword the whole word-merge and
            // grid build inside generateData().
            $data = $this->generateData($attempt, $input);
            $this->spendMeter($attempt);
            $generated = DB::transaction(function () use ($attempt, $token, $user, $data, $input, $context): SavedItem|ReadingPassage {
                $generated = $this->persist($attempt, $user, $data, $input, $context);
                $this->completeWith($attempt, $token, $generated);

                return $generated;
            });
        } catch (AiAttemptFenceLostException) {
            Log::warning('materials.ai.attempt_fence_lost', [
                'attempt_id' => $attempt->public_id,
                'user_id' => $attempt->user_id,
                'kind' => $attempt->kind,
            ]);

            return;
        } catch (PresentationUpstreamException $exception) {
            $this->spendMeter($attempt);
            $message = trim($exception->getMessage());
            $this->fail($attempt, $token, 'upstream_error', $message !== '' ? $message : (string) __('materials.errors.ai_failed'));

            return;
        } catch (ValidationException|MaterialGenerationException|MaterialLimitException $exception) {
            $this->spendMeter($attempt);
            $this->fail($attempt, $token, 'generation_refused', $this->refusalMessage($exception));

            return;
        } finally {
            $this->spendMeter($attempt);
            $restore();
        }

        $this->announceCompletion($attempt, $generated);
    }

    /**
     * The provider-reaching half. Nothing is persisted here, so the meter can be spent
     * between this and persist().
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function generateData(AiMaterialAttempt $attempt, array $input): array
    {
        if ($attempt->kind === AiMaterialAttempt::KIND_TOPIC) {
            return $this->topics->generate($input);
        }

        if ($attempt->kind === AiMaterialAttempt::KIND_READING) {
            return $this->readingPassages->generate($input);
        }

        if ($attempt->kind === AiMaterialAttempt::KIND_PRESENTATION) {
            require_once app_path('Services/Presentation/DeckEngine.php');

            try {
                $jobStartedAt = $attempt->started_at !== null
                    ? (float) $attempt->started_at->getTimestamp()
                    : microtime(true);

                return $this->presentations->generate($input, $jobStartedAt);
            } catch (\DeckValidationException $exception) {
                // The teacher reads the generic sentence; the refusal's own reason is the
                // only record of which rule the model broke.
                Log::warning('materials.presentation.deck_refused', [
                    'attempt_id' => $attempt->public_id,
                    'reason' => $exception->getMessage(),
                    'lang' => $input['lang'] ?? null,
                    'slide_count' => $input['slide_count'] ?? null,
                ]);

                throw new MaterialGenerationException((string) __('materials.errors.ai_failed'), previous: $exception);
            } catch (\DeckUpstreamException $exception) {
                throw new PresentationUpstreamException($exception->getMessage(), previous: $exception);
            }
        }

        return $this->crosswords->generate(
            (string) $input['topic'],
            (int) $input['word_count'],
            $input['custom_words'] ?? [],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     */
    private function persist(AiMaterialAttempt $attempt, User $user, array $data, array $input, array $context): SavedItem|ReadingPassage
    {
        if ($attempt->kind === AiMaterialAttempt::KIND_READING) {
            return $this->persistReadingPassage($attempt, $user, $data, $context);
        }

        if ($attempt->kind === AiMaterialAttempt::KIND_TOPIC) {
            $saved = $this->savedMaterials->save(
                $user,
                'topic',
                (string) data_get($data, 'metadata.topic', data_get($data, 'config.topic_name', '')),
                ['version' => 1, 'data' => $data],
            );
        } elseif ($attempt->kind === AiMaterialAttempt::KIND_PRESENTATION) {
            $saved = $this->savedMaterials->save(
                $user,
                'presentation',
                (string) ($data['title'] ?? ''),
                ['version' => 1, 'data' => $data],
                null,
                ['visibility' => 'private', 'status' => 'draft'],
            );
        } else {
            $saved = $this->savedMaterials->save(
                $user,
                'crossword',
                (string) data_get($data, 'metadata.topic', $input['topic'] ?? ''),
                [
                    'version' => 3,
                    'builder' => [
                        'topic' => (string) ($input['topic'] ?? ''),
                        'word_count' => (int) ($input['word_count'] ?? 0),
                        'custom_words' => $input['custom_words'] ?? [],
                    ],
                    'data' => $data,
                ],
            );
        }

        $this->audit->recordAction(
            $user,
            'material.saved.created',
            $this->capturedRequest($context),
            [
                'entity_type' => 'saved_item',
                'entity_id' => $saved->getKey(),
                'uuid' => $saved->uuid,
                'item_type' => $saved->item_type,
                'visibility' => $saved->visibility,
                'status' => $saved->status,
            ],
        );

        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_MATERIAL_GENERATE,
            $user,
            $attempt->kind,
        );

        return $saved;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $context
     */
    private function persistReadingPassage(AiMaterialAttempt $attempt, User $user, array $data, array $context): ReadingPassage
    {
        $passage = $this->readingPassageService->create($user, [
            'title' => (string) ($data['title'] ?? ''),
            'body' => (string) ($data['body'] ?? ''),
            'language' => $data['language'] ?? null,
            'grade_label' => $data['grade_label'] ?? null,
            'visibility' => ReadingPassage::VISIBILITY_PRIVATE,
            'source' => ReadingPassage::SOURCE_AI,
            'ai_material_attempt_id' => $attempt->getKey(),
        ]);

        $this->audit->recordAction(
            $user,
            'reading.passage.created',
            $this->capturedRequest($context),
            [
                'entity_type' => 'reading_passage',
                'entity_id' => $passage->getKey(),
                'uuid' => $passage->public_id,
                'visibility' => $passage->visibility,
                'source' => $passage->source,
            ],
        );

        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_MATERIAL_GENERATE,
            $user,
            $attempt->kind,
        );

        return $passage;
    }

    private function completeWith(AiMaterialAttempt $attempt, string $token, SavedItem|ReadingPassage $generated): void
    {
        $saved = $generated instanceof SavedItem ? $generated : null;

        $won = DB::table('ai_material_attempts')
            ->where('id', $attempt->getKey())
            ->where('status', AiMaterialAttempt::STATUS_RUNNING)
            ->where('lease_token', $token)
            ->update([
                // Changed-rows fence: the status transition is what MySQL counts here.
                'status' => AiMaterialAttempt::STATUS_COMPLETED,
                'saved_item_id' => $saved?->getKey(),
                // Releasing the teacher's one-in-flight slot is part of going terminal.
                'in_flight_owner' => null,
                'finished_at' => now(),
                'updated_at' => now(),
            ]) === 1;

        if (! $won) {
            throw new AiAttemptFenceLostException;
        }
    }

    private function announceCompletion(AiMaterialAttempt $attempt, SavedItem|ReadingPassage $generated): void
    {
        Log::info('materials.ai.attempt_completed', [
            'attempt_id' => $attempt->public_id,
            'user_id' => $attempt->user_id,
            'kind' => $attempt->kind,
            'saved_item_id' => $generated instanceof SavedItem ? $generated->getKey() : null,
            'reading_passage_id' => $generated instanceof ReadingPassage ? $generated->getKey() : null,
        ]);

        event(new AiMaterialAttemptUpdated($attempt->public_id, AiMaterialAttempt::STATUS_COMPLETED));
    }

    private function fail(AiMaterialAttempt $attempt, ?string $token, string $code, string $message): void
    {
        $this->terminate($attempt, $token, AiMaterialAttempt::STATUS_FAILED, $code, $message);
    }

    private function supersede(AiMaterialAttempt $attempt, string $token, string $reason, ?string $message = null): void
    {
        $this->terminate(
            $attempt,
            $token,
            AiMaterialAttempt::STATUS_SUPERSEDED,
            $reason,
            $message ?? (string) __('materials.errors.ai_not_configured'),
        );
    }

    /**
     * The refund is performed only by the writer that wins the fenced terminal transition,
     * inside its transaction, and is recorded on the row: failed() can fire while the
     * sweeper is already failing the same attempt, and two refunds are a free month.
     */
    private function terminate(
        AiMaterialAttempt $attempt,
        ?string $token,
        string $status,
        string $code,
        string $message,
        bool $requireExpiredLease = false,
    ): void {
        $refunded = DB::transaction(function () use ($attempt, $token, $status, $code, $message, $requireExpiredLease): bool {
            $query = DB::table('ai_material_attempts')->where('id', $attempt->getKey());
            $query = $token === null
                ? $query->whereIn('status', AiMaterialAttempt::IN_FLIGHT_STATUSES)
                : $query->where('status', AiMaterialAttempt::STATUS_RUNNING)->where('lease_token', $token);

            if ($requireExpiredLease) {
                $query = $query->where(fn ($held) => $held
                    ->whereNull('lease_expires_at')
                    ->orWhere('lease_expires_at', '<', now()));
            }

            // MySQL reports changed rows, not matched rows, so every fence here must write
            // a value the row cannot already hold; `status` always transitions.
            $won = $query->update([
                'status' => $status,
                $status === AiMaterialAttempt::STATUS_SUPERSEDED ? 'superseded_reason' : 'error_code' => mb_substr($code, 0, 32),
                'error_message' => mb_substr($message, 0, 255),
                'in_flight_owner' => null,
                'finished_at' => now(),
                'updated_at' => now(),
            ]) === 1;

            if (! $won) {
                return false;
            }

            $user = User::query()->withTrashed()->find($attempt->user_id);

            // Stamped only where a decrement actually happened, so no later reader takes
            // the column as proof of a refund that the plan or the feature made a no-op.
            if ($user instanceof User && $this->refund($user, $attempt)) {
                DB::table('ai_material_attempts')
                    ->where('id', $attempt->getKey())
                    ->whereNull('quota_refunded_at')
                    ->update(['quota_refunded_at' => now(), 'updated_at' => now()]);
            }

            return true;
        });

        if (! $refunded) {
            return;
        }

        Log::info($status === AiMaterialAttempt::STATUS_SUPERSEDED
            ? 'materials.ai.attempt_superseded'
            : 'materials.ai.attempt_failed', [
                'attempt_id' => $attempt->public_id,
                'user_id' => $attempt->user_id,
                'kind' => $attempt->kind,
                'code' => $code,
            ]);

        event(new AiMaterialAttemptUpdated($attempt->public_id, $status));
    }

    private function refusalMessage(Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            $first = collect($exception->errors())->flatten()->first();

            return is_string($first) && $first !== '' ? $first : __('materials.errors.unexpected');
        }

        $message = trim($exception->getMessage());

        return $message === '' ? __('materials.errors.unexpected') : $message;
    }

    private function refund(User $user, AiMaterialAttempt $attempt): bool
    {
        Log::info('materials.ai.quota_refunded', [
            'attempt_id' => $attempt->public_id,
            'user_id' => $user->getKey(),
            'feature' => $attempt->kind,
            'provider_dispatched' => $this->attemptState->providerRequestDispatched(),
            'provider_answered' => $this->attemptState->providerResponseReceived(),
            'provider_incomplete' => $this->attemptState->providerResponseIncomplete(),
        ]);

        return $this->materialUsage->refundAttempt($user, $attempt);
    }

    /**
     * Spent once per attempt, never once per provider call: the crossword generator calls
     * the provider again when its first key is refused, and that is one charge to the
     * teacher, not two.
     */
    private function spendMeter(AiMaterialAttempt $attempt): void
    {
        if (! $this->attemptState->providerRequestDispatched()) {
            return;
        }

        $spent = DB::table('ai_material_attempts')
            ->where('id', $attempt->getKey())
            ->whereNull('meter_spent_at')
            // Changed-rows fence: NULL to a timestamp is what MySQL counts here.
            ->update(['meter_spent_at' => now(), 'updated_at' => now()]) === 1;

        if ($spent) {
            $this->meter->spend($attempt->user_id);
        }
    }

    /**
     * The audit row and the analytics country are captured from the request today; a worker
     * has none, so the facts travel with the job and are rebound for the generation only.
     *
     * @param  array<string, mixed>  $context
     * @return callable(): void
     */
    private function bindCapturedRequest(array $context): callable
    {
        $previous = app()->bound('request') ? app('request') : null;
        app()->instance('request', $this->capturedRequest($context));

        return function () use ($previous): void {
            if ($previous instanceof Request) {
                app()->instance('request', $previous);

                return;
            }

            app()->forgetInstance('request');
        };
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function capturedRequest(array $context): Request
    {
        $request = Request::create(
            (string) ($context['path'] ?? '/'),
            (string) ($context['method'] ?? 'POST'),
            [],
            [],
            [],
            ['REMOTE_ADDR' => (string) ($context['ip'] ?? '127.0.0.1')],
        );
        $request->headers->set('User-Agent', (string) ($context['user_agent'] ?? ''));

        $routeName = (string) ($context['route_name'] ?? '');
        $route = $routeName === '' ? null : Route::getRoutes()->getByName($routeName);

        if ($route !== null) {
            $request->setRouteResolver(fn () => $route);
        }

        return $request;
    }
}
