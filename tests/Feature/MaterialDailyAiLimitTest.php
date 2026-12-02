<?php

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
    config(['edugames.openai.crossword_key' => 'sk-crossword-test']);
});

// OpenAiResponseService extends the PHP execution time limit; restore the CLI
// default so the rest of the suite is not killed by a leaked 70s limit.
afterEach(function (): void {
    set_time_limit(0);
});

function dailyCapUser(): User
{
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $now = now();

    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonths((int) $plan->duration_months)->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);

    return $user;
}

function fakeBilledThenRejectedCrosswordResponse(): void
{
    Http::fake([
        'https://api.openai.com/*' => Http::response(['output_text' => json_encode(['words' => []])]),
    ]);
}

function attemptStatusFor(User $user, Illuminate\Testing\TestResponse $accepted): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->getJson((string) $accepted->json('poll_url'));
}

function postCrosswordGeneration(User $user, ?string $ip = null): Illuminate\Testing\TestResponse
{
    $request = test();

    if ($ip !== null) {
        $request = $request->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    return $request->actingAs($user)->postJson('/api/v1/materials/crossword/generate', [
        'topic' => 'Matematika',
        'word_count' => 5,
        'custom_words' => [],
    ]);
}

it('refuses a further AI generation once the daily cap is reached (O-271)', function (): void {
    config(['edugames.openai.daily_generation_limit' => 1]);
    fakeBilledThenRejectedCrosswordResponse();

    $user = dailyCapUser();

    postCrosswordGeneration($user)->assertStatus(202);

    postCrosswordGeneration($user)
        ->assertStatus(429)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', __('materials.errors.daily_ai_limit_reached'));
});

it('reopens the daily cap at midnight, not twenty-four hours after the first request (UI-01)', function (): void {
    config(['edugames.openai.daily_generation_limit' => 1]);
    fakeBilledThenRejectedCrosswordResponse();

    $user = dailyCapUser();

    $this->travelTo(Carbon::parse('2026-11-17 22:00:00'));
    postCrosswordGeneration($user)->assertStatus(202);
    postCrosswordGeneration($user)->assertStatus(429);

    $this->travelTo(Carbon::parse('2026-11-18 00:01:00'));
    postCrosswordGeneration($user)->assertStatus(202);
});

it('does not spend the daily allowance on a request the burst limiter refused (UI-06)', function (): void {
    config(['edugames.openai.daily_generation_limit' => 7]);
    fakeBilledThenRejectedCrosswordResponse();

    $user = dailyCapUser();

    $this->travelTo(Carbon::parse('2026-11-17 09:00:00'));

    foreach (range(1, 6) as $attempt) {
        postCrosswordGeneration($user)->assertStatus(202);
    }

    postCrosswordGeneration($user)
        ->assertStatus(429)
        ->assertJsonPath('message', __('auth.messages.too_many_attempts', ['minutes' => 10]));

    $this->travelTo(Carbon::parse('2026-11-17 09:11:00'));

    postCrosswordGeneration($user)->assertStatus(202);
});

it('answers a mixed Accept header with the daily refusal instead of a redirect (UI-07)', function (): void {
    config(['edugames.openai.daily_generation_limit' => 1]);
    fakeBilledThenRejectedCrosswordResponse();

    $user = dailyCapUser();

    postCrosswordGeneration($user)->assertStatus(202);

    $this->actingAs($user)
        ->json('POST', '/api/v1/materials/crossword/generate', [
            'topic' => 'Matematika',
            'word_count' => 5,
            'custom_words' => [],
        ], ['Accept' => 'text/html, application/json'])
        ->assertStatus(429)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', __('materials.errors.daily_ai_limit_reached'));
});

it('spends no daily allowance on a generator that never calls the provider (UI-11)', function (): void {
    config(['edugames.openai.daily_generation_limit' => 1]);

    $user = dailyCapUser();

    foreach (range(1, 2) as $attempt) {
        $this->actingAs($user)
            ->postJson('/api/v1/materials/worksheet/generate', [
                'operations' => ['addition'],
                'first_digits' => 2,
                'second_digits' => 2,
                'problem_count' => 12,
            ])
            ->assertOk();
    }
});

it('answers a mixed Accept header with the burst refusal instead of a redirect (UI-10)', function (): void {
    config(['edugames.openai.daily_generation_limit' => 40]);
    fakeBilledThenRejectedCrosswordResponse();

    $user = dailyCapUser();

    foreach (range(1, 6) as $attempt) {
        postCrosswordGeneration($user)->assertStatus(202);
    }

    $this->actingAs($user)
        ->json('POST', '/api/v1/materials/crossword/generate', [
            'topic' => 'Matematika',
            'word_count' => 5,
            'custom_words' => [],
        ], ['Accept' => 'text/html, application/json'])
        ->assertStatus(429)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', __('auth.messages.too_many_attempts', ['minutes' => 10]));
});

it('keeps one daily allowance per account when the network changes (UI-13)', function (): void {
    config(['edugames.openai.daily_generation_limit' => 1]);
    fakeBilledThenRejectedCrosswordResponse();

    $user = dailyCapUser();

    postCrosswordGeneration($user, '203.0.113.10')->assertStatus(202);

    postCrosswordGeneration($user, '198.51.100.20')
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.daily_ai_limit_reached'));
});

it('spends the daily allowance on a request the provider was paid for but never answered (SEC-01)', function (): void {
    config(['edugames.openai.daily_generation_limit' => 1]);

    Http::fake(function (): void {
        // The handler context is how a read timeout is told from a connection that never
        // opened; the exception text is never read in the transport (UI-15).
        throw new ConnectionException('provider did not answer', 0, new GuzzleHttp\Exception\ConnectException(
            'provider did not answer',
            new GuzzleHttp\Psr7\Request('POST', 'https://api.openai.com/v1/responses'),
            null,
            ['errno' => CURLE_OPERATION_TIMEDOUT],
        ));
    });

    $user = dailyCapUser();

    attemptStatusFor($user, postCrosswordGeneration($user)->assertStatus(202))
        ->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('message', __('materials.errors.ai_timeout'));

    postCrosswordGeneration($user)
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.daily_ai_limit_reached'));
});

it('refuses every AI generation while the admin kill switch is off (SEC-04)', function (): void {
    config(['edugames.openai.generation_enabled' => false]);
    fakeBilledThenRejectedCrosswordResponse();

    $user = dailyCapUser();

    postCrosswordGeneration($user)
        ->assertStatus(422)
        ->assertJsonPath('message', __('materials.errors.ai_not_configured'));

    Illuminate\Support\Facades\Http::assertNothingSent();
});

it('stops every account once the platform spends its day (SEC-04)', function (): void {
    config([
        'edugames.openai.daily_platform_limit' => 1,
        'edugames.openai.daily_generation_limit' => 40,
    ]);
    fakeBilledThenRejectedCrosswordResponse();

    postCrosswordGeneration(dailyCapUser())->assertStatus(202);

    postCrosswordGeneration(dailyCapUser())
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.ai_not_configured'));
});

it('keeps the generators that never call the provider working once the platform day is spent (SEC-08)', function (): void {
    config([
        'edugames.openai.daily_platform_limit' => 1,
        'edugames.openai.daily_generation_limit' => 40,
    ]);
    fakeBilledThenRejectedCrosswordResponse();

    $user = dailyCapUser();

    postCrosswordGeneration($user)->assertStatus(202);
    postCrosswordGeneration($user)->assertStatus(429);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/worksheet/generate', [
            'operations' => ['addition'],
            'first_digits' => 2,
            'second_digits' => 2,
            'problem_count' => 12,
        ])
        ->assertOk();
});

