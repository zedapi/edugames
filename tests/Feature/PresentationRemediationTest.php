<?php

use App\Jobs\RunAiMaterialGeneration;
use App\Models\AiMaterialAttempt;
use App\Models\AppSetting;
use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\SavedItem;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Materials\AiGenerationConfig;
use App\Services\Materials\AiGenerationMeter;
use App\Services\Materials\AiMaterialAttemptRunner;
use App\Services\Materials\SavedMaterialService;
use App\Services\Presentation\DeckProviderClient;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    config([
        'edugames.openai.topic_key' => 'sk-presentation-test',
        'edugames.openai.crossword_key' => 'sk-crossword-test',
        'edugames.openai.generation_enabled' => true,
    ]);
});

afterEach(function (): void {
    set_time_limit(0);
});

function presentationBrowserHeaders(array $overrides = []): array
{
    return array_filter([
        'User-Agent' => 'Pest Test Browser',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/dashboard',
        ...$overrides,
    ], fn (string $value): bool => $value !== '');
}

function presentationQueueUser(): User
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

function presentationFeatureUsed(User $user, string $featureKey): int
{
    return (int) FeatureUsage::query()
        ->where('user_id', $user->id)
        ->where('feature_key', $featureKey)
        ->value('used_count');
}

function presentationUsed(User $user): int
{
    return presentationFeatureUsed($user, 'presentation');
}

function presentationTopicUsed(User $user): int
{
    return presentationFeatureUsed($user, 'topic');
}

function presentationCrosswordUsed(User $user): int
{
    return (int) (app(App\Services\Materials\CrosswordUsageService::class)->snapshot($user)['used'] ?? 0);
}

function loadDeckEngine(): void
{
    require_once app_path('Services/Presentation/DeckEngine.php');
}

function presentationRawSlides(int $count = 8, array $replace = []): array
{
    $slides = [
        ['layout' => 'title', 'kicker' => 'Fan', 'title' => 'Fotosintez', 'subtitle' => 'Yoruglik', 'note' => 'Kirish'],
        ['layout' => 'goals', 'title' => 'Maqsadlar', 'items' => ['Bir', 'Ikki', 'Uch', 'Tort']],
        ['layout' => 'bullets', 'title' => 'Faktlar', 'lead' => 'Asosiy', 'items' => ['A band', 'B band', 'C band', 'D band']],
        ['layout' => 'formula', 'title' => 'Formula', 'formula' => 'CO_{2}', 'caption' => 'Gaz', 'legend' => [['symbol' => 'CO2', 'meaning' => 'karbonat angidrid']]],
        ['layout' => 'cards', 'title' => 'Kartalar', 'lead' => 'Uchta', 'cards' => [
            ['heading' => 'Bir', 'text' => 'Matn bir'],
            ['heading' => 'Ikki', 'text' => 'Matn ikki'],
            ['heading' => 'Uch', 'text' => 'Matn uch'],
        ]],
        ['layout' => 'table', 'title' => 'Jadval', 'columns' => ['Nom', 'Qiymat'], 'rows' => [['Suv', 'H2O'], ['Gaz', 'CO2']]],
        ['layout' => 'summary', 'title' => 'Xulosa', 'points' => ['P1', 'P2', 'P3', 'P4', 'P5']],
        ['layout' => 'closing', 'title' => 'Yakun', 'subtitle' => 'Tugadi', 'homework' => ['Oqing', 'Yozing']],
    ];

    while (count($slides) < $count) {
        $fact = [
            'layout' => 'fact',
            'title' => 'Fakt '.count($slides),
            'value' => (string) count($slides),
            'label' => 'Belgi',
            'text' => 'Qisqa matn',
        ];
        array_splice($slides, count($slides) - 1, 0, [$fact]);
    }

    foreach ($replace as $index => $slide) {
        $slides[$index] = $slide;
    }

    if (count($slides) !== $count) {
        throw new RuntimeException('presentation fixture slide count');
    }

    return $slides;
}

function presentationQuizSlide(): array
{
    $question = function (string $suffix, string $answer): array {
        return [
            'question' => 'Savol '.$suffix,
            'options' => ['A'.$suffix, 'B'.$suffix, 'C'.$suffix, 'D'.$suffix],
            'answer' => $answer,
            'explanation' => 'Sabab '.$suffix,
        ];
    };

    return [
        'layout' => 'quiz',
        'title' => 'Test',
        'questions' => [
            $question('1', 'A1'),
            $question('2', 'B2'),
            $question('3', 'C3'),
        ],
    ];
}

