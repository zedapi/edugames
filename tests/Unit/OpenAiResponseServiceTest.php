<?php

use App\Services\Materials\AiMaterialAttemptState;
use App\Services\Materials\OpenAiResponseService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(Tests\TestCase::class);

// OpenAiResponseService extends the PHP execution time limit; restore the CLI
// default so the rest of the suite is not killed by a leaked 70s limit.
afterEach(function (): void {
    set_time_limit(0);
});

function openAiPayload(): array
{
    return [
        'model' => 'gpt-4o-mini',
        'input' => [
            ['role' => 'user', 'content' => 'ping'],
        ],
    ];
}

it('refuses to call the api when the key is blank', function (): void {
    Http::fake();

    expect(fn () => (new OpenAiResponseService(new AiMaterialAttemptState))->structured('   ', openAiPayload()))
        ->toThrow(RuntimeException::class, __('materials.errors.ai_not_configured'));

    Http::assertNothingSent();
});

it('wraps a connection failure as a transport error', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

    expect(fn () => (new OpenAiResponseService(new AiMaterialAttemptState))->structured('sk-test', openAiPayload()))
        ->toThrow(RuntimeException::class, __('materials.errors.ai_transport'));
});

it('maps a 401 unauthorized response to a not-configured error carrying the status code', function (): void {
    Http::fake([
        'https://api.openai.com/*' => Http::response(['error' => ['message' => 'bad key']], 401),
    ]);

    try {
        (new OpenAiResponseService(new AiMaterialAttemptState))->structured('sk-bad', openAiPayload());
        $this->fail('Expected a RuntimeException for the 401 response.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe(__('materials.errors.ai_not_configured'))
            ->and($exception->getCode())->toBe(401);
    }
});

it('maps a 403 forbidden response to a not-configured error', function (): void {
    Http::fake([
        'https://api.openai.com/*' => Http::response(['error' => ['message' => 'forbidden']], 403),
    ]);

    expect(fn () => (new OpenAiResponseService(new AiMaterialAttemptState))->structured('sk-bad', openAiPayload()))
        ->toThrow(RuntimeException::class, __('materials.errors.ai_not_configured'));
});

it('treats an invalid_api_key error code as not-configured even on a 400 body', function (): void {
    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'error' => ['code' => 'invalid_api_key', 'type' => 'invalid_request_error'],
        ], 400),
    ]);

    expect(fn () => (new OpenAiResponseService(new AiMaterialAttemptState))->structured('sk-bad', openAiPayload()))
        ->toThrow(RuntimeException::class, __('materials.errors.ai_not_configured'));
});

it('maps a 500 server error to a generic ai failure carrying the status code', function (): void {
    Http::fake([
        'https://api.openai.com/*' => Http::response(['error' => ['message' => 'boom']], 500),
    ]);

    try {
        (new OpenAiResponseService(new AiMaterialAttemptState))->structured('sk-test', openAiPayload());
        $this->fail('Expected a RuntimeException for the 500 response.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe(__('materials.errors.ai_failed'))
            ->and($exception->getCode())->toBe(500);
    }
});

it('fails when the model output is not valid json', function (): void {
    Http::fake([
        'https://api.openai.com/*' => Http::response(['output_text' => 'this is not json'], 200),
    ]);

    expect(fn () => (new OpenAiResponseService(new AiMaterialAttemptState))->structured('sk-test', openAiPayload()))
        ->toThrow(RuntimeException::class, __('materials.errors.ai_failed'));
});

it('fails when the response carries no usable output text', function (): void {
    Http::fake([
        'https://api.openai.com/*' => Http::response(['id' => 'resp_1', 'output' => []], 200),
    ]);

    expect(fn () => (new OpenAiResponseService(new AiMaterialAttemptState))->structured('sk-test', openAiPayload()))
        ->toThrow(RuntimeException::class, __('materials.errors.ai_failed'));
});

it('decodes a valid output_text json payload', function (): void {
    Log::spy();
    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'id' => 'resp_1',
            'model' => 'gpt-4.1-mini-2025-04-14',
            'status' => 'completed',
            'output_text' => json_encode(['tasks' => [['prompt' => 'Q']]]),
            'usage' => [
                'input_tokens' => 120,
                'input_tokens_details' => ['cached_tokens' => 80],
                'output_tokens' => 45,
                'output_tokens_details' => ['reasoning_tokens' => 0],
                'total_tokens' => 165,
            ],
        ], 200),
    ]);

    $decoded = (new OpenAiResponseService(new AiMaterialAttemptState))->structured('sk-test', openAiPayload());

    expect($decoded)->toBe(['tasks' => [['prompt' => 'Q']]]);

    Log::shouldHaveReceived('info')
        ->with('materials.ai.response_received', Mockery::on(fn (array $context): bool => $context['requested_model'] === 'gpt-4o-mini'
            && $context['response_model'] === 'gpt-4.1-mini-2025-04-14'
            && $context['response_id'] === 'resp_1'
            && $context['input_tokens'] === 120
            && $context['cached_input_tokens'] === 80
            && $context['output_tokens'] === 45
            && $context['total_tokens'] === 165
            && is_int($context['duration_ms'])))
        ->once();
});

it('extracts json from the nested output content path when output_text is absent', function (): void {
    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'output' => [
                [
                    'content' => [
                        ['type' => 'refusal', 'text' => 'no'],
                        ['type' => 'output_text', 'text' => json_encode(['tasks' => []])],
                    ],
                ],
            ],
        ], 200),
    ]);

    $decoded = (new OpenAiResponseService(new AiMaterialAttemptState))->structured('sk-test', openAiPayload());

    expect($decoded)->toBe(['tasks' => []]);
});

it('uses the non-reasoning luna profile without unsupported sampling controls', function (): void {
    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'output_text' => json_encode(['tasks' => []]),
        ]),
    ]);

    (new OpenAiResponseService(new AiMaterialAttemptState))->structured('sk-test', [
        ...openAiPayload(),
        'model' => 'gpt-6-luna',
        'temperature' => 0.35,
        'top_p' => 0.9,
    ]);

    Http::assertSent(fn ($request): bool => $request['model'] === 'gpt-6-luna'
        && ! isset($request['temperature'])
        && ! isset($request['top_p'])
        && $request['reasoning'] === ['effort' => 'none']);
});
