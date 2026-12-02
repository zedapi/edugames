<?php

namespace App\Services\Materials;

use App\Exceptions\MaterialGenerationException;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OpenAiResponseService
{
    public function __construct(private readonly AiMaterialAttemptState $attemptState) {}

    public function structured(string $apiKey, array $payload, int $timeoutSeconds = 45): array
    {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            throw new MaterialGenerationException(__('materials.errors.ai_not_configured'));
        }

        $this->extendExecutionTimeLimit($timeoutSeconds + 25);
        $payload = $this->preparePayload($payload);

        $request = Http::withToken($apiKey)->timeout($timeoutSeconds)->connectTimeout(10);
        $caBundle = trim((string) config('edugames.openai.ca_bundle'));
        $verify = (bool) config('edugames.openai.http_verify', true);

        if ($caBundle !== '') {
            $request = $request->withOptions(['verify' => $caBundle]);
        } elseif (! $verify) {
            $request = $request->withoutVerifying();
        }

        $startedAt = hrtime(true);

        if (! AiGenerationGate::generationEnabled()) {
            throw new MaterialGenerationException(__('materials.errors.ai_not_configured'));
        }

        $this->attemptState->markProviderRequestDispatched();

        try {
            $response = $request->post('https://api.openai.com/v1/responses', $payload);
        } catch (ConnectionException|RequestException $exception) {
            Log::warning('materials.ai.transport_failed', [
                'schema' => data_get($payload, 'text.format.name'),
                'model' => data_get($payload, 'model'),
                'timeout_seconds' => $timeoutSeconds,
                'duration_ms' => $this->durationMs($startedAt),
                'exception' => $exception::class,
            ]);

            throw new MaterialGenerationException($this->transportMessage($exception, $startedAt, $timeoutSeconds), previous: $exception);
        }

        $this->guardFailedResponse($response, $payload, $startedAt);

        $responsePayload = (array) $response->json();
        $this->attemptState->markProviderResponseReceived();

        if (trim((string) data_get($responsePayload, 'incomplete_details.reason')) !== '') {
            $this->attemptState->markProviderResponseIncomplete();
        }
        Log::info('materials.ai.response_received', [
            'schema' => data_get($payload, 'text.format.name'),
            'requested_model' => data_get($payload, 'model'),
            'response_model' => data_get($responsePayload, 'model'),
            'response_id' => data_get($responsePayload, 'id'),
            'status' => data_get($responsePayload, 'status'),
            'duration_ms' => $this->durationMs($startedAt),
            'input_tokens' => data_get($responsePayload, 'usage.input_tokens'),
            'cached_input_tokens' => data_get($responsePayload, 'usage.input_tokens_details.cached_tokens'),
            'output_tokens' => data_get($responsePayload, 'usage.output_tokens'),
            'reasoning_tokens' => data_get($responsePayload, 'usage.output_tokens_details.reasoning_tokens'),
            'total_tokens' => data_get($responsePayload, 'usage.total_tokens'),
        ]);

        $text = $this->outputText($responsePayload);
        $decoded = json_decode($text, true);

        if (! is_array($decoded)) {
            Log::warning('materials.ai.unreadable_output', [
                'schema' => data_get($payload, 'text.format.name'),
                'status' => data_get($responsePayload, 'status'),
                'incomplete_reason' => data_get($responsePayload, 'incomplete_details.reason'),
            ]);

            throw new MaterialGenerationException(__('materials.errors.ai_failed'));
        }

        return $decoded;
    }

    private function outputText(array $payload): string
    {
        $text = data_get($payload, 'output_text');

        if (is_string($text) && trim($text) !== '') {
            return $text;
        }

        foreach ((array) data_get($payload, 'output', []) as $outputItem) {
            foreach ((array) data_get($outputItem, 'content', []) as $contentItem) {
                if (data_get($contentItem, 'type') === 'output_text' && is_string(data_get($contentItem, 'text'))) {
                    return (string) data_get($contentItem, 'text');
                }
            }
        }

        throw new MaterialGenerationException(__('materials.errors.ai_failed'));
    }

    private function guardFailedResponse(Response $response, array $payload, int $startedAt): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $errorCode = (string) data_get($response->json(), 'error.code', '');
        $errorType = (string) data_get($response->json(), 'error.type', '');

        Log::warning('materials.ai.request_rejected', [
            'schema' => data_get($payload, 'text.format.name'),
            'model' => data_get($payload, 'model'),
            'status' => $status,
            'duration_ms' => $this->durationMs($startedAt),
            'error_code' => $errorCode,
            'error_type' => $errorType,
        ]);

        if (in_array($status, [401, 403], true)
            || $errorCode === 'invalid_api_key'
            || $errorType === 'authentication_error') {
            throw new MaterialGenerationException(__('materials.errors.ai_not_configured'), $status);
        }

        throw new MaterialGenerationException(__('materials.errors.ai_failed'), $status);
    }

    /**
     * A deadline the provider never answered is a timeout, not a certificate problem; the
     * SSL hint belongs only to a connection that never opened (UI-15). Decided on elapsed
     * time rather than the exception text, which must never be read in this file.
     */
    private function transportMessage(
        ConnectionException|RequestException $exception,
        int $startedAt,
        int $timeoutSeconds,
    ): string {
        $previous = $exception->getPrevious();
        $errno = $previous instanceof ConnectException ? ($previous->getHandlerContext()['errno'] ?? null) : null;
        $timedOut = (int) $errno === CURLE_OPERATION_TIMEDOUT
            || $this->durationMs($startedAt) >= $timeoutSeconds * 900;

        return (string) __($timedOut ? 'materials.errors.ai_timeout' : 'materials.errors.ai_transport');
    }

    private function durationMs(int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }

    private function preparePayload(array $payload): array
    {
        $model = trim((string) data_get($payload, 'model'));

        if (str_starts_with($model, 'gpt-6-')) {
            unset($payload['temperature'], $payload['top_p']);
            $payload['reasoning'] ??= ['effort' => 'none'];
        }

        return $payload;
    }

    private function extendExecutionTimeLimit(int $seconds): void
    {
        if (! function_exists('set_time_limit')) {
            return;
        }

        @set_time_limit(max(1, $seconds));
    }
}