function presentationEnvelope(int $count = 8, array $replace = []): array
{
    loadDeckEngine();
    $raw = presentationRawSlides($count, $replace);
    $input = deck_normalize_request([
        'topic' => 'Fotosintez',
        'slide_count' => $count,
        'brief' => '',
    ]);

    return deck_build_envelope($input, deck_normalize_slides(['slides' => $raw], $input), microtime(true));
}

function savePresentationDeck(User $user, array $envelope): SavedItem
{
    return app(SavedMaterialService::class)->save(
        $user,
        'presentation',
        (string) $envelope['title'],
        ['version' => 1, 'data' => $envelope],
        null,
        ['visibility' => 'private', 'status' => 'draft'],
    );
}

function postPresentation(User $user, array $overrides = []): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->postJson('/api/v1/presentation/deck', array_merge([
        'topic' => 'Fotosintez',
        'grade' => '7-sinf',
        'subject' => 'Biologiya',
        'level' => 'school',
        'lang' => 'uz',
        'theme' => 'chalkboard',
        'slide_count' => 8,
    ], $overrides), presentationBrowserHeaders());
}

function fakePresentationDeck(?array $slides = null): void
{
    $slides ??= presentationRawSlides();

    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'choices' => [[
                'message' => ['content' => json_encode(['slides' => $slides], JSON_UNESCAPED_UNICODE)],
            ]],
        ]),
    ]);
}

function runPushedPresentationJob(): void
{
    $job = null;
    Queue::assertPushed(RunAiMaterialGeneration::class, function (RunAiMaterialGeneration $pushed) use (&$job): bool {
        $job = $pushed;

        return true;
    });

    expect($job)->toBeInstanceOf(RunAiMaterialGeneration::class);
    $job->handle(app(AiMaterialAttemptRunner::class));
}

function patchPresentation(User $user, SavedItem $saved, array $payload, ?string $updatedAt = null, array $extra = []): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->patchJson(
        '/api/v1/materials/presentation/'.$saved->uuid,
        array_merge($extra, [
            'payload' => $payload,
            'updated_at' => $updatedAt ?? $saved->fresh()->updated_at?->toIso8601String(),
        ]),
        presentationBrowserHeaders(),
    );
}

it('T2-1 refuses a presentation while the admin kill switch is off and writes no attempt', function (): void {
    config(['edugames.openai.generation_enabled' => true]);
    AppSetting::query()->create([
        'group' => 'ai',
        'key' => 'generation_enabled',
        'type' => 'bool',
        'value' => false,
    ]);

    $user = presentationQueueUser();

    postPresentation($user)
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', __('materials.errors.ai_not_configured'));

    expect(AiMaterialAttempt::query()->count())->toBe(0)
        ->and(app(AiGenerationMeter::class)->accountSpent($user->getKey()))->toBe(0)
        ->and(presentationUsed($user))->toBe(0);
});

it('T2-2 accepts a presentation without calling the provider during the request', function (): void {
    Queue::fake();
    fakePresentationDeck();
    $user = presentationQueueUser();

    postPresentation($user)
        ->assertStatus(202)
        ->assertJsonPath('success', true)
        ->assertJsonPath('status', 'queued')
        ->assertJsonStructure(['attempt_id', 'poll_url', 'poll_interval_ms', 'max_wait_ms', 'usage', 'message']);

    Http::assertNothingSent();
    Queue::assertPushed(RunAiMaterialGeneration::class, 1);
});

it('T2-3 spends the meter once after the provider call is dispatched', function (): void {
    Queue::fake();
    fakePresentationDeck();
    $user = presentationQueueUser();

    postPresentation($user)->assertStatus(202);
    runPushedPresentationJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and($attempt->meter_spent_at)->not->toBeNull()
        ->and(app(AiGenerationMeter::class)->accountSpent($user->getKey()))->toBe(1)
        ->and(count(Http::recorded()))->toBe(1);
});

it('T2-4 leaves the meter at zero when the client never reaches the POST', function (): void {
    loadDeckEngine();
    Http::fake();
    $client = Mockery::mock(DeckProviderClient::class);
    $client->shouldReceive('calls')->andReturn(0);
    $client->shouldReceive('call')->once()->andThrow(new DeckUpstreamException('stopped before the provider'));
    app()->instance(DeckProviderClient::class, $client);
    app()->forgetInstance(App\Services\Presentation\PresentationDeckGenerator::class);
    app()->forgetInstance(AiMaterialAttemptRunner::class);

    $user = presentationQueueUser();
    $attempt = AiMaterialAttempt::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'kind' => AiMaterialAttempt::KIND_PRESENTATION,
        'status' => AiMaterialAttempt::STATUS_QUEUED,
        'locale' => 'uz',
    ]);

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), deck_normalize_request([
        'topic' => 'Fotosintez',
        'slide_count' => 8,
    ]), []);

    expect($attempt->fresh()->meter_spent_at)->toBeNull()
        ->and(app(AiGenerationMeter::class)->accountSpent($user->getKey()))->toBe(0)
        ->and(count(Http::recorded()))->toBe(0)
        ->and($attempt->fresh()->error_code)->toBe('upstream_error');
});

