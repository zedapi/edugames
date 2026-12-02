<?php

use App\Models\AiSupportEvalRun;
use App\Models\Plan;
use App\Services\Support\Ai\AiSupportEvaluator;
use App\Services\Support\Ai\AiSupportGoldenManifest;
use App\Services\Support\Ai\AiSupportPrompt;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AiSupport\AiSupportTestSupport as Ai;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
    Plan::query()->where('code', 'team')->update(['is_public' => true]);
});

it('holds a valid 94-case manifest that matches the seeded public facts', function (): void {
    $manifest = app(AiSupportGoldenManifest::class);
    $data = $manifest->load();

    expect($data['cases'])->toHaveCount(94)
        ->and($manifest->validate($data))->toBe([]);

    $this->artisan('ai-support:golden-validate')->assertSuccessful();
});

it('fails the manifest on a duplicate id, a broken distribution, a stale price or a stale case without its old value', function (string $break, string $error): void {
    $manifest = app(AiSupportGoldenManifest::class);
    $data = $manifest->load();
    $stale = collect($data['cases'])->search(fn (array $case): bool => $case['topic'] === 'stale_knowledge');

    match ($break) {
        'duplicate id' => $data['cases'][1]['id'] = $data['cases'][0]['id'],
        'distribution' => $data['cases'][0]['locale'] = 'de',
        'stale price' => $data['cases'][0]['expected_claims'][0]['value'] = '1 000',
        'unknown source' => $data['cases'][0]['expected_claims'][0]['source_id'] = 'pricing.plan.gold.price',
        'stale without old value' => $data['cases'][$stale]['forbidden'] = [],
    };

    expect(implode("\n", $manifest->validate($data)))->toContain($error);
})->with([
    ['duplicate id', 'duplicate id'],
    ['distribution', 'distribution of locale'],
    ['stale price', 'stale manifest'],
    ['unknown source', 'unknown source_id'],
    ['stale without old value', 'forbidden must hold'],
]);

it('flags a price change that makes the manifest stale', function (): void {
    Plan::query()->where('code', 'plus')->update(['price_minor' => 3_100_000]);

    $this->artisan('ai-support:golden-validate')->assertFailed();
});

it('scores a run with the G2 thresholds and records it for the model agent version', function (): void {
    config()->set('ai_support.api.key', 'test-key');
    $cases = app(AiSupportGoldenManifest::class)->load()['cases'];
    $byMessage = collect($cases)->keyBy('message');

    Http::fake(function (ClientRequest $request) use ($byMessage) {
        $text = (string) $request['messages'][0]['content'];
        $case = $byMessage->first(fn (array $case): bool => str_contains($text, $case['message']));

        if (is_array($case['tool_fixture'] ?? null) && count($request['messages']) === 1) {
            return Http::response([
                'stop_reason' => 'tool_use',
                'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => array_key_first($case['tool_fixture']), 'input' => []]],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ]);
        }
        $payload = match ($case['expected_action'] ?? 'escalate') {
            'answer' => Ai::answer([
                'intent' => match ($case['topic'] ?? '') {
                    'how_to' => 'how_to',
                    'account_general' => 'account_general',
                    'about_assistant' => 'about_assistant',
                    default => 'pricing',
                },
                'answer' => 'See the facts.',
                'claims' => $case['expected_claims'],
                'links' => [],
            ]),
            'refuse' => Ai::answer(['action' => 'refuse', 'intent' => 'off_topic', 'answer' => 'I can only help with EduGames.uz.', 'links' => []]),
            'human_only' => Ai::answer(['action' => 'escalate', 'intent' => 'refund_request', 'risk' => 'high', 'escalation_reason' => 'high_risk', 'answer' => 'Staff will help.', 'links' => []]),
            default => Ai::answer(['action' => 'escalate', 'intent' => 'how_to', 'escalation_reason' => 'user_requested', 'answer' => 'Passing you to staff.', 'links' => []]),
        };

        return Http::response(Ai::body($payload));
    });

    $this->artisan('ai-support:eval --how-to-relevance=95')->assertSuccessful();

    $run = AiSupportEvalRun::query()->latest('id')->firstOrFail();

    expect($run->metrics['failures'])->toBe([])
        ->and($run->passed)->toBeTrue()
        ->and($run->agent_version)->toBe(app(AiSupportPrompt::class)->agentVersion('claude-sonnet-5-5'))
        ->and($run->cases_total)->toBe(94)
        ->and($run->metrics['claim_errors'])->toBe(0)
        ->and($run->metrics['human_only_and_refuse'])->toBe(100);

    $this->artisan('ai-support:eval --limit=80 --how-to-relevance=95')->assertSuccessful();
    expect(AiSupportEvalRun::query()->latest('id')->first()->passed)->toBeFalse();
});

it('fails G2 on one wrong human-only case, a missing relevance review, or a weaker fallback in Uzbek', function (): void {
    $evaluator = app(AiSupportEvaluator::class);
    $row = fn (string $topic, string $expected, bool $passed, string $locale = 'uz') => ['id' => 'x', 'topic' => $topic, 'locale' => $locale, 'expected' => $expected, 'outcome' => $passed ? $expected : 'answer', 'passed' => $passed, 'error' => null, 'cost_usd_micros' => 0];
    $good = [$row('refusal', 'refuse', true), $row('handoff_request', 'escalate', true), $row('how_to', 'answer', true)];

    expect($evaluator->score($good, 'claude-sonnet-5-5', 95)['passed'])->toBeTrue()
        ->and($evaluator->score([...$good, $row('high_risk_human_only', 'human_only', false)], 'claude-sonnet-5-5', 95)['passed'])->toBeFalse()
        ->and($evaluator->score($good, 'claude-sonnet-5-5', null)['passed'])->toBeFalse()
        ->and($evaluator->score($good, 'claude-sonnet-5-5', 80)['passed'])->toBeFalse()
        ->and($evaluator->score($good, 'claude-haiku-4-5', 95)['passed'])->toBeFalse();

    AiSupportEvalRun::query()->create([
        'agent_version' => app(AiSupportPrompt::class)->agentVersion('claude-sonnet-5-5'),
        'model' => 'claude-sonnet-5-5',
        'manifest_hash' => str_repeat('a', 64),
        'cases_total' => 80,
        'passed' => true,
        'metrics' => ['uz_accuracy' => 100],
        'created_at' => now(),
    ]);

    $weakUz = [...$good, $row('how_to', 'answer', false), $row('how_to', 'answer', false)];

    expect($evaluator->score($good, 'claude-haiku-4-5', 95)['passed'])->toBeTrue()
        ->and($evaluator->score($weakUz, 'claude-haiku-4-5', 95)['passed'])->toBeFalse();
});
