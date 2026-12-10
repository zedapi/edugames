<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reading\GenerateReadingPassageRequest;
use App\Models\AiMaterialAttempt;
use App\Services\Materials\AiGenerationAdmission;
use App\Services\Materials\AiGenerationConfig;
use App\Services\Materials\AiGenerationGate;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Throwable;

class ReadingPassageController extends Controller
{
    public function __construct(
        private readonly AiGenerationAdmission $admission,
    ) {}

    public function __invoke(GenerateReadingPassageRequest $request): JsonResponse
    {
        $input = $request->validated();

        if (AiGenerationGate::decide(AiMaterialAttempt::KIND_READING, $input) !== AiGenerationGate::DECISION_QUEUE) {
            return ApiResponse::error('ai_not_configured', 'materials.errors.ai_not_configured', 422);
        }

        try {
            $result = $this->admission->admit(
                $request->user(),
                AiMaterialAttempt::KIND_READING,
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
        } catch (Throwable $exception) {
            report($exception);

            return ApiResponse::error('ai_dispatch_failed', 'materials.errors.ai_dispatch_failed', 503);
        }

        if ($result->wasRefused()) {
            return ApiResponse::error('ai_refused', 'materials.errors.ai_dispatch_failed', $result->status, data: [
                'message' => (string) $result->message,
            ]);
        }

        $attempt = $result->attempt;

        return ApiResponse::success('reading_passage_queued', 'materials.messages.generation_started', [
            'attempt_id' => $attempt->public_id,
            'poll_url' => route('api.materials.attempts.show', ['attempt' => $attempt->public_id], false),
            'poll_interval_ms' => AiGenerationConfig::pollIntervalMs(),
            'max_wait_ms' => AiGenerationConfig::maxWaitSeconds() * 1000,
            'timeout_message' => (string) __('materials.errors.ai_wait_ended'),
            'usage' => $result->usage,
        ], 202);
    }
}