it('T2-5 refunds the presentation allowance when the in-flight insert loses', function (): void {
    Queue::fake();
    $user = presentationQueueUser();
    $holder = User::factory()->create();

    AiMaterialAttempt::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $holder->getKey(),
        'kind' => AiMaterialAttempt::KIND_PRESENTATION,
        'status' => AiMaterialAttempt::STATUS_QUEUED,
        'in_flight_owner' => (string) $user->getKey(),
        'locale' => 'uz',
    ]);

    postPresentation($user)
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.ai_in_flight'));

    $usage = FeatureUsage::query()
        ->where('user_id', $user->id)
        ->where('feature_key', 'presentation')
        ->first();

    expect($usage)->not->toBeNull()
        ->and((int) $usage->used_count)->toBe(0)
        ->and(presentationTopicUsed($user))->toBe(0)
        ->and(presentationCrosswordUsed($user))->toBe(0)
        ->and(AiMaterialAttempt::query()->where('user_id', $user->getKey())->count())->toBe(0);

    Queue::assertNothingPushed();
});

it('T2-5b refunds the presentation allowance when a presentation fails after admission', function (): void {
    Queue::fake();
    Http::fake([
        'https://api.openai.com/*' => Http::response(['error' => ['message' => 'unavailable']], 503),
    ]);
    $user = presentationQueueUser();

    postPresentation($user)->assertStatus(202);
    expect(presentationUsed($user))->toBe(1)
        ->and(presentationTopicUsed($user))->toBe(0)
        ->and(presentationCrosswordUsed($user))->toBe(0);

    runPushedPresentationJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->firstOrFail();

    expect(presentationUsed($user))->toBe(0)
        ->and(presentationTopicUsed($user))->toBe(0)
        ->and(presentationCrosswordUsed($user))->toBe(0)
        ->and($attempt->error_code)->toBe('upstream_error')
        ->and($attempt->error_message)->toBe(__('materials.errors.ai_failed'))
        ->and($attempt->error_message)->not->toContain('unavailable')
        ->and(count(Http::recorded()))->toBe(2);
});

it('T2-6 consumes the presentation allowance and leaves the topic and crossword allowances', function (): void {
    Queue::fake();
    fakePresentationDeck();
    $user = presentationQueueUser();

    postPresentation($user)->assertStatus(202);

    expect(presentationUsed($user))->toBe(1)
        ->and(presentationTopicUsed($user))->toBe(0)
        ->and(presentationCrosswordUsed($user))->toBe(0);
});

it('T2-7 shares the in-flight slot with a crossword request', function (): void {
    Queue::fake();
    fakePresentationDeck();
    $user = presentationQueueUser();

    postPresentation($user)->assertStatus(202);

    test()->actingAs($user)->postJson('/api/v1/materials/crossword/generate', [
        'topic' => 'Tabiat',
        'word_count' => 5,
        'custom_words' => [],
    ], presentationBrowserHeaders())
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.ai_in_flight'));

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->where('kind', AiMaterialAttempt::KIND_PRESENTATION)->firstOrFail();

    expect(presentationUsed($user))->toBe(1)
        ->and(presentationTopicUsed($user))->toBe(0)
        ->and(presentationCrosswordUsed($user))->toBe(0)
        ->and($attempt->in_flight_owner)->toBe((string) $user->getKey());
});

it('T2-7 counts every in-flight kind before the unique owner is checked', function (): void {
    Queue::fake();
    $user = presentationQueueUser();

    AiMaterialAttempt::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'kind' => AiMaterialAttempt::KIND_PRESENTATION,
        'status' => AiMaterialAttempt::STATUS_QUEUED,
        'in_flight_owner' => 'not-the-crossword-slot',
        'locale' => 'uz',
    ]);

    test()->actingAs($user)->postJson('/api/v1/materials/crossword/generate', [
        'topic' => 'Tabiat',
        'word_count' => 5,
        'custom_words' => [],
    ], presentationBrowserHeaders())
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.ai_in_flight'));

    expect(presentationCrosswordUsed($user))->toBe(0)
        ->and(presentationUsed($user))->toBe(0);
});

