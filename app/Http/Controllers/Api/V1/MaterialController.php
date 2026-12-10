<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\MaterialGenerationException;
use App\Exceptions\MaterialLimitException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Materials\BulkSavedMaterialsRequest;
use App\Http\Requests\Materials\ExportSavedMaterialsRequest;
use App\Http\Requests\Materials\GenerateCrosswordRequest;
use App\Http\Requests\Materials\GenerateMathCrosswordRequest;
use App\Http\Requests\Materials\GenerateTopicRequest;
use App\Http\Requests\Materials\GenerateWorksheetRequest;
use App\Http\Requests\Materials\IndexSavedMaterialsRequest;
use App\Http\Requests\Materials\StoreEducationTopicRequest;
use App\Http\Requests\Materials\StoreMaterialRequest;
use App\Http\Requests\Materials\UpdateSavedMaterialRequest;
use App\Models\AiMaterialAttempt;
use App\Models\ReadingPassage;
use App\Models\SavedItem;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Audit\UserAuditLogService;
use App\Services\Materials\AiGenerationAdmission;
use App\Services\Materials\AiGenerationAdmissionResult;
use App\Services\Materials\AiGenerationConfig;
use App\Services\Materials\AiGenerationGate;
use App\Services\Materials\AiMaterialAttemptState;
use App\Services\Materials\CrosswordGeneratorService;
use App\Services\Materials\CrosswordUsageService;
use App\Services\Materials\EducationCatalogService;
use App\Services\Materials\MaterialUsageService;
use App\Services\Materials\MathCrosswordGeneratorService;
use App\Services\Materials\PresentationAllowance;
use App\Services\Materials\SavedMaterialService;
use App\Services\Materials\TopicGeneratorService;
use App\Services\Materials\WorksheetGeneratorService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class MaterialController extends Controller
{
    public function __construct(
        private readonly CrosswordGeneratorService $crosswords,
        private readonly CrosswordUsageService $usage,
        private readonly SavedMaterialService $savedMaterials,
        private readonly WorksheetGeneratorService $worksheets,
        private readonly MathCrosswordGeneratorService $mathCrosswords,
        private readonly TopicGeneratorService $topics,
        private readonly MaterialUsageService $materialUsage,
        private readonly EducationCatalogService $catalog,
        private readonly DailyAnalyticsService $analytics,
        private readonly UserAuditLogService $audit,
        private readonly AiMaterialAttemptState $aiAttemptState,
        private readonly AiGenerationAdmission $admission,
    ) {}

    public function index(IndexSavedMaterialsRequest $request): JsonResponse
    {
        return $this->success($this->savedMaterials->dashboard($request->user(), $request->validated()));
    }

    public function show(Request $request, SavedItem $savedItem): JsonResponse
    {
        $record = $this->savedMaterials->findForUser($request->user(), $savedItem);

        return $this->success([
            'data' => $this->savedMaterials->mapDetail($record),
        ]);
    }

    public function store(StoreMaterialRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $existing = null;
        if (! empty($validated['saved_id'])) {
            $existing = SavedItem::query()
                ->whereKey((int) $validated['saved_id'])
                ->where('user_id', $request->user()->getKey())
                ->where('item_type', $validated['item_type'])
                ->first();
        }
        if (! $existing && ! empty($validated['saved_uuid'])) {
            $existing = SavedItem::query()
                ->where('uuid', $validated['saved_uuid'])
                ->where('user_id', $request->user()->getKey())
                ->where('item_type', $validated['item_type'])
                ->first();
        }

        $isUpdate = $existing instanceof SavedItem;
        $feature = $this->materialUsage->featureKeyForItemType((string) $validated['item_type']);
        $usageReserved = false;

        try {
            if (! $isUpdate) {
                $this->materialUsage->consume($request->user(), $feature);
                $usageReserved = true;
            }

            $saved = $this->savedMaterials->save(
                $request->user(),
                $validated['item_type'],
                (string) ($validated['title'] ?? ''),
                $validated['payload'],
                $existing,
                [
                    'visibility' => $validated['visibility'] ?? null,
                    'status' => $validated['status'] ?? null,
                    'folder' => $validated['folder'] ?? null,
                    'tags' => $validated['tags'] ?? [],
                ],
            );
        } catch (ValidationException $exception) {
            if ($usageReserved) {
                $this->materialUsage->rollback($request->user(), $feature);
            }

            throw $exception;
        } catch (MaterialLimitException $exception) {
            if ($usageReserved) {
                $this->materialUsage->rollback($request->user(), $feature);
            }

            return $this->error($exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            if ($usageReserved) {
                $this->materialUsage->rollback($request->user(), $feature);
            }

            report($exception);

            return $this->error(__('materials.errors.unexpected'), 500);
        }

        $this->audit->recordAction(
            $request->user(),
            $isUpdate ? 'material.saved.updated' : 'material.saved.created',
            $request,
            $this->savedMaterialAuditMetadata($saved),
        );

        return $this->success([
            'message' => __('materials.messages.saved'),
            'data' => $this->savedMaterials->mapSummary($saved),
            'view_url' => $this->savedMaterials->viewUrl($saved),
        ]);
    }

    public function destroy(Request $request, SavedItem $savedItem): JsonResponse
    {
        $record = $this->savedMaterials->findForUser($request->user(), $savedItem);
        $this->savedMaterials->delete($request->user(), $savedItem);
        $this->audit->recordAction($request->user(), 'material.saved.deleted', $request, $this->savedMaterialAuditMetadata($record));

        return $this->success([
            'message' => __('materials.messages.deleted'),
        ]);
    }

    public function update(UpdateSavedMaterialRequest $request, SavedItem $savedItem): JsonResponse
    {
        $validated = $request->validated();
        $saved = $this->savedMaterials->update($request->user(), $savedItem, $validated);
        $this->audit->recordAction($request->user(), 'material.saved.updated', $request, $this->savedMaterialAuditMetadata($saved));

        $message = array_key_exists('title', $validated) && ! array_key_exists('visibility', $validated)
            ? __('materials.saved_manager.messages.title_updated')
            : (array_key_exists('visibility', $validated) && ! array_key_exists('title', $validated)
                ? __('materials.saved_manager.messages.visibility_updated')
                : __('materials.messages.saved'));

        return $this->success([
            'message' => $message,
            'data' => $this->savedMaterials->mapMutationDelta($saved),
        ]);
    }

    public function shareLink(Request $request, SavedItem $savedItem): JsonResponse
    {
        $share = $this->savedMaterials->shareLink($request->user(), $savedItem, app()->getLocale());

        return $this->success([
            'message' => __('materials.saved_manager.messages.share_ready', ['date' => $share['expires_at_label']]),
            'data' => $share,
        ]);
    }

    public function bulk(BulkSavedMaterialsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $result = $this->savedMaterials->bulkAction(
                $request->user(),
                (string) $validated['action'],
                [
                    'scope' => $validated['selection_scope'] ?? 'items',
                    'uuids' => $validated['uuids'] ?? [],
                    'filters' => $validated['filters'] ?? [],
                ],
                [
                    'folder' => $validated['folder'] ?? null,
                    'tags' => $validated['tags'] ?? [],
                ],
            );
        } catch (MaterialLimitException $exception) {
            return $this->error($exception->getMessage(), 422);
        }

        $this->audit->recordAction($request->user(), 'material.saved.bulk', $request, [
            'entity_type' => 'saved_item',
            'bulk_action' => (string) $validated['action'],
            'affected_count' => (int) $result['affected'],
        ]);

        return $this->success([
            'message' => $result['message'],
            'affected' => $result['affected'],
        ]);
    }

    public function export(ExportSavedMaterialsRequest $request)
    {
        $validated = $request->validated();
        $export = $this->savedMaterials->export(
            $request->user(),
            [
                'scope' => $validated['selection_scope'] ?? 'items',
                'uuids' => $validated['uuids'] ?? [],
                'filters' => $validated['filters'] ?? [],
            ],
        );

        $filename = 'edugames-saved-materials-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'.json';

        return response()->streamDownload(function () use ($export): void {
            echo json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }, $filename, [
            'Content-Type' => 'application/json; charset=UTF-8',
        ]);
    }

    public function generateCrossword(GenerateCrosswordRequest $request): JsonResponse
    {
        $validated = $request->validated();

        // A grid the teacher's own words already fill never reaches the provider, so it
        // answers in milliseconds and a queue round trip would only add a waiting state.
        if (AiGenerationGate::decide(AiMaterialAttempt::KIND_CROSSWORD, $validated) === AiGenerationGate::DECISION_SYNCHRONOUS) {
            return $this->generateWithUsage($request, 'crossword', function () use ($request, $validated): array {
                $crossword = $this->crosswords->generate(
                    (string) $validated['topic'],
                    (int) $validated['word_count'],
                    $validated['custom_words'] ?? [],
                );

                $saved = null;
                $viewUrl = null;

                if ($request->boolean('save_generated')) {
                    $savedRecord = $this->savedMaterials->save(
                        $request->user(),
                        'crossword',
                        (string) data_get($crossword, 'metadata.topic', $validated['topic']),
                        [
                            'version' => 3,
                            'builder' => [
                                'topic' => (string) $validated['topic'],
                                'word_count' => (int) $validated['word_count'],
                                'custom_words' => $validated['custom_words'] ?? [],
                            ],
                            'data' => $crossword,
                        ],
                    );
                    $saved = $this->savedMaterials->mapSummary($savedRecord);
                    $viewUrl = $this->savedMaterials->viewUrl($savedRecord);
                    $this->audit->recordAction(
                        $request->user(),
                        'material.saved.created',
                        $request,
                        $this->savedMaterialAuditMetadata($savedRecord),
                    );
                }

                return ['material' => $crossword, 'saved' => $saved, 'view_url' => $viewUrl];
            });
        }

        return $this->queueGeneration($request, AiMaterialAttempt::KIND_CROSSWORD, $validated);
    }

    public function generateWorksheet(GenerateWorksheetRequest $request): JsonResponse
    {
        return $this->generateWithUsage($request, 'worksheet', function () use ($request): array {
            $data = $this->worksheets->generate($request->validated());

            if (! $request->boolean('save_generated')) {
                return $data;
            }

            $saved = $this->savedMaterials->save(
                $request->user(),
                'worksheet',
                (string) data_get($data, 'metadata.topic', __('materials.worksheet_title')),
                ['version' => 1, 'data' => $data],
            );
            $this->audit->recordAction(
                $request->user(),
                'material.saved.created',
                $request,
                $this->savedMaterialAuditMetadata($saved),
            );

            return [
                'material' => $data,
                'saved' => $this->savedMaterials->mapSummary($saved),
                'view_url' => $this->savedMaterials->viewUrl($saved),
            ];
        });
    }

    public function generateMathCrossword(GenerateMathCrosswordRequest $request): JsonResponse
    {
        return $this->generateWithUsage($request, 'math_crossword', function () use ($request): array {
            $data = $this->mathCrosswords->generate($request->validated());

            if (! $request->boolean('save_generated')) {
                return $data;
            }

            $saved = $this->savedMaterials->save(
                $request->user(),
                'math-crossword',
                (string) data_get($data, 'metadata.topic', __('materials.math_crossword_title')),
                [
                    'version' => 1,
                    'builder' => $request->validated(),
                    'data' => $data,
                ],
            );
            $this->audit->recordAction(
                $request->user(),
                'material.saved.created',
                $request,
                $this->savedMaterialAuditMetadata($saved),
            );

            return [
                'material' => $data,
                'saved' => $this->savedMaterials->mapSummary($saved),
                'view_url' => $this->savedMaterials->viewUrl($saved),
            ];
        });
    }

    public function generateTopic(GenerateTopicRequest $request): JsonResponse
    {
        // Without a provider key the topic generator answers locally in milliseconds; a
        // queue round trip would only add a waiting state to work that costs nothing.
        if (AiGenerationGate::decide(AiMaterialAttempt::KIND_TOPIC) === AiGenerationGate::DECISION_SYNCHRONOUS) {
            return $this->generateWithUsage($request, 'topic', function () use ($request): array {
                $data = $this->topics->generate($request->validated());
                $saved = $this->savedMaterials->save(
                    $request->user(),
                    'topic',
                    (string) data_get($data, 'metadata.topic', data_get($data, 'config.topic_name', '')),
                    ['version' => 1, 'data' => $data],
                );
                $this->audit->recordAction(
                    $request->user(),
                    'material.saved.created',
                    $request,
                    $this->savedMaterialAuditMetadata($saved),
                );

                return [
                    'material' => $data,
                    'saved' => $this->savedMaterials->mapSummary($saved),
                    'view_url' => $this->savedMaterials->viewUrl($saved),
                ];
            });
        }

        return $this->queueGeneration($request, AiMaterialAttempt::KIND_TOPIC, $request->validated());
    }

    public function attemptStatus(Request $request, AiMaterialAttempt $attempt): JsonResponse
    {
        // 404, never 403: a 403 would confirm that someone else's attempt id exists.
        abort_unless((int) $attempt->user_id === (int) $request->user()->getAuthIdentifier(), 404);

        if ($attempt->kind === AiMaterialAttempt::KIND_READING) {
            return $this->readingAttemptStatus($request, $attempt);
        }

        $saved = $attempt->status === AiMaterialAttempt::STATUS_COMPLETED ? $attempt->savedItem : null;

        // A completed attempt whose saved material was deleted has no payload to return any
        // more, so it reads as a finished attempt with nothing to show rather than a success
        // the page would navigate on.
        $status = $attempt->status === AiMaterialAttempt::STATUS_COMPLETED && ! $saved instanceof SavedItem
            ? AiMaterialAttempt::STATUS_SUPERSEDED
            : $attempt->status;

        $payload = [
            'status' => $status,
            'attempt_id' => $attempt->public_id,
            'poll_interval_ms' => AiGenerationConfig::pollIntervalMs(),
            'max_wait_ms' => AiGenerationConfig::maxWaitSeconds() * 1000,
            'timeout_message' => __('materials.errors.ai_wait_ended'),
        ];

        if ($saved instanceof SavedItem) {
            return $this->success(array_merge($payload, [
                'message' => __('materials.messages.generated'),
                'data' => data_get((array) $saved->payload, 'data'),
                'usage' => $this->usageSnapshot($request, $attempt->kind),
                'saved' => $this->savedMaterials->mapSummary($saved),
                'view_url' => $this->savedMaterials->viewUrl($saved),
            ]));
        }

        // A generation that finished and was paid for is never reported as a timeout to retry.
        if ($attempt->status === AiMaterialAttempt::STATUS_COMPLETED) {
            return $this->success(array_merge($payload, [
                'message' => __('materials.errors.ai_material_removed'),
                'usage' => $this->usageSnapshot($request, $attempt->kind),
            ]));
        }

        if ($attempt->isTerminal()) {
            return $this->success(array_merge($payload, [
                'message' => $attempt->error_message ?: (string) __('materials.errors.ai_timeout'),
                'usage' => $this->usageSnapshot($request, $attempt->kind),
            ]));
        }

        return $this->success(array_merge($payload, ['message' => __('materials.messages.generation_waiting')]));
    }

    private function readingAttemptStatus(Request $request, AiMaterialAttempt $attempt): JsonResponse
    {
        $payload = [
            'status' => $attempt->status,
            'attempt_id' => $attempt->public_id,
            'poll_interval_ms' => AiGenerationConfig::pollIntervalMs(),
            'max_wait_ms' => AiGenerationConfig::maxWaitSeconds() * 1000,
            'timeout_message' => __('materials.errors.ai_wait_ended'),
        ];

        if ($attempt->status === AiMaterialAttempt::STATUS_COMPLETED) {
            $passage = ReadingPassage::query()
                ->where('ai_material_attempt_id', $attempt->getKey())
                ->where('user_id', $attempt->user_id)
                ->first();

            if (! $passage instanceof ReadingPassage) {
                return $this->success(array_merge($payload, [
                    'status' => AiMaterialAttempt::STATUS_SUPERSEDED,
                    'message' => __('materials.errors.ai_material_removed'),
                ]));
            }

            return $this->success(array_merge($payload, [
                'message' => __('materials.messages.generated'),
                'passage' => [
                    'public_id' => $passage->public_id,
                    'title' => $passage->title,
                    'body' => $passage->body,
                    'language' => $passage->language,
                    'grade_label' => $passage->grade_label,
                    'word_count' => $passage->word_count,
                ],
                'view_url' => route('games.speed-reading.play', [
                    'locale' => app()->getLocale(),
                    'passage' => $passage->public_id,
                ], false),
                'edit_url' => route('games.speed-reading.edit', [
                    'locale' => app()->getLocale(),
                    'passage' => $passage->public_id,
                ], false),
            ]));
        }

        if ($attempt->isTerminal()) {
            return $this->success(array_merge($payload, [
                'message' => $attempt->error_message ?: (string) __('materials.errors.ai_timeout'),
            ]));
        }

        return $this->success(array_merge($payload, ['message' => __('materials.messages.generation_waiting')]));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function queueGeneration(Request $request, string $kind, array $input): JsonResponse
    {
        try {
            if (AiGenerationGate::decide($kind, $input) !== AiGenerationGate::DECISION_QUEUE) {
                return $this->error(__('materials.errors.ai_not_configured'), 422);
            }

            $result = $this->dispatchGeneration($request, $kind, $input);
        } catch (Throwable $exception) {
            // A generation that cannot be accepted answers 503 and never 202, whatever the
            // infrastructure did; the exception is still reported so it is not swallowed.
            report($exception);

            return $this->error(__('materials.errors.ai_dispatch_failed'), 503);
        }

        if ($result->wasRefused()) {
            return $this->error((string) $result->message, $result->status);
        }

        $attempt = $result->attempt;

        return $this->success([
            'status' => AiMaterialAttempt::STATUS_QUEUED,
            'attempt_id' => $attempt->public_id,
            'channel' => 'materials.attempt.'.$attempt->public_id,
            'poll_url' => route('api.materials.attempts.show', ['attempt' => $attempt->public_id], false),
            'poll_interval_ms' => AiGenerationConfig::pollIntervalMs(),
            'max_wait_ms' => AiGenerationConfig::maxWaitSeconds() * 1000,
            'timeout_message' => __('materials.errors.ai_wait_ended'),
            'usage' => $result->usage,
            'message' => __('materials.messages.generation_started'),
        ], 202);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function dispatchGeneration(Request $request, string $kind, array $input): AiGenerationAdmissionResult
    {
        return $this->admission->admit(
            $request->user(),
            $kind,
            app()->getLocale(),
            $input,
            [
                'ip' => (string) $request->ip(),
                'user_agent' => (string) $request->userAgent(),
                'route_name' => (string) $request->route()?->getName(),
                'method' => $request->method(),
                'path' => '/'.trim($request->path(), '/'),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function usageSnapshot(Request $request, string $kind): array
    {
        return match ($kind) {
            AiMaterialAttempt::KIND_PRESENTATION => $this->materialUsage->snapshot($request->user(), PresentationAllowance::FEATURE),
            AiMaterialAttempt::KIND_TOPIC => $this->materialUsage->snapshot($request->user(), 'topic'),
            default => $this->usage->snapshot($request->user()),
        };
    }

    public function educationCatalog(Request $request): JsonResponse
    {
        return $this->success([
            'data' => $this->catalog->catalog(app()->getLocale(), $request->user()),
        ]);
    }

    public function storeEducationTopic(StoreEducationTopicRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_CONTENT_SAVE,
            $request->user(),
            'education-topic',
        );

        $topic = $this->catalog->createTopic($validated, (string) ($validated['locale'] ?? app()->getLocale()), $request->user());
        $this->audit->recordAction($request->user(), 'material.education_topic.created', $request, [
            'entity_type' => 'education_user_topic',
            'entity_id' => $topic['id'] ?? null,
        ]);

        return $this->success([
            'message' => __('materials.messages.topic_added'),
            'data' => $topic,
        ]);
    }

    private function generateWithUsage(Request $request, string $feature, callable $callback): JsonResponse
    {
        $this->aiAttemptState->reset();
        $usageReserved = false;

        try {
            $usage = $this->materialUsage->consume($request->user(), $feature);
            $usageReserved = true;
            $data = $callback();
            $responseData = $data['material'] ?? $data;
            $this->analytics->recordUserEvent(
                DailyAnalyticsService::EVENT_MATERIAL_GENERATE,
                $request->user(),
                $feature,
            );

            return $this->success([
                'message' => __('materials.messages.generated'),
                'data' => $responseData,
                'usage' => $usage,
                'saved' => $data['saved'] ?? null,
                'view_url' => $data['view_url'] ?? null,
            ]);
        } catch (ValidationException $exception) {
            if ($usageReserved && $this->shouldRollbackAiUsage($feature)) {
                $this->materialUsage->rollback($request->user(), $feature);
            }

            throw $exception;
        } catch (QueryException $exception) {
            if ($usageReserved && $this->shouldRollbackAiUsage($feature)) {
                $this->materialUsage->rollback($request->user(), $feature);
            }

            report($exception);

            return $this->error(__('materials.errors.unexpected'), 500);
        } catch (MaterialGenerationException|MaterialLimitException $exception) {
            if ($usageReserved && $this->shouldRollbackAiUsage($feature)) {
                $this->materialUsage->rollback($request->user(), $feature);
            }

            return $this->error($exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            if ($usageReserved && $this->shouldRollbackAiUsage($feature)) {
                $this->materialUsage->rollback($request->user(), $feature);
            }

            report($exception);

            return $this->error(__('materials.errors.unexpected'), 500);
        }
    }

    private function shouldRollbackAiUsage(string $feature): bool
    {
        logger()->info('materials.ai.quota_refunded', [
            'feature' => $feature,
            'user_id' => optional(request()->user())->getAuthIdentifier(),
            'provider_dispatched' => $this->aiAttemptState->providerRequestDispatched(),
            'provider_answered' => $this->aiAttemptState->providerResponseReceived(),
            'provider_incomplete' => $this->aiAttemptState->providerResponseIncomplete(),
        ]);

        return true;
    }

    private function success(array $payload = [], int $status = 200): JsonResponse
    {
        return response()->json(['success' => true] + $payload, $status);
    }

    private function error(string $message, int $status, array $payload = []): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message] + $payload, $status);
    }

    private function savedMaterialAuditMetadata(SavedItem $item): array
    {
        return [
            'entity_type' => 'saved_item',
            'entity_id' => $item->getKey(),
            'uuid' => $item->uuid,
            'item_type' => $item->item_type,
            'visibility' => $item->visibility,
            'status' => $item->status,
        ];
    }
}
