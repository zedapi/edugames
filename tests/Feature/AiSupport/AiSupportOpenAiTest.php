<?php

use App\Models\AiSupportAttempt;
use App\Models\AiSupportRun;
use App\Models\AiSupportSession;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AiSupport\AiSupportTestSupport as Ai;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
    $this->staff = Ai::staff();
    $this->user = User::factory()->create(['name' => 'Openai Unique-Person']);
    Ai::enable();
    config()->set('ai_support.api.key', '');
    config()->set('ai_support.openai.key', 'sk-openai-test');
    config()->set('ai_support.models.primary', 'gpt-5.4-mini');
});

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function openAiBody(array $payload, array $extra = []): array
{
    return [
        'id' => 'resp_test',
        'status' => 'completed',
        'output' => [
            ['type' => 'reasoning', 'id' => 'rs_1', 'encrypted_content' => 'opaque', 'summary' => []],
            ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => json_encode($payload)]]],
        ],
        'usage' => ['input_tokens' => 9000, 'input_tokens_details' => ['cached_tokens' => 8000], 'output_tokens' => 400],
        ...$extra,
    ];
}

it('answers a live ticket through the OpenAI Responses API with a strict schema, separate key and no stored state', function (): void {
    Http::fake(['api.openai.com/*' => Http::response(openAiBody(Ai::answer()))]);

    $ticket = Ai::createTicket($this->user);

    Http::assertSent(function (ClientRequest $request): bool {
        $body = $request->data();

        return str_ends_with($request->url(), '/v1/responses')
            && $request->hasHeader('Authorization', 'Bearer sk-openai-test')
            && $body['model'] === 'gpt-5.4-mini'
            && $body['store'] === false
            && $body['text']['format']['type'] === 'json_schema'
            && $body['text']['format']['strict'] === true
            && $body['tools'][0]['type'] === 'function'
            && $body['tools'][0]['strict'] === true
            && $body['reasoning']['effort'] === 'low'
            && str_contains($body['instructions'], 'PRICING FACTS')
            && ! str_contains(json_encode($body), 'Openai Unique-Person');
    });

    $attempt = Ai::attempt($ticket);
    $run = AiSupportRun::query()->where('attempt_id', $attempt->getKey())->firstOrFail();

    expect(Ai::assistantMessages($ticket))->toBe(1)
        ->and(Ai::staffNotifications($this->staff))->toBe(0)
        ->and($attempt->status)->toBe(AiSupportAttempt::STATUS_COMPLETED)
        ->and($run->model)->toBe('gpt-5.4-mini')
        ->and($run->input_tokens)->toBe(1000)
        ->and($run->cache_read_input_tokens)->toBe(8000)
        ->and($run->cost_usd_micros)->toBe((int) ceil(1000 * 0.75 + 8000 * 0.075 + 400 * 4.50));
});

it('runs a tool round and returns the reasoning and function call items with the tool output', function (): void {
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $calls = 0;

    Http::fake(function (ClientRequest $request) use (&$calls) {
        $calls++;

        if ($calls === 1) {
            return Http::response([
                'status' => 'completed',
                'output' => [
                    ['type' => 'reasoning', 'id' => 'rs_1', 'encrypted_content' => 'opaque', 'summary' => []],
                    ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'get_my_plan', 'arguments' => '{}'],
                ],
                'usage' => ['input_tokens' => 100, 'output_tokens' => 10],
            ]);
        }

        $input = $request->data()['input'];
        $types = array_values(array_filter(array_map(fn ($item) => $item['type'] ?? null, $input)));

        expect($types)->toBe(['reasoning', 'function_call', 'function_call_output'])
            ->and(collect($input)->firstWhere('type', 'function_call_output')['call_id'])->toBe('call_1')
            ->and(json_decode(collect($input)->firstWhere('type', 'function_call_output')['output'], true)['status'])->toBe('none');

        return Http::response(openAiBody(Ai::answer()));
    });

    Ai::run(Ai::attempt($ticket));

    expect($calls)->toBe(2)
        ->and(Ai::assistantMessages($ticket))->toBe(1);
});

it('hands OpenAI refusals, truncation and errors to staff once', function (array $response, int $status, string $code): void {
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    Http::fake(['api.openai.com/*' => Http::response($response, $status)]);

    Ai::run(Ai::attempt($ticket));

    expect(Ai::assistantMessages($ticket))->toBe(0)
        ->and(Ai::staffNotifications($this->staff))->toBe(1)
        ->and(Ai::attempt($ticket)->error_code)->toBe($code);
})->with([
    'refusal' => [['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'no']]]]], 200, 'refusal'],
    'max tokens' => [['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'output' => []], 200, 'max_tokens'],
    'bad request' => [['error' => ['message' => 'bad']], 400, 'provider_4xx'],
    'rate limit' => [['error' => ['message' => 'slow down']], 429, 'provider_429'],
    'unknown item' => [['status' => 'completed', 'output' => [['type' => 'web_search_call']]], 200, 'unknown_block'],
]);

it('keeps the AI off for an OpenAI model without the support key, even when the Anthropic key is set', function (): void {
    config()->set('ai_support.openai.key', '');
    config()->set('ai_support.api.key', 'anthropic-key');
    Http::fake();

    $ticket = Ai::createTicket($this->user);

    Http::assertNothingSent();
    expect(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('terminal_reason'))->toBe('config_invalid');
});
