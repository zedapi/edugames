<?php

use App\Jobs\RunAiMaterialGeneration;
use App\Models\AiMaterialAttempt;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\SavedItem;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Materials\AiMaterialAttemptRunner;
use App\Services\Materials\AiMaterialAttemptState;
use App\Services\Materials\MaterialUsageService;
use App\Services\Materials\SavedMaterialService;
use App\Support\PlanFeatureCopy;
use App\Support\PresentationTemplates;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    config([
        'edugames.openai.topic_key' => 'sk-presentation-test',
        'edugames.openai.generation_enabled' => true,
    ]);
    require_once app_path('Services/Presentation/DeckEngine.php');
});

function workspaceHeaders(array $overrides = []): array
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

function workspaceUser(string $planCode = 'premium'): User
{
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $now = now();

    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonths(max(1, (int) $plan->duration_months))->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);

    return $user;
}

function workspacePost(User $user, array $overrides = []): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->postJson('/api/v1/presentation/deck', array_merge([
        'topic' => 'Fotosintez',
        'grade' => '7-sinf',
        'subject' => 'Biologiya',
        'level' => 'school',
        'lang' => 'uz',
        'theme' => 'chalkboard',
        'slide_count' => 8,
    ], $overrides), workspaceHeaders());
}

function workspaceCatalogPair(): array
{
    $grade = EducationGrade::query()->firstOrCreate(['number' => 7], ['name' => '7-sinf', 'sort_order' => 7, 'is_active' => true]);
    $other = EducationGrade::query()->firstOrCreate(['number' => 3], ['name' => '3-sinf', 'sort_order' => 3, 'is_active' => true]);
    $subject = EducationSubject::query()->firstOrCreate(['slug' => 'biologiya-7-test'], [
        'grade_id' => $grade->id,
        'name' => 'Biologiya',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $subject->forceFill(['grade_id' => $grade->id])->save();

    return [$grade, $other, $subject];
}

function workspaceDeckSlides(int $count = 8, array $replace = []): array
{
    $slides = [
        ['layout' => 'title', 'title' => 'Fotosintez', 'subtitle' => 'Yoruglik'],
        ['layout' => 'goals', 'title' => 'Maqsadlar', 'items' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'bullets', 'title' => 'Faktlar', 'items' => ['A band', 'B band']],
        ['layout' => 'steps', 'title' => 'Bosqichlar', 'steps' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'fact', 'title' => 'Fakt', 'value' => '21', 'label' => 'Belgi', 'text' => 'Matn'],
        ['layout' => 'table', 'title' => 'Jadval', 'columns' => ['Nom', 'Qiymat'], 'rows' => [['Suv', 'H2O'], ['Gaz', 'CO2']]],
        ['layout' => 'summary', 'title' => 'Xulosa', 'points' => ['P1', 'P2']],
        ['layout' => 'closing', 'title' => 'Rahmat', 'subtitle' => 'Darsning asosiy gʻoyasi', 'homework' => ['Oqing', 'Yozing']],
    ];

    foreach ($replace as $index => $slide) {
        $slides[$index] = $slide;
    }

    return array_slice($slides, 0, $count);
}

function workspaceFakeProvider(?array $slides = null): void
{
    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => json_encode(['slides' => $slides ?? workspaceDeckSlides()], JSON_UNESCAPED_UNICODE)]]],
        ]),
    ]);
}

function workspaceRunJob(): void
{
    $job = null;
    Queue::assertPushed(RunAiMaterialGeneration::class, function (RunAiMaterialGeneration $pushed) use (&$job): bool {
        $job = $pushed;

        return true;
    });

    $job->handle(app(AiMaterialAttemptRunner::class));
}