it('T2-8 refuses a spent account day at the throttle and sends the limit headers', function (): void {
    config(['edugames.openai.daily_generation_limit' => 1, 'edugames.openai.daily_platform_limit' => 400]);
    Queue::fake();
    $user = presentationQueueUser();
    app(AiGenerationMeter::class)->spend($user->getKey());

    $response = postPresentation($user)->assertStatus(429);

    expect($response->headers->get('X-RateLimit-Limit'))->not->toBeNull()
        ->and($response->headers->get('Retry-After'))->not->toBeNull()
        ->and(AiMaterialAttempt::query()->count())->toBe(0);
});

it('T2-9 reads the presentation deadline instead of the crossword deadline', function (): void {
    expect(AiGenerationConfig::deadlineSeconds(AiMaterialAttempt::KIND_PRESENTATION))->toBe(90)
        ->and(AiGenerationConfig::deadlineSeconds(AiMaterialAttempt::KIND_CROSSWORD))->toBe(45);
});

it('T2-10a includes a raised presentation deadline in the longest deadline', function (): void {
    config(['ai_generation.presentation_deadline_seconds' => 140]);

    expect(AiGenerationConfig::longestDeadlineSeconds())->toBe(140);
});

it('T2-10b reports an invalid timing chain when the presentation deadline passes the job timeout', function (): void {
    config([
        'ai_generation.presentation_deadline_seconds' => 140,
        'ai_generation.job_timeout_seconds' => 130,
    ]);

    expect(AiGenerationConfig::timingChainIsValid())->toBeFalse();
});

it('T2-11 keeps the presentation deadline plus the repair budget inside the job timeout', function (): void {
    $sum = AiGenerationConfig::deadlineSeconds(AiMaterialAttempt::KIND_PRESENTATION)
        + AiGenerationConfig::presentationRepairSeconds();

    expect($sum)->toBeLessThan(AiGenerationConfig::jobTimeoutSeconds());
});

it('T2-12 consumes at most two answered provider responses for one attempt', function (): void {
    Queue::fake();
    Http::fake([
        'https://api.openai.com/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => '{"slides":[]}']]]])
            ->push(['choices' => [['message' => ['content' => '{"slides":[]}']]]])
            ->push(['choices' => [['message' => ['content' => json_encode(['slides' => presentationRawSlides()])]]]]),
    ]);
    $user = presentationQueueUser();

    postPresentation($user)->assertStatus(202);
    runPushedPresentationJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->firstOrFail();

    expect(count(Http::recorded()))->toBe(2)
        ->and($attempt->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and($attempt->error_code)->toBe('generation_refused')
        ->and($attempt->error_message)->toBe(__('materials.errors.ai_failed'))
        ->and($attempt->error_message)->not->toContain('model did not return');

    test()->actingAs($user)->getJson((string) route('api.materials.attempts.show', ['attempt' => $attempt->public_id], false), presentationBrowserHeaders())
        ->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('message', __('materials.errors.ai_failed'));
});

it('T2-18 names the slide count in the reader locale when it is outside the allowed set', function (): void {
    $names = [
        'uz' => 'Slaydlar soni',
        'ru' => 'Количество слайдов',
        'en' => 'Slide count',
        'de' => 'Folienzahl',
        'es' => 'Número de diapositivas',
    ];

    foreach ($names as $locale => $name) {
        $user = presentationQueueUser();
        $user->forceFill(['locale' => $locale])->save();

        $message = (string) postPresentation($user, ['slide_count' => 5])
            ->assertStatus(422)
            ->json('errors.slide_count.0.message');

        expect($message)->toContain($name);

        if ($locale !== 'en') {
            expect($message)->not->toContain('slide count');
        }
    }
});

it('T2-18b accepts every allowed slide count and refuses the rest', function (): void {
    Queue::fake();
    fakePresentationDeck();

    foreach ([6, 8, 10, 15] as $count) {
        postPresentation(presentationQueueUser(), ['slide_count' => $count])->assertStatus(202);
    }

    foreach ([5, 7, 9, 20] as $count) {
        postPresentation(presentationQueueUser(), ['slide_count' => $count])->assertStatus(422);
    }

    expect(AiMaterialAttempt::query()->count())->toBe(4);
});

it('T2-19 hides the engine sentence when the topic is empty after cleaning', function (): void {
    $user = presentationQueueUser();

    $message = (string) postPresentation($user, ['topic' => '<b></b>'])
        ->assertStatus(422)
        ->json('message');

    expect($message)->toBe(__('materials.errors.unexpected'))
        ->and($message)->not->toContain('topic is required');
});

it('T2-13 fails an upstream provider error as upstream_error', function (): void {
    Queue::fake();
    Http::fake([
        'https://api.openai.com/*' => Http::response(['error' => ['message' => 'unavailable']], 503),
    ]);
    $user = presentationQueueUser();

    postPresentation($user)->assertStatus(202);
    runPushedPresentationJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($attempt->error_code)->toBe('upstream_error')
        ->and($attempt->error_message)->toBe(__('materials.errors.ai_failed'))
        ->and($attempt->error_message)->not->toContain('unavailable')
        ->and(count(Http::recorded()))->toBe(2);
});

it('T2-13 stores the fixed failure text when the provider rejects the key', function (): void {
    Queue::fake();
    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'error' => [
                'message' => 'Incorrect API key sk-secret',
                'code' => 'invalid_api_key',
                'type' => 'authentication_error',
            ],
        ], 401),
    ]);
    $user = presentationQueueUser();

    postPresentation($user)->assertStatus(202);
    runPushedPresentationJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($attempt->error_code)->toBe('upstream_error')
        ->and($attempt->error_message)->toBe(__('materials.errors.ai_not_configured'))
        ->and($attempt->error_message)->not->toContain('sk-secret');
});

