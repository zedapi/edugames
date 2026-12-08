<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Materials\GeneratePresentationRequest;
use App\Models\AiMaterialAttempt;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Services\Materials\AiGenerationAdmission;
use App\Services\Materials\AiGenerationConfig;
use App\Services\Materials\AiGenerationGate;
use App\Services\Materials\PresentationAllowance;
use App\Support\PresentationTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

class PresentationDeckController extends Controller
{
    public function __construct(
        private readonly AiGenerationAdmission $admission,
        private readonly PresentationAllowance $allowance,
    ) {}

    public function __invoke(GeneratePresentationRequest $request): JsonResponse
    {
        $input = $request->validated();

        require_once app_path('Services/Presentation/DeckEngine.php');

        $grade = $this->grade($input);
        $subject = $this->subject($input);

        $engineInput = [
            'topic' => $input['topic'],
            'subject' => $subject['label'],
            'grade' => $grade['label'],
            'level' => $input['level'],
            'lang' => $input['lang'],
            'brief' => $input['brief'] ?? '',
            'theme' => PresentationTemplates::resolve($input['theme'], $subject['slug'], $grade['number']),
            'slide_count' => $input['slide_count'],
        ];

        try {
            $normalized = deck_normalize_request($engineInput);
        } catch (\DeckValidationException $exception) {
            Log::warning('materials.presentation.request_rejected', [
                'reason' => $exception->getMessage(),
            ]);

            return $this->error((string) __('materials.errors.unexpected'), 422);
        }

        if (AiGenerationGate::decide(AiMaterialAttempt::KIND_PRESENTATION, $normalized) !== AiGenerationGate::DECISION_QUEUE) {
            return $this->error((string) __('materials.errors.ai_not_configured'), 422);
        }

        // The allowance refusal carries the presentation copy; admission below is still
        // the boundary and refuses again, generically, if the allowance goes in a race.
        $refusal = $this->allowance->refusal($request->user());

        if ($refusal !== null) {
            return response()->json([
                'success' => false,
                'message' => $refusal['message'],
                'gate' => $refusal,
            ], 422);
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

    /**
     * A catalogue id resolves to its label server-side; the posted text is used only
     * when no id was sent, which is what the `Other` entry posts.
     *
     * @param  array<string, mixed>  $input
     * @return array{label: string, number: int|null}
     */
    private function grade(array $input): array
    {
        $id = (int) ($input['grade_id'] ?? 0);

        if ($id > 0) {
            $grade = EducationGrade::query()->find($id);

            if ($grade !== null) {
                return [
                    'label' => $grade->localizedName(),
                    'number' => $grade->number === null ? null : (int) $grade->number,
                ];
            }
        }

        return ['label' => (string) ($input['grade'] ?? ''), 'number' => null];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{label: string, slug: string|null}
     */
    private function subject(array $input): array
    {
        $id = (int) ($input['subject_id'] ?? 0);

        if ($id > 0) {
            $subject = EducationSubject::query()->find($id);

            if ($subject !== null) {
                return ['label' => $subject->localizedName(), 'slug' => (string) $subject->slug];
            }
        }

        return ['label' => (string) ($input['subject'] ?? ''), 'slug' => null];
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