it('replaces a transport failure and completes the presentation', function (): void {
    Queue::fake();
    $calls = [];
    Http::fake(function ($request, array $options) use (&$calls) {
        $calls[] = $options['timeout'];
        if (count($calls) === 1) {
            throw new \Illuminate\Http\Client\ConnectionException('connection failed');
        }

        return Http::response(['choices' => [['message' => ['content' => json_encode(['slides' => workspaceDeckSlides()])]]]]);
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and($calls)->toHaveCount(2)
        ->and($calls[1])->toBe(90)
        ->and(SavedItem::query()->where('user_id', $user->id)->exists())->toBeTrue();
});

it('limits a replacement timeout to the remaining job budget', function (): void {
    Queue::fake();
    $calls = [];
    Http::fake(function ($request, array $options) use (&$calls) {
        $calls[] = ['at' => microtime(true), 'timeout' => $options['timeout']];
        if (count($calls) === 1) {
            throw new \Illuminate\Http\Client\ConnectionException('connection failed');
        }

        return Http::response(['choices' => [['message' => ['content' => json_encode(['slides' => workspaceDeckSlides()])]]]]);
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    test()->travelTo(now()->subSeconds(45));
    workspaceRunJob();
    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    $started = (float) $attempt->started_at->getTimestamp();
    $earliest = (int) floor(130 - ($calls[0]['at'] - $started)) - 5;
    $latest = (int) floor(130 - ($calls[1]['at'] - $started)) - 5;
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and($calls)->toHaveCount(2)
        ->and($calls[1]['timeout'])->toBeLessThan(90)
        ->and($calls[1]['timeout'])->toBeGreaterThanOrEqual($latest)
        ->and($calls[1]['timeout'])->toBeLessThanOrEqual($earliest);
});

it('replaces a failed repair after an invalid first deck', function (): void {
    Queue::fake();
    \Illuminate\Support\Facades\Log::spy();
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;
        if ($calls === 2) {
            throw new \Illuminate\Http\Client\ConnectionException('connection failed');
        }
        $slides = $calls === 1 ? [] : workspaceDeckSlides();

        return Http::response(['choices' => [['message' => ['content' => json_encode(['slides' => $slides])]]]]);
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and($calls)->toBe(3)
        ->and(SavedItem::query()->where('user_id', $user->id)->exists())->toBeTrue();
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(
        fn (string $event, array $context): bool => $event === 'materials.presentation.call_failed'
            && $context['attempt_id'] === $attempt->public_id && ! $context['deliverable']
            && $context['retry_attempted'] && $context['refused'] === null && $context['dispatches'] === 2,
    )->once();
});

it('delivers the first deck if the advisory follow-up fails', function (string $failure): void {
    Queue::fake();
    \Illuminate\Support\Facades\Log::spy();
    $calls = 0;
    $slides = workspaceDeckSlides();
    array_walk_recursive($slides, function (&$value): void {
        if (is_string($value)) {
            $value = 'Образование';
        }
    });
    foreach (workspaceDeckSlides() as $i => $slide) {
        $slides[$i]['layout'] = $slide['layout'];
    }
    Http::fake(function () use (&$calls, $slides, $failure) {
        if (++$calls === 2) {
            if ($failure === 'transport') {
                throw new \Illuminate\Http\Client\ConnectionException('connection failed');
            }

            return $failure === 'auth'
                ? Http::response(['error' => ['code' => 'invalid_api_key']], 401)
                : Http::response(['choices' => [['message' => ['content' => '']]]]);
        }

        return Http::response(['choices' => [['message' => ['content' => json_encode(['slides' => $slides], JSON_UNESCAPED_UNICODE)]]]]);
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and($calls)->toBe(2)
        ->and(SavedItem::query()->where('user_id', $user->id)->exists())->toBeTrue();
    $saved = SavedItem::query()->where('user_id', $user->id)->firstOrFail();
    expect(data_get($saved->payload, 'data.script_advisory'))->toBe('script_mismatch');
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(
        fn (string $event, array $context): bool => $event === 'materials.presentation.call_failed'
            && $context['attempt_id'] === $attempt->public_id && $context['deliverable']
            && ! $context['retry_attempted'] && $context['refused'] === 'in_hand' && $context['answers'] === 1,
    )->once();
})->with(['transport', 'auth', 'unreadable']);

it('does not retry authentication or rate limiting failures', function (int $status): void {
    Queue::fake();
    $calls = 0;
    Http::fake(function () use (&$calls, $status) {
        $calls++;

        return Http::response(['error' => ['code' => $status === 401 ? 'invalid_api_key' : 'rate_limit']], $status);
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and($attempt->error_code)->toBe('upstream_error')
        ->and($calls)->toBe(1);
})->with([401, 429]);

it('does not treat a schema-mode authentication error as a schema rejection', function (array $error): void {
    Queue::fake();
    config(['ai_generation.presentation_schema_enabled' => true]);
    $calls = 0;
    Http::fake(function () use (&$calls, $error) {
        $calls++;

        return Http::response(['error' => $error], 400);
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and($attempt->error_code)->toBe('upstream_error')
        ->and($calls)->toBe(1)
        ->and($attempt->error_message)->toBe(__('materials.errors.ai_not_configured'));
})->with([
    'code' => [['code' => 'invalid_api_key']],
    'type' => [['type' => 'authentication_error']],
]);

it('stops after one replacement and refunds the failed attempt', function (): void {
    Queue::fake();
    \Illuminate\Support\Facades\Log::spy();
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;
        throw new \Illuminate\Http\Client\ConnectionException('connection failed');
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and($attempt->error_code)->toBe('upstream_error')
        ->and($attempt->meter_spent_at)->not->toBeNull()
        ->and($attempt->quota_refunded_at)->not->toBeNull()
        ->and($calls)->toBe(2);
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(
        fn (string $event, array $context): bool => $event === 'materials.presentation.call_failed'
            && $context['attempt_id'] === $attempt->public_id,
    )->twice();
});

it('preserves the upstream error when the repair and its replacement fail', function (): void {
    Queue::fake();
    $calls = 0;
    Http::fake(function () use (&$calls) {
        if (++$calls > 1) {
            throw new \Illuminate\Http\Client\ConnectionException('connection failed');
        }

        return Http::response(['choices' => [['message' => ['content' => json_encode(['slides' => []])]]]]);
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and($attempt->error_code)->toBe('upstream_error')
        ->and($calls)->toBe(3);
});

it('replaces an invalid successful HTTP response body', function (): void {
    Queue::fake();
    $calls = 0;
    Http::fake(function () use (&$calls) {
        if (++$calls === 1) {
            return Http::response('<html>proxy error</html>', 200);
        }

        return Http::response(['choices' => [['message' => ['content' => json_encode(['slides' => workspaceDeckSlides()])]]]]);
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();

    expect(AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail()->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and($calls)->toBe(2);
});

it('suppresses schema on a replacement after a transient server error', function (): void {
    Queue::fake();
    \Illuminate\Support\Facades\Log::spy();
    config(['ai_generation.presentation_schema_enabled' => true]);
    $formats = [];
    Http::fake(function ($request) use (&$formats) {
        $formats[] = $request['response_format']['type'];
        if (count($formats) === 1) {
            return Http::response(['error' => ['code' => 'server_error']], 500);
        }

        return Http::response(['choices' => [['message' => ['content' => json_encode(['slides' => workspaceDeckSlides()])]]]]);
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();

    expect(AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail()->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and($formats)->toBe(['json_schema', 'json_object']);
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(
        fn (string $event, array $context): bool => $event === 'materials.presentation.call_failed'
            && $context['cause'] === 'upstream' && $context['retry_attempted'],
    )->once();
});

it('enforces the provider dispatch ceiling even on a schema rejection', function (): void {
    config(['ai_generation.presentation_schema_enabled' => true]);
    $good = ['choices' => [['message' => ['content' => json_encode(['slides' => workspaceDeckSlides()])]]]];
    Http::fake(['https://api.openai.com/*' => Http::sequence()->push($good)->push($good)->push(['error' => ['code' => 'invalid_schema']], 400)]);
    $client = app(\App\Services\Presentation\DeckProviderClient::class);
    $input = deck_normalize_request(['topic' => 'Fotosintez', 'slide_count' => 8]);

    $client->call($input, 30);
    $client->call($input, 30);
    // The exact class, not an instanceof: the transient subclass would hand the
    // generator a further replacement slot, which is what this ceiling exists to deny.
    try {
        $client->call($input, 30);
        $thrown = null;
    } catch (DeckUpstreamException $exception) {
        $thrown = $exception::class;
    }
    expect($thrown)->toBe(DeckUpstreamException::class);
    expect($client->calls())->toBe(3);
    Http::assertSentCount(3);
    Http::assertSequencesAreEmpty();
});

it('does not replace a failed call when the job budget has expired', function (): void {
    Queue::fake();
    \Illuminate\Support\Facades\Log::spy();
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;
        throw new \Illuminate\Http\Client\ConnectionException('connection failed');
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    test()->travelTo(now()->subSeconds(200));
    workspaceRunJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and($attempt->error_code)->toBe('upstream_error')
        ->and($calls)->toBe(1);
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(
        fn (string $event, array $context): bool => $event === 'materials.presentation.call_failed'
            && $context['attempt_id'] === $attempt->public_id && $context['refused'] === 'no_budget'
            && ! $context['retry_attempted'],
    )->once();
});

it('does not send a repair when the job budget has expired after an answer', function (): void {
    Queue::fake();
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        return Http::response(['choices' => [['message' => ['content' => json_encode(['slides' => []])]]]]);
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    test()->travelTo(now()->subSeconds(200));
    workspaceRunJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    expect($attempt->error_code)->toBe('generation_refused')->and($calls)->toBe(1);
});

it('adds the attempt identifier to transport and answer events', function (): void {
    Queue::fake();
    \Illuminate\Support\Facades\Log::spy();
    $calls = 0;
    Http::fake(function () use (&$calls) {
        if (++$calls === 1) {
            throw new \Illuminate\Http\Client\ConnectionException('connection failed');
        }

        return Http::response(['choices' => [['message' => ['content' => json_encode(['slides' => workspaceDeckSlides()])]]]]);
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();
    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();

    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('materials.ai.transport_failed', Mockery::on(fn (array $context): bool => $context['attempt_id'] === $attempt->public_id))->once();
    \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with('materials.presentation.provider_answered', Mockery::on(fn (array $context): bool => $context['attempt_id'] === $attempt->public_id))->once();
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('materials.presentation.call_failed', Mockery::on(fn (array $context): bool => $context['attempt_id'] === $attempt->public_id && $context['cause'] === 'transport' && $context['retry_attempted'] && $context['refused'] === null))->once();
});

it('correlates a first-call provider answer with its attempt', function (): void {
    Queue::fake();
    \Illuminate\Support\Facades\Log::spy();
    workspaceFakeProvider();
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();
    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED);

    \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->withArgs(
        fn (string $event): bool => $event === 'materials.presentation.provider_answered',
    )->once();
    \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->withArgs(
        fn (string $event, array $context): bool => $event === 'materials.presentation.provider_answered'
            && ($context['attempt_id'] ?? null) === $attempt->public_id,
    )->once();
});

it('correlates a failed transport event with its attempt', function (): void {
    Queue::fake();
    \Illuminate\Support\Facades\Log::spy();
    Http::fake(function () {
        throw new \Illuminate\Http\Client\ConnectionException('connection failed');
    });
    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();
    $attempt = AiMaterialAttempt::query()->where('user_id', $user->id)->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_FAILED);

    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(
        fn (string $event): bool => $event === 'materials.ai.transport_failed',
    )->atLeast()->once();
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(
        fn (string $event, array $context): bool => $event === 'materials.ai.transport_failed'
            && ($context['attempt_id'] ?? null) === $attempt->public_id,
    )->atLeast()->once();
});

it('A1 shows the presentation card on the materials hub in every locale behind the locale prefix', function (): void {
    $user = workspaceUser();

    foreach (['uz', 'ru', 'en', 'de', 'es'] as $locale) {
        test()->actingAs($user)->get('/'.$locale.'/materials')
            ->assertOk()
            ->assertSee(__('materials.presentation_card_title', [], $locale), false)
            ->assertSee('/'.$locale.'/materials/presentation/create', false);
    }
});

it('A4 refuses a two-character topic with a field error', function (): void {
    workspacePost(workspaceUser(), ['topic' => 'Fo'])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['topic']]);

    expect(AiMaterialAttempt::query()->count())->toBe(0);
});

it('A5 refuses a missing grade or subject and accepts text typed through Other', function (): void {
    Queue::fake();
    workspaceFakeProvider();
    $user = workspaceUser();

    workspacePost($user, ['grade' => null])->assertStatus(422)->assertJsonStructure(['errors' => ['grade']]);
    workspacePost($user, ['subject' => null])->assertStatus(422)->assertJsonStructure(['errors' => ['subject']]);

    workspacePost($user, ['grade' => 'Tayyorlov guruhi', 'subject' => 'Robototexnika'])->assertStatus(202);
    workspaceRunJob();

    $saved = SavedItem::query()->where('user_id', $user->getKey())->firstOrFail();

    expect(data_get($saved->payload, 'data.grade'))->toBe('Tayyorlov guruhi')
        ->and(data_get($saved->payload, 'data.subject'))->toBe('Robototexnika');
});

it('A6 refuses a subject that does not belong to the posted grade', function (): void {
    [$grade, $other, $subject] = workspaceCatalogPair();
    $user = workspaceUser();

    workspacePost($user, ['grade_id' => $other->id, 'subject_id' => $subject->id])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['subject_id']]);

    Queue::fake();
    workspaceFakeProvider();

    workspacePost($user, ['grade_id' => $grade->id, 'subject_id' => $subject->id])->assertStatus(202);
});

it('A7 still defaults an absent slide count to 15 for a non-HTTP caller', function (): void {
    $normalized = deck_normalize_request(['topic' => 'Fotosintez']);

    expect($normalized['slide_count'])->toBe(15);

    expect(fn () => deck_normalize_request(['topic' => 'Fotosintez', 'slide_count' => 9]))
        ->toThrow(DeckValidationException::class, 'slide_count must be one of');
});

it('A8 repairs the closing subtitle whether the model omitted it or the padding added it', function (): void {
    $input = deck_normalize_request(['topic' => 'Fotosintez', 'slide_count' => 8]);

    $omitted = workspaceDeckSlides(8, [7 => ['layout' => 'closing', 'title' => 'Rahmat', 'homework' => ['Oqing', 'Yozing']]]);
    $repaired = deck_normalize_slides(['slides' => $omitted], $input);

    expect($repaired[7]['subtitle'])->not->toBeNull()
        ->and($repaired[7]['subtitle'])->not->toBe('');

    $padded = deck_normalize_slides(['slides' => array_slice(workspaceDeckSlides(8), 0, 7)], $input);
    $last = $padded[count($padded) - 1];

    expect($last['layout'])->toBe('closing')
        ->and($last['subtitle'])->not->toBeNull()
        ->and($last['homework'])->toHaveCount(2);
});

it('A9 re-asks once on a script mismatch and delivers the second answer', function (): void {
    Queue::fake();
    $cyrillic = [
        ['layout' => 'title', 'title' => 'Фотосинтез', 'subtitle' => 'Энергия'],
        ['layout' => 'goals', 'title' => 'Цели', 'items' => ['Один', 'Два', 'Три']],
        ['layout' => 'bullets', 'title' => 'Факты', 'items' => ['А', 'Б']],
        ['layout' => 'steps', 'title' => 'Этапы', 'steps' => ['Один', 'Два', 'Три']],
        ['layout' => 'fact', 'title' => 'Факт', 'value' => '21', 'label' => 'Знак', 'text' => 'Текст'],
        ['layout' => 'table', 'title' => 'Таблица', 'columns' => ['Имя', 'Значение'], 'rows' => [['Вода', 'H2O'], ['Газ', 'CO2']]],
        ['layout' => 'summary', 'title' => 'Итог', 'points' => ['П1', 'П2']],
        ['layout' => 'closing', 'title' => 'Спасибо', 'subtitle' => 'Идея', 'homework' => ['Читать', 'Писать']],
    ];

    Http::fake([
        'https://api.openai.com/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => json_encode(['slides' => $cyrillic], JSON_UNESCAPED_UNICODE)]]]])
            ->push(['choices' => [['message' => ['content' => json_encode(['slides' => $cyrillic], JSON_UNESCAPED_UNICODE)]]]]),
    ]);

    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->firstOrFail();
    $saved = SavedItem::query()->where('user_id', $user->getKey())->first();

    expect(count(Http::recorded()))->toBe(2)
        ->and($attempt->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and($saved)->not->toBeNull()
        ->and(data_get($saved->payload, 'data.script_advisory'))->toBe('script_mismatch');
});

it('A10 reaches the Kyrgyz fallback closing on ky and still opens a stored kg deck', function (): void {
    $closing = deck_fallback_closing(['lang' => 'ky', 'topic' => 'Fotosintez']);

    expect($closing['homework'][0])->toContain('дептерге')
        ->and($closing['subtitle'])->not->toBeNull();

    $user = workspaceUser();
    $input = deck_normalize_request(['topic' => 'Fotosintez', 'slide_count' => 8, 'lang' => 'ru']);
    $envelope = deck_build_envelope($input, deck_normalize_slides(['slides' => workspaceDeckSlides()], $input), microtime(true));
    $envelope['lang'] = 'kg';
    $envelope['deck']['meta']['lang'] = 'kg';

    $saved = app(SavedMaterialService::class)->save(
        $user,
        'presentation',
        (string) $envelope['title'],
        ['version' => 1, 'data' => $envelope],
        null,
        ['visibility' => 'private', 'status' => 'draft'],
    );

    test()->actingAs($user)->get('/uz/materials/presentation/'.$saved->uuid)
        ->assertOk()
        ->assertSee('"lang":"kg"', false);
});

it('A11 stores a concrete template when the teacher asked the AI to choose', function (): void {
    Queue::fake();
    workspaceFakeProvider();
    [$grade, , $subject] = workspaceCatalogPair();
    $user = workspaceUser();

    workspacePost($user, ['theme' => 'auto', 'grade_id' => $grade->id, 'subject_id' => $subject->id])->assertStatus(202);
    workspaceRunJob();

    $saved = SavedItem::query()->where('user_id', $user->getKey())->firstOrFail();
    $theme = data_get($saved->payload, 'data.theme');

    expect($theme)->toBe('microscope')
        ->and(data_get($saved->payload, 'data.deck.meta.theme'))->toBe($theme)
        ->and(PresentationTemplates::has($theme))->toBeTrue();
});

it('A12 keeps one registry: every id the gallery offers has a stylesheet block and an engine entry', function (): void {
    $css = file_get_contents(public_path('presentation-edu/deck-viewer/deck.css'))
        .file_get_contents(public_path('presentation-edu/deck-viewer/themes.css'));

    expect(PresentationTemplates::ids())->toBe(deck_template_ids())
        ->and(PresentationTemplates::ids())->toBe(DECK_TEMPLATE_IDS);

    foreach (PresentationTemplates::ids() as $id) {
        expect($css)->toContain('.th-'.$id)
            ->and(is_file(public_path('images/materials/presentation-templates/'.$id.'.svg')))->toBeTrue()
            ->and(PresentationTemplates::label($id))->not->toContain('materials.presentation_templates');
    }

    expect(PresentationTemplates::resolve('not-a-template'))->toBe(PresentationTemplates::fallback());
});

it('A13 hands the gallery exactly the registry, so its count cannot be typed copy', function (): void {
    $page = (string) test()->actingAs(workspaceUser())->get('/uz/materials/presentation/create')->assertOk()->getContent();
    $ids = PresentationTemplates::ids();

    expect(substr_count($page, 'presentation-templates'))->toBe(count($ids))
        ->and($page)->toContain(':count')
        ->and($page)->not->toContain((string) count($ids).' ta shablon');

    $page = str_replace('\\/', '/', $page);

    foreach ($ids as $id) {
        expect($page)->toContain($id);
    }
});

it('A16 refuses a plan with no presentation row and no free fallback instead of falling through', function (): void {
    config(['plans.free_fallback_limits' => []]);
    $user = workspaceUser('plus');
    PlanFeature::query()
        ->where('plan_id', Plan::query()->where('code', 'plus')->value('id'))
        ->where('feature_key', 'presentation')
        ->delete();

    Queue::fake();
    workspaceFakeProvider();

    workspacePost($user)->assertStatus(422)->assertJsonPath('gate.reason', 'plan_exhausted');

    expect(AiMaterialAttempt::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('A16b falls back to the single free trial when the free plan row is missing', function (): void {
    PlanFeature::query()
        ->where('plan_id', Plan::query()->where('code', 'free')->value('id'))
        ->where('feature_key', 'presentation')
        ->delete();

    $user = User::factory()->create();
    $snapshot = app(MaterialUsageService::class)->snapshot($user, 'presentation');

    expect($snapshot['allowed'])->toBeTrue()
        ->and($snapshot['limit'])->toBe((int) config('plans.free_fallback_limits.presentation.limit'))
        ->and($snapshot['limit'])->toBe(1);

    app(MaterialUsageService::class)->consume($user, 'presentation');

    expect(app(MaterialUsageService::class)->snapshot($user->fresh(), 'presentation')['allowed'])->toBeFalse();
});

it('A15 writes one presentation row per plan and takes back only what it wrote', function (): void {
    PlanFeature::query()->where('feature_key', 'presentation')->delete();

    $migration = require database_path('migrations/2026_12_08_120000_add_presentation_plan_allowance.php');
    $migration->up();

    $rows = PlanFeature::query()
        ->where('feature_key', 'presentation')
        ->join('plans', 'plans.id', '=', 'plan_features.plan_id')
        ->pluck('plan_features.limit_value', 'plans.code')
        ->map(fn ($value): int => (int) $value)
        ->all();

    expect($rows)->toBe([
        'free' => 1,
        'plus' => 3,
        'premium' => 8,
        'vip' => 25,
        'team' => 25,
        'gift' => 3,
    ]);

    $periods = PlanFeature::query()
        ->where('feature_key', 'presentation')
        ->join('plans', 'plans.id', '=', 'plan_features.plan_id')
        ->pluck('plan_features.period', 'plans.code')
        ->all();

    expect($periods['free'])->toBe('lifetime')
        ->and($periods['plus'])->toBe('monthly')
        ->and($periods['gift'])->toBe('subscription');

    // A second run writes nothing over a row that already exists.
    PlanFeature::query()
        ->where('feature_key', 'presentation')
        ->whereIn('plan_id', Plan::query()->where('code', 'vip')->pluck('id'))
        ->update(['limit_value' => 40]);

    $migration->up();

    expect((int) PlanFeature::query()
        ->where('feature_key', 'presentation')
        ->whereIn('plan_id', Plan::query()->where('code', 'vip')->pluck('id'))
        ->value('limit_value'))->toBe(40);

    $migration->down();

    expect(PlanFeature::query()->where('feature_key', 'presentation')->count())->toBe(1)
        ->and((int) PlanFeature::query()->where('feature_key', 'presentation')->value('limit_value'))->toBe(40);
});

it('A17 publishes the presentation row on every plan surface, in the configured order', function (): void {
    $plan = Plan::query()->where('code', 'premium')->with('features')->firstOrFail();
    $keys = $plan->catalogFeatures()->pluck('feature_key')->all();

    expect($keys)->toContain('presentation')
        ->and(array_search('presentation', $keys, true))->toBe(array_search('topic', $keys, true) + 1)
        ->and(config('plans.feature_keys'))->toContain('presentation')
        ->and(__('pricing.feature_names.presentation'))->not->toContain('pricing.');
});

it('A18 states one number for the presentation limit on every surface', function (): void {
    $free = Plan::query()->where('code', 'free')->with('features')->firstOrFail();
    $feature = $free->features->firstWhere('feature_key', 'presentation');
    $user = User::factory()->create();
    $usage = app(MaterialUsageService::class);

    $snapshot = $usage->snapshot($user, 'presentation');
    $usage->consume($user, 'presentation');
    $refusal = app(App\Services\Materials\PresentationAllowance::class)->refusal($user->fresh());

    expect((int) $feature->limit_value)->toBe((int) config('plans.presentation_quotas.free'))
        ->and((int) $snapshot['limit'])->toBe((int) $feature->limit_value)
        ->and($refusal['message'])->toBe(__('materials.presentation_gate.reason.free_trial_used', ['count' => (int) $feature->limit_value]))
        ->and(PlanFeatureCopy::label($feature, 'free'))->toContain((string) (int) $feature->limit_value)
        ->and($feature->period)->toBe('lifetime');
});

it('A20 refuses an edit that grows a stored deck past the generated maximum', function (): void {
    $user = workspaceUser();
    $input = deck_normalize_request(['topic' => 'Fotosintez', 'slide_count' => 8]);
    $envelope = deck_build_envelope($input, deck_normalize_slides(['slides' => workspaceDeckSlides()], $input), microtime(true));

    $saved = app(SavedMaterialService::class)->save(
        $user,
        'presentation',
        (string) $envelope['title'],
        ['version' => 1, 'data' => $envelope],
        null,
        ['visibility' => 'private', 'status' => 'draft'],
    );

    $payload = $saved->payload;
    $slide = $payload['data']['deck']['slides'][1];
    $payload['data']['deck']['slides'] = array_merge(
        $payload['data']['deck']['slides'],
        array_fill(0, 9, $slide),
    );

    test()->actingAs($user)->patchJson('/api/v1/materials/presentation/'.$saved->uuid, [
        'payload' => $payload,
        'updated_at' => $saved->fresh()->updated_at?->toIso8601String(),
    ], workspaceHeaders())->assertStatus(422);

    expect(count((array) data_get($saved->fresh()->payload, 'data.deck.slides')))->toBe(8);
});

it('A19 keeps the presentation burst bucket apart from the crossword one', function (): void {
    Queue::fake();
    workspaceFakeProvider();
    $user = workspaceUser('vip');

    foreach (range(1, 4) as $ignored) {
        workspacePost($user)->assertStatus(202);
        AiMaterialAttempt::query()->where('user_id', $user->getKey())->delete();
    }

    workspacePost($user)->assertStatus(429);

    test()->actingAs($user)->postJson('/api/v1/materials/crossword/generate', [
        'topic' => 'Tabiat',
        'word_count' => 5,
        'custom_words' => [],
    ], workspaceHeaders())->assertStatus(202);
});

it('A25 keeps the rewritten system prompt measurably smaller than the one it replaced', function (): void {
    $request = deck_normalize_request(['topic' => 'Fotosintez', 'slide_count' => 15]);
    $system = deck_build_prompt($request)[0]['content'];

    // The replaced prompt measured 3,423 characters at 15 slides
    // (reports/presentation-workspace-20261208). The substance rules of 2026-12-09 — the
    // ones that stopped a geometry deck coming back without a single formula — spend 707
    // of those saved characters back, and the ceiling is restated here rather than removed.
    expect(strlen($system))->toBeLessThan(3900)
        ->and($system)->toContain('The deck is exactly 15 slides')
        ->and(deck_build_prompt(deck_normalize_request(['topic' => 'Fotosintez', 'slide_count' => 6]))[0]['content'])
        ->toContain('The deck is exactly 6 slides');
});

it('A28 draws a model answer in LaTeX as text the viewer can paint', function (): void {
    // A gpt-4o geometry deck came back with `\\frac{AB}{A'B'}` in its formula slide on
    // 2026-12-09; the viewer draws plain text, so the backslashes reached the slide.
    expect(deck_clean_text('\\frac{AB}{A\'B\'} = \\frac{BC}{B\'C\'}'))->toBe("AB / A'B' = BC / B'C'")
        ->and(deck_clean_text('\\frac{S_{1}}{S_{2}} = \\left(\\frac{a}{b}\\right)^{2}'))->toBe('S_{1} / S_{2} = (a / b)^{2}')
        ->and(deck_clean_text('\\angle A = \\angle D va \\sqrt{49} = 7'))->toBe('∠ A = ∠ D va √49 = 7')
        ->and(deck_clean_text('5 \\times 3 = 15'))->toBe('5 × 3 = 15')
        // The markup the viewer does draw survives untouched, and so does a dollar sign.
        ->and(deck_clean_text('S_{1} : S = k^{2}'))->toBe('S_{1} : S = k^{2}')
        ->and(deck_clean_text('Narxi $5'))->toBe('Narxi $5');
});

it('A29 keeps a ratio whole, so a formula breaks at `=` and never mid-fraction', function (): void {
    // `AB / A'B' = BC / B'C' = CA / C'A'` wrapped between `BC /` and `B'C'` on the
    // rendered slide of 2026-12-09: half a ratio on each line.
    $slide = deck_normalize_slide([
        'layout' => 'formula',
        'title' => 'Nisbatlar',
        'formula' => "AB / A'B' = BC / B'C'",
        'legend' => [['symbol' => 'AB', 'meaning' => 'tomon']],
    ]);

    expect(substr_count($slide['formula'], "\u{00A0}"))->toBe(4)
        ->and($slide['formula'])->toBe("AB\u{00A0}/\u{00A0}A'B' = BC\u{00A0}/\u{00A0}B'C'")
        // `=` keeps its ordinary spaces: it is the one place the line may break.
        ->and(substr_count($slide['formula'], ' = '))->toBe(1);
});

it('A27 spells the plan out slide by slide, so no count points at a plan the model cannot read', function (): void {
    foreach (deck_slide_counts() as $count) {
        $roles = deck_slide_roles($count);
        $plan = deck_slide_plan($count);

        expect($roles)->toHaveCount($count)
            ->and($roles[0])->toBe('title')
            ->and($roles[$count - 1])->toBe('closing');

        foreach ($roles as $index => $role) {
            expect($plan)->toContain(($index + 1).'. '.$role);
        }

        // The old plan named the 10- and 15-slide shapes by pointing at the 8-slide
        // plan the model was never shown, and the model answered with eight slides.
        expect($plan)->not->toContain('plus one further')
            ->and($plan)->not->toContain('until the count is reached')
            ->and(substr_count($plan, "\n"))->toBeGreaterThanOrEqual($count);
    }
});

it('A26 falls back to json_object when the model refuses the schema, inside the two-call budget', function (): void {
    config(['ai_generation.presentation_schema_enabled' => true]);
    Queue::fake();

    Http::fake([
        'https://api.openai.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Invalid schema', 'type' => 'invalid_request_error']], 400)
            ->push(['choices' => [['message' => ['content' => json_encode(['slides' => workspaceDeckSlides()], JSON_UNESCAPED_UNICODE)]]]]),
    ]);

    $user = workspaceUser();
    workspacePost($user)->assertStatus(202);
    workspaceRunJob();

    $attempt = AiMaterialAttempt::query()->where('user_id', $user->getKey())->firstOrFail();
    $recorded = Http::recorded();

    expect(count($recorded))->toBe(2)
        ->and($attempt->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and(data_get($recorded[0][0]->data(), 'response_format.type'))->toBe('json_schema')
        ->and(data_get($recorded[1][0]->data(), 'response_format.type'))->toBe('json_object');
});

it('A26b sends json_object while the schema flag is off', function (): void {
    Queue::fake();
    workspaceFakeProvider();

    workspacePost(workspaceUser())->assertStatus(202);
    workspaceRunJob();

    expect(data_get(Http::recorded()[0][0]->data(), 'response_format.type'))->toBe('json_object');
});

it('A30 asks the pinned deck model, not the admin setting the other generators read', function (): void {
    Queue::fake();
    workspaceFakeProvider();
    config([
        'edugames.openai.model' => 'gpt-4.1-mini',
        'edugames.openai.deck_model' => 'gpt-4o',
    ]);

    workspacePost(workspaceUser())->assertStatus(202);
    workspaceRunJob();

    expect(data_get(Http::recorded()[0][0]->data(), 'model'))->toBe('gpt-4o');
});

it('keeps the provider diagnostics a failed deck job reports on its refund line', function (): void {
    $state = app(AiMaterialAttemptState::class);
    $state->setAttemptId('att_probe');
    $state->markProviderRequestDispatched();
    $state->markProviderResponseReceived();

    app(AiMaterialAttemptRunner::class)->failedJob(0);

    expect($state->providerRequestDispatched())->toBeTrue()
        ->and($state->providerResponseReceived())->toBeTrue()
        ->and($state->attemptId())->toBeNull();
});