it('T2-13 fails invalid provider JSON as generation_refused', function (): void {
    Queue::fake();
    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => 'not-json']]],
        ]),
    ]);
    $user = presentationQueueUser();

    postPresentation($user)->assertStatus(202);
    runPushedPresentationJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($attempt->error_code)->toBe('generation_refused')
        ->and($attempt->error_code)->not->toBe('internal_error')
        ->and($attempt->error_message)->toBe(__('materials.errors.ai_failed'))
        ->and($attempt->error_message)->not->toContain('OpenAI')
        ->and(count(Http::recorded()))->toBe(2);
});

it('T2-14 returns the presentation usage snapshot for a presentation poll', function (): void {
    Queue::fake();
    fakePresentationDeck();
    $user = presentationQueueUser();

    $accepted = postPresentation($user)->assertStatus(202);
    runPushedPresentationJob();

    test()->actingAs($user)->getJson((string) $accepted->json('poll_url'), presentationBrowserHeaders())
        ->assertOk()
        ->assertJsonPath('status', 'completed')
        ->assertJsonPath('usage.used', 1)
        ->assertJsonPath('usage.feature', 'presentation');

    expect(presentationUsed($user))->toBe(1)
        ->and(presentationTopicUsed($user))->toBe(0)
        ->and(presentationCrosswordUsed($user))->toBe(0);
});

it('T2-16 stores a completed presentation as a presentation saved item', function (): void {
    Queue::fake();
    fakePresentationDeck();
    $user = presentationQueueUser();

    postPresentation($user)->assertStatus(202);
    runPushedPresentationJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->firstOrFail();
    $saved = SavedItem::query()->where('user_id', $user->getKey())->first();

    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and($attempt->error_code)->toBeNull()
        ->and($saved)->not->toBeNull()
        ->and($saved->item_type)->toBe('presentation')
        ->and($saved->visibility)->toBe(SavedItem::VISIBILITY_PRIVATE)
        ->and($saved->status)->toBe('draft');
});

it('T2-17 translates the saved type label in each shipped locale', function (): void {
    Queue::fake();
    fakePresentationDeck();
    $user = presentationQueueUser();
    $user->forceFill(['locale' => null])->save();

    $accepted = postPresentation($user)->assertStatus(202);
    runPushedPresentationJob();

    $labels = [
        'uz' => 'Taqdimot',
        'ru' => 'Презентация',
        'en' => 'Presentation',
        'de' => 'Präsentation',
        'es' => 'Presentación',
    ];

    foreach ($labels as $locale => $label) {
        test()->actingAs($user)->getJson((string) $accepted->json('poll_url'), presentationBrowserHeaders([
            'Accept-Language' => $locale,
        ]))
            ->assertOk()
            ->assertJsonPath('saved.type_label', $label);
    }
});

it('T3-1 keeps a presentation private when the save request asks for public', function (): void {
    $user = presentationQueueUser();
    $saved = savePresentationDeck($user, presentationEnvelope(10));

    patchPresentation($user, $saved, $saved->payload, null, ['visibility' => 'public'])
        ->assertOk();

    expect($saved->fresh()->visibility)->toBe(SavedItem::VISIBILITY_PRIVATE)
        ->and($saved->fresh()->payload['data']['slide_count'] ?? null)->toBe(10);
});

