<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AiMaterialAttempt;
use App\Services\Materials\AiGenerationAdmission;
use App\Services\Materials\AiGenerationConfig;
use App\Services\Materials\AiGenerationGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class PresentationDeckController extends Controller
{
    public function __construct(private readonly AiGenerationAdmission $admission) {}

    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->validate([
            'topic' => ['required', 'string', 'max:200'],
            'subject' => ['nullable', 'string', 'max:100'],
            'grade' => ['nullable', 'string', 'max:80'],
            'level' => ['nullable', 'in:school,college,university'],
            'lang' => ['nullable', 'in:uz,ru,en,kg'],
            'brief' => ['nullable', 'string', 'max:600'],
            'theme' => ['nullable', 'string', 'max:40'],
            'images' => ['nullable', 'integer', 'min:0', 'max:10'],
            'slide_count' => ['nullable', 'integer', 'min:8', 'max:20'],
        ]);

        require_once app_path('Services/Presentation/DeckEngine.php');

        try {
            $normalized = deck_normalize_request($input);
        } catch (\DeckValidationException $exception) {
            Log::warning('materials.presentation.request_rejected', [
                'reason' => $exception->getMessage(),
            ]);

            return $this->error((string) __('materials.errors.unexpected'), 422);
        }

        if (AiGenerationGate::decide(AiMaterialAttempt::KIND_PRESENTATION, $normalized) !== AiGenerationGate::DECISION_QUEUE) {
            return $this->error((string) __('materials.errors.ai_not_configured'), 422);
        }

        try {
            $result = $this->admission->admit(
                $request->user(),
                AiMaterialAttempt::KIND_PRESENTATION,
                app()->getLocale(),
                $normalized,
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

            return $this->error((string) __('materials.errors.ai_dispatch_failed'), 503);
        }

        if ($result->wasRefused()) {
            return $this->error((string) $result->message, $result->status);
        }

        $attempt = $result->attempt;

        return response()->json([
            'success' => true,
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

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
