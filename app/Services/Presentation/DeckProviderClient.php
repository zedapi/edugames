<?php

namespace App\Services\Presentation;

use App\Services\Materials\AiMaterialAttemptState;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DeckProviderClient
{
    public const MAX_DISPATCHES = 3;

    private int $calls = 0;

    public function __construct(private readonly AiMaterialAttemptState $attemptState) {}

    public function calls(): int
    {
        return $this->calls;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     *
     * @phpstan-impure
     */
    public function call(array $request, int $timeoutSeconds, ?string $repair = null, bool $allowSchema = true, ?float $deadlineAt = null): array
    {
        require_once app_path('Services/Presentation/DeckEngine.php');

        $key = deck_env('OPENAI_API_KEY');
        if ($key === null || $key === '') {
            throw new \DeckUpstreamException((string) __('materials.errors.ai_not_configured'));
        }

        if ($this->calls >= self::MAX_DISPATCHES) {
            throw new \DeckUpstreamException((string) __('materials.errors.ai_failed'));
        }

        $schema = $allowSchema && $repair === null && (bool) config('ai_generation.presentation_schema_enabled', false);

        $payload = [
            'model' => deck_env('OPENAI_DECK_MODEL') ?: deck_env('OPENAI_MODEL', 'gpt-4o-mini'),
            'messages' => deck_build_prompt($request, $repair),
            'temperature' => 0.4,
            'max_tokens' => deck_max_tokens((int) $request['slide_count']),
            'response_format' => $schema
                ? ['type' => 'json_schema', 'json_schema' => deck_json_schema()]
                : ['type' => 'json_object'],
        ];

        $options = ['connect_timeout' => 10];
        $caBundle = trim((string) config('edugames.openai.ca_bundle'));
        $verify = (bool) config('edugames.openai.http_verify', true);
        if ($caBundle !== '') {
            $options['verify'] = $caBundle;
        } elseif (! $verify) {
            $options['verify'] = false;
        }

        $pending = Http::withToken($key)
            ->withOptions($options)
            ->timeout(max(1, $timeoutSeconds))
            ->acceptJson();

        $this->attemptState->markProviderRequestDispatched();
        $this->calls++;

        try {
            $response = $pending->post('https://api.openai.com/v1/chat/completions', $payload);
        } catch (ConnectionException|RequestException $exception) {
            Log::warning('materials.ai.transport_failed', [
                'attempt_id' => $this->attemptState->attemptId(),
                'model' => $payload['model'],
                'timeout_seconds' => $timeoutSeconds,
                'exception' => $exception::class,
            ]);

            throw new \DeckTransportException((string) __('materials.errors.ai_failed'), previous: $exception);
        }

        $decoded = $response->json();
        $status = $response->status();
        $objectBody = is_object($response->object());
        if (! $objectBody || ! is_array($decoded) || $status < 200 || $status >= 300) {
            $error = is_array($decoded) && is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
            $errorCode = is_string($error['code'] ?? null) ? $error['code'] : '';
            $errorType = is_string($error['type'] ?? null) ? $error['type'] : '';
            $authFailure = in_array($status, [401, 403], true)
                || $errorCode === 'invalid_api_key'
                || $errorType === 'authentication_error';

            Log::warning('materials.ai.request_rejected', [
                'attempt_id' => $this->attemptState->attemptId(),
                'model' => $payload['model'],
                'status' => $status,
                'error_code' => $errorCode,
                'error_type' => $errorType,
            ]);

            // A model that refuses the schema is retried once on this same attempt with
            // json_object, and that retry is the second of the two calls an attempt may make.
            if ($schema && $status === 400 && ! $authFailure) {
                Log::warning('materials.ai.schema_rejected', [
                    'attempt_id' => $this->attemptState->attemptId(),
                    'model' => $payload['model'],
                    'error_code' => $errorCode,
                    'error_type' => $errorType,
                ]);

                return $this->callWithoutSchema($request, $repair, $payload, $options, $key, $deadlineAt);
            }

            if (! $authFailure && ($status >= 500 || ($status >= 200 && $status < 300 && ! $objectBody))) {
                throw new \DeckTransportException((string) __('materials.errors.ai_failed'));
            }

            throw new \DeckUpstreamException((string) __($authFailure
                ? 'materials.errors.ai_not_configured'
                : 'materials.errors.ai_failed'));
        }

        $this->attemptState->markProviderResponseReceived();

        $usage = is_array($decoded['usage'] ?? null) ? $decoded['usage'] : [];

        Log::info('materials.presentation.provider_answered', [
            'attempt_id' => $this->attemptState->attemptId(),
            'model' => $payload['model'],
            'slide_count' => $request['slide_count'] ?? null,
            'prompt_tokens' => $usage['prompt_tokens'] ?? null,
            'completion_tokens' => $usage['completion_tokens'] ?? null,
            'repair' => $repair !== null,
        ]);

        $content = $decoded['choices'][0]['message']['content'] ?? null;
        if (! is_string($content) || trim($content) === '') {
            Log::warning('materials.ai.unreadable_output', [
                'attempt_id' => $this->attemptState->attemptId(),
                'model' => $payload['model'],
                'status' => $status,
            ]);

            throw new \DeckUpstreamException((string) __('materials.errors.ai_failed'));
        }

        $result = json_decode($content, true);
        if (! is_array($result)) {
            throw new \DeckValidationException('OpenAI content was not valid JSON');
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function callWithoutSchema(array $request, ?string $repair, array $payload, array $options, string $key, ?float $deadlineAt): array
    {
        // This is already a second dispatch: schema-fallback failures are plain
        // upstream failures and never buy an additional replacement attempt.
        if ($this->calls >= self::MAX_DISPATCHES) {
            throw new \DeckUpstreamException((string) __('materials.errors.ai_failed'));
        }
        $timeout = max(1, (int) config('ai_generation.presentation_repair_seconds', 20));
        if ($deadlineAt !== null) {
            $budget = (int) floor($deadlineAt - microtime(true));
            if ($budget < 10) {
                throw new \DeckUpstreamException((string) __('materials.errors.ai_failed'));
            }
            $timeout = min($timeout, $budget);
        }
        $payload['response_format'] = ['type' => 'json_object'];

        $this->calls++;

        try {
            $response = Http::withToken($key)
                ->withOptions($options)
                ->timeout($timeout)
                ->acceptJson()
                ->post('https://api.openai.com/v1/chat/completions', $payload);
        } catch (ConnectionException|RequestException $exception) {
            throw new \DeckUpstreamException((string) __('materials.errors.ai_failed'), previous: $exception);
        }

        $decoded = $response->json();
        $content = is_array($decoded) ? ($decoded['choices'][0]['message']['content'] ?? null) : null;

        if (! $response->successful() || ! is_string($content) || trim($content) === '') {
            throw new \DeckUpstreamException((string) __('materials.errors.ai_failed'));
        }

        $this->attemptState->markProviderResponseReceived();

        $result = json_decode($content, true);

        if (! is_array($result)) {
            throw new \DeckValidationException('OpenAI content was not valid JSON');
        }

        return $result;
    }
}