it('T3-2 hides another teacher deck behind 404 on the page and the patch', function (): void {
    $owner = presentationQueueUser();
    $other = presentationQueueUser();
    $saved = savePresentationDeck($owner, presentationEnvelope());

    test()->withoutExceptionHandling();

    expect(fn () => test()->actingAs($other)->get('/uz/materials/presentation/'.$saved->uuid))
        ->toThrow(Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

    test()->withExceptionHandling();

    patchPresentation($other, $saved, $saved->payload)->assertNotFound();
    expect($saved->fresh()->title)->toBe($saved->title);
});

it('T3-3 does not move updated_at when the page opens', function (): void {
    $user = presentationQueueUser();
    $saved = savePresentationDeck($user, presentationEnvelope());
    $saved->forceFill(['updated_at' => now()->subHour()])->saveQuietly();
    $stamp = $saved->fresh()->updated_at?->toIso8601String();

    test()->actingAs($user)->get('/uz/materials/presentation/'.$saved->uuid)->assertOk();

    expect($saved->fresh()->updated_at?->toIso8601String())->toBe($stamp);
});

it('T3-4 rejects a stale updated_at and leaves the stored deck', function (): void {
    $user = presentationQueueUser();
    $saved = savePresentationDeck($user, presentationEnvelope());
    $payload = $saved->payload;
    $payload['data']['deck']['slides'][0]['title'] = 'Boshqa sarlavha';

    patchPresentation($user, $saved, $payload, now()->subDay()->toIso8601String())
        ->assertStatus(409)
        ->assertJsonPath('message', __('materials.presentation_conflict'));

    expect(data_get($saved->fresh()->payload, 'data.deck.slides.0.title'))->toBe('Fotosintez');
});

it('T3-5 rejects an emptied quiz option and keeps the four stored options', function (): void {
    $user = presentationQueueUser();
    $saved = savePresentationDeck($user, presentationEnvelope(8, [5 => presentationQuizSlide()]));
    $payload = $saved->payload;
    $options = data_get($payload, 'data.deck.slides.5.questions.0.options');
    $answer = data_get($payload, 'data.deck.slides.5.questions.0.answer');
    $other = array_search($answer, $options, true) === 0 ? 1 : 0;
    $payload['data']['deck']['slides'][5]['questions'][0]['options'][$other] = '';

    patchPresentation($user, $saved, $payload)->assertStatus(422);

    expect(data_get($saved->fresh()->payload, 'data.deck.slides.5.questions.0.options'))->toBe($options);
});

it('T3-6 moves the answer when the option that was the answer changes', function (): void {
    $user = presentationQueueUser();
    $saved = savePresentationDeck($user, presentationEnvelope(8, [5 => presentationQuizSlide()]));
    $payload = $saved->payload;
    $options = data_get($payload, 'data.deck.slides.5.questions.0.options');
    $answer = data_get($payload, 'data.deck.slides.5.questions.0.answer');
    $index = array_search($answer, $options, true);
    $payload['data']['deck']['slides'][5]['questions'][0]['options'][$index] = 'Yangi javob';

    patchPresentation($user, $saved, $payload)->assertOk();

    $stored = data_get($saved->fresh()->payload, 'data.deck.slides.5.questions.0');

    expect($stored['options'])->toHaveCount(4)
        ->and($stored['answer'])->toBe('Yangi javob')
        ->and($stored['options'][$index])->toBe('Yangi javob');
});

it('T3-7 rejects an answer that matches no option and leaves the slide', function (): void {
    $user = presentationQueueUser();
    $saved = savePresentationDeck($user, presentationEnvelope(8, [5 => presentationQuizSlide()]));
    $before = data_get($saved->payload, 'data.deck.slides.5.questions.0');
    $payload = $saved->payload;
    $payload['data']['deck']['slides'][5]['questions'][0]['answer'] = 'nomatch';

    patchPresentation($user, $saved, $payload)->assertStatus(422);

    expect(data_get($saved->fresh()->payload, 'data.deck.slides.5.questions.0'))->toBe($before);
});

it('T3-8 stores a comparison as written instead of cutting it at the angle bracket', function (): void {
    $user = presentationQueueUser();
    $saved = savePresentationDeck($user, presentationEnvelope());
    $payload = $saved->payload;
    $payload['data']['deck']['slides'][3]['formula'] = '5<7';

    patchPresentation($user, $saved, $payload)->assertOk();

    expect(data_get($saved->fresh()->payload, 'data.deck.slides.3.formula'))->toBe('5<7');
});

it('T3-11 resolves the locale page for the owner and sends a guest to login', function (): void {
    $user = presentationQueueUser();
    $saved = savePresentationDeck($user, presentationEnvelope());

    $guest = test()->get('/de/materials/presentation/'.$saved->uuid);
    $guest->assertRedirect();
    expect($guest->headers->get('Location'))->toContain('login');

    test()->actingAs($user)->get('/de/materials/presentation/'.$saved->uuid)
        ->assertOk()
        ->assertSee('data-locale="de"', false)
        ->assertSee('Fotosintez', false)
        ->assertDontSee('id="api"', false)
        ->assertDontSee('id="paste"', false);

    expect(is_file(public_path('presentation-edu/deck-viewer/index.html')))->toBeFalse()
        ->and(is_file(public_path('presentation-edu/deck-viewer/sample.js')))->toBeFalse();
});

it('T3-11b opens the create page inside the application shell with no deck stage', function (): void {
    $user = presentationQueueUser();

    test()->actingAs($user)->get('/uz/materials/presentation/create')
        ->assertOk()
        ->assertSee('presentationMaterial(', false)
        ->assertSee('presentation-template-grid', false)
        ->assertDontSee('id="gen"', false)
        ->assertDontSee('id="stage"', false)
        ->assertDontSee('deck-viewer/deck.js', false)
        ->assertDontSee('deck-viewer/deck.css', false);
});

it('T3-11c shows the refusal panel instead of the form once the allowance is spent', function (): void {
    Queue::fake();
    fakePresentationDeck();
    $user = presentationQueueUser();
    $usage = app(App\Services\Materials\MaterialUsageService::class);

    foreach (range(1, 8) as $ignored) {
        $usage->consume($user, 'presentation');
    }

    expect(presentationUsed($user))->toBe(8);

    test()->actingAs($user)->get('/uz/materials/presentation/create')
        ->assertOk()
        ->assertSee('data-presentation-gate="monthly_exhausted"', false)
        ->assertDontSee('presentation-template-grid', false);

    postPresentation($user)
        ->assertStatus(422)
        ->assertJsonPath('gate.reason', 'monthly_exhausted');

    expect(presentationUsed($user))->toBe(8);
    Queue::assertNothingPushed();
});

it('T3-11d refuses a free teacher a second presentation with the single-trial copy', function (): void {
    Queue::fake();
    fakePresentationDeck();
    $user = User::factory()->create();

    postPresentation($user)->assertStatus(202);
    expect(presentationUsed($user))->toBe(1);

    AiMaterialAttempt::query()->where('user_id', $user->getKey())->delete();

    $refused = postPresentation($user)->assertStatus(422);

    expect($refused->json('gate.reason'))->toBe('free_trial_used')
        ->and($refused->json('gate.message'))->toBe(__('materials.presentation_gate.reason.free_trial_used', ['count' => 1]))
        ->and($refused->json('gate.renewal'))->toBeNull()
        ->and(presentationUsed($user))->toBe(1);

    test()->actingAs($user)->get('/uz/materials/presentation/create')
        ->assertOk()
        ->assertSee('data-presentation-gate="free_trial_used"', false)
        ->assertDontSee('presentation-template-grid', false);
});

it('T3-14 keeps four sequential edits after each response updates the token', function (): void {
    $user = presentationQueueUser();
    $saved = savePresentationDeck($user, presentationEnvelope());
    $payload = $saved->payload;
    $stamp = $saved->updated_at?->toIso8601String();

    $edits = [
        function (array &$payload): void {
            $payload['data']['deck']['slides'][0]['title'] = 'Yangi sarlavha';
        },
        function (array &$payload): void {
            $payload['data']['deck']['slides'][4]['cards'][0]['text'] = 'Yangi karta';
        },
        function (array &$payload): void {
            $payload['data']['deck']['slides'][5]['rows'][0][1] = 'Yangi katak';
        },
        function (array &$payload): void {
            $payload['data']['deck']['slides'][2]['items'][0] = 'Yangi band';
        },
    ];

    foreach ($edits as $edit) {
        $edit($payload);
        $response = patchPresentation($user, $saved, $payload, $stamp)->assertOk();
        $stamp = $response->json('updated_at');
        $this->travel(1)->seconds();
    }

    $fresh = $saved->fresh();

    expect(data_get($fresh->payload, 'data.deck.slides.0.title'))->toBe('Yangi sarlavha')
        ->and(data_get($fresh->payload, 'data.deck.slides.4.cards.0.text'))->toBe('Yangi karta')
        ->and(data_get($fresh->payload, 'data.deck.slides.5.rows.0.1'))->toBe('Yangi katak')
        ->and(data_get($fresh->payload, 'data.deck.slides.2.items.0'))->toBe('Yangi band');

    $this->travelBack();
});

it('T3-16 rejects an editor patch that omits the browser header', function (): void {
    $user = presentationQueueUser();
    $saved = savePresentationDeck($user, presentationEnvelope());

    test()->flushHeaders();
    test()->actingAs($user)->patchJson(
        '/api/v1/materials/presentation/'.$saved->uuid,
        [
            'payload' => $saved->payload,
            'updated_at' => $saved->updated_at?->toIso8601String(),
        ],
        presentationBrowserHeaders(['X-Requested-With' => '']),
    )->assertStatus(403)->assertJsonPath('code', 'browser_context_required');

    expect(data_get($saved->fresh()->payload, 'data.deck.slides.0.title'))->toBe('Fotosintez');
});

it('keeps the deck viewer off the retired api paste and sample paths', function (): void {
    $source = file_get_contents(public_path('presentation-edu/deck-viewer/deck.js'));

    expect($source)->not->toContain('deck.api')
        ->and($source)->not->toContain('paste-go')
        ->and($source)->not->toContain('json.error')
        ->and($source)->toContain('data-src')
        ->and($source)->toContain('X-Requested-With')
        ->and($source)->toContain('json.data')
        ->and($source)->toContain('isContentEditable')
        ->and($source)->toContain("applyUI(app?.dataset.locale || 'uz')")
        ->and($source)->toContain('Zurück')
        ->and($source)->toContain('Anterior')
        ->and($source)->toContain('Oldingi')
        ->and($source)->toContain('setMode(false)')
        ->and($source)->not->toContain('setMode(true)')
        // The create overlay left with the create page; only the workspace remains.
        ->and($source)->not->toContain('function generate')
        ->and($source)->not->toContain('function fieldError')
        ->and($source)->not->toContain('close-start')
        ->and($source)->not->toContain('start-theme')
        ->and($source)->not->toContain("$('new')")
        ->and($source)->toContain('deck-templates');
});

it('T2-20 refuses a non-string lang or theme with a field error instead of a 500', function (): void {
    Queue::fake();
    fakePresentationDeck();

    postPresentation(presentationQueueUser(), ['lang' => ['uz']])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['lang']]);

    postPresentation(presentationQueueUser(), ['theme' => ['chalkboard']])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['theme']]);

    expect(AiMaterialAttempt::query()->count())->toBe(0);
});