it('does not spend the platform allowance on work that never calls the provider (SEC-04)', function (): void {
    config(['edugames.openai.daily_platform_limit' => 1]);

    $user = dailyCapUser();

    foreach (range(1, 2) as $attempt) {
        $this->actingAs($user)
            ->postJson('/api/v1/materials/worksheet/generate', [
                'operations' => ['addition'],
                'first_digits' => 2,
                'second_digits' => 2,
                'problem_count' => 12,
            ])
            ->assertOk();
    }
});

it('keeps the generators that never call the provider working once the account day is spent (SEC-18)', function (): void {
    config([
        'edugames.openai.daily_generation_limit' => 1,
        'edugames.openai.daily_platform_limit' => 400,
    ]);
    fakeBilledThenRejectedCrosswordResponse();

    $user = dailyCapUser();

    postCrosswordGeneration($user)->assertStatus(202);
    postCrosswordGeneration($user)->assertStatus(429);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/worksheet/generate', [
            'operations' => ['addition'],
            'first_digits' => 2,
            'second_digits' => 2,
            'problem_count' => 12,
        ])
        ->assertOk();

    $this->actingAs($user)
        ->postJson('/api/v1/materials/math-crossword/generate', [
            'operations' => ['addition', 'subtraction'],
            'digits' => 2,
            'question_count' => 15,
            'hide_mode' => 'random',
        ])
        ->assertOk();
});

it('holds both daily bounds finite when an env typo saturates the parsed limit (SEC-15)', function (): void {
    config([
        'edugames.openai.daily_generation_limit' => PHP_INT_MAX,
        'edugames.openai.daily_platform_limit' => PHP_INT_MAX,
    ]);
    fakeBilledThenRejectedCrosswordResponse();

    $user = dailyCapUser();

    postCrosswordGeneration($user)->assertStatus(202);

    $limits = app(Illuminate\Cache\RateLimiter::class);

    expect($limits->limiter('materials.crossword.generate'))->not->toBeNull();

    $resolved = collect(call_user_func(
        $limits->limiter('materials.crossword.generate'),
        tap(request(), fn ($request) => $request->setUserResolver(fn () => $user)),
    ));

    expect($resolved)->not->toBeEmpty()
        ->and($resolved->pluck('maxAttempts')->all())->toBe([1000000, 1000000, 6]);
});