it('T2-21 refunds the presentation allowance when the attempt is superseded', function (): void {
    Queue::fake();
    fakePresentationDeck();
    $user = presentationQueueUser();

    postPresentation($user)->assertStatus(202);
    expect(presentationUsed($user))->toBe(1);

    // The account day fills between admission and the worker, which is the runner's
    // own supersede branch (`account_day_spent`), not a failure.
    config(['edugames.openai.daily_generation_limit' => 1]);
    app(AiGenerationMeter::class)->spend($user->getKey());
    runPushedPresentationJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_SUPERSEDED)
        ->and(presentationUsed($user))->toBe(0)
        ->and(presentationTopicUsed($user))->toBe(0)
        ->and(presentationCrosswordUsed($user))->toBe(0);
});

it('T2-22 refunds the presentation allowance when the timeout sweeper takes the attempt', function (): void {
    Queue::fake();
    fakePresentationDeck();
    $user = presentationQueueUser();

    postPresentation($user)->assertStatus(202);
    expect(presentationUsed($user))->toBe(1);

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->firstOrFail();
    app(AiMaterialAttemptRunner::class)->timedOut($attempt->getKey());

    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and(presentationUsed($user))->toBe(0)
        ->and(presentationTopicUsed($user))->toBe(0)
        ->and(presentationCrosswordUsed($user))->toBe(0);
});

it('T2-23 refuses a spent account day at the limiter, not at admission', function (): void {
    config(['edugames.openai.daily_generation_limit' => 3, 'edugames.openai.daily_platform_limit' => 400]);
    Queue::fake();
    $user = presentationQueueUser();
    $meter = app(AiGenerationMeter::class);

    for ($i = 0; $i < 3; $i++) {
        $meter->spend($user->getKey());
    }

    $response = postPresentation($user)->assertStatus(429);

    // Admission refuses the same day with the same status but sets neither header, so
    // these two are what prove the refusal happened before admission ran.
    expect((int) $response->headers->get('X-RateLimit-Limit'))->toBe(3)
        ->and((int) $response->headers->get('X-RateLimit-Remaining'))->toBe(0)
        ->and((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and(AiMaterialAttempt::query()->count())->toBe(0)
        ->and(presentationUsed($user))->toBe(0);
});

it('T2-24 refuses an edit body over the cap before the field rules walk it', function (): void {
    $user = presentationQueueUser();
    $saved = savePresentationDeck($user, presentationEnvelope());

    $payload = $saved->payload;
    $payload['data']['deck']['filler'] = str_repeat('a', 300000);

    patchPresentation($user, $saved, $payload, $saved->fresh()->updated_at?->toIso8601String())
        ->assertStatus(413);

    expect(count((array) data_get($saved->fresh()->payload, 'data.deck.slides')))
        ->toBe(count((array) data_get($saved->payload, 'data.deck.slides')));
});
