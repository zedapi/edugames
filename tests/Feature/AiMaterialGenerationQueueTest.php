<?php

use App\Jobs\RunAiMaterialGeneration;
use App\Models\AiMaterialAttempt;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\FeatureCredit;
use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\SavedItem;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Materials\AiGenerationConfig;
use App\Services\Materials\AiGenerationMeter;
use App\Services\Materials\AiMaterialAttemptRunner;
use Database\Seeders\PlansSeeder;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
    config(['edugames.openai.crossword_key' => 'sk-crossword-test']);
});

afterEach(function (): void {
    set_time_limit(0);
});

function queueUser(): User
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

function fakeCrosswordWords(): void
{
    Http::fake([
        'https://api.openai.com/*' => Http::response(['output_text' => json_encode(['words' => [
            ['word' => 'daraxt', 'clue' => 'Yogoch osimlik'],
            ['word' => 'daryo', 'clue' => 'Oqar suv'],
            ['word' => 'tog', 'clue' => 'Baland joy'],
            ['word' => 'kitob', 'clue' => 'Oqiladigan narsa'],
            ['word' => 'maktab', 'clue' => 'Oquv joyi'],
            ['word' => 'quyosh', 'clue' => 'Osmondagi yulduz'],
            ['word' => 'dengiz', 'clue' => 'Katta suv'],
        ]])]),
    ]);
}

function postCrossword(User $user): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->postJson('/api/v1/materials/crossword/generate', [
        'topic' => 'Tabiat',
        'word_count' => 5,
        'custom_words' => [],
    ]);
}

function makeAttempt(User $user, array $overrides = []): AiMaterialAttempt
{
    $createdAt = $overrides['created_at'] ?? null;
    unset($overrides['created_at']);

    $attempt = AiMaterialAttempt::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'kind' => AiMaterialAttempt::KIND_CROSSWORD,
        'status' => AiMaterialAttempt::STATUS_QUEUED,
        'locale' => 'uz',
    ], $overrides));

    if ($createdAt !== null) {
        $attempt->forceFill(['created_at' => $createdAt])->saveQuietly();
    }

    return $attempt;
}

function queueTopicCatalog(): array
{
    $grade = EducationGrade::query()->create([
        'source_uuid' => 'grade-ai-queue-5',
        'number' => 5,
        'code' => 'grade-5',
        'name' => 'Grade 5',
        'is_active' => true,
        'sort_order' => 5,
    ]);

    $subject = EducationSubject::query()->create([
        'source_uuid' => 'subject-ai-queue-science',
        'grade_id' => $grade->id,
        'code' => 'science-5',
        'name' => 'Science',
        'slug' => 'science-5',
        'name_en' => 'Science',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    return compact('grade', 'subject');
}

function crosswordUsedCount(User $user): int
{
    return (int) (app(App\Services\Materials\CrosswordUsageService::class)->snapshot($user)['used'] ?? 0);
}

it('answers 202 and sends nothing to the provider during the request', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();

    postCrossword($user)
        ->assertStatus(202)
        ->assertJsonPath('status', 'queued')
        ->assertJsonPath('usage.used', 1)
        ->assertJsonStructure(['attempt_id', 'channel', 'poll_url', 'poll_interval_ms', 'message']);

    Http::assertNothingSent();
    Queue::assertPushed(RunAiMaterialGeneration::class, 1);
    expect(AiMaterialAttempt::query()->where('status', AiMaterialAttempt::STATUS_QUEUED)->count())->toBe(1);
});

it('dispatches the job with one try, a configured timeout and no retryUntil', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();
    postCrossword($user)->assertStatus(202);

    $job = null;
    Queue::assertPushed(RunAiMaterialGeneration::class, function (RunAiMaterialGeneration $pushed) use (&$job): bool {
        $job = $pushed;

        return true;
    });

    // Read the real serialised payload, not the job object: the payload is what the worker
    // reads back, and it takes the timeout *property* at dispatch.
    $queue = new Illuminate\Queue\SyncQueue;
    $queue->setContainer(app());
    $method = new ReflectionMethod($queue, 'createPayload');
    $method->setAccessible(true);
    $payload = json_decode($method->invoke($queue, $job, 'ai-generation'), true);

    expect($payload['maxTries'])->toBe(1)
        ->and($payload['retryUntil'])->toBeNull()
        ->and($payload['timeout'])->toBe(AiGenerationConfig::jobTimeoutSeconds());
});

it('keeps the timing chain ordered in resolved config and refuses to run when it is not', function (): void {
    config(['ai_generation.queue.connection' => 'ai-generation']);

    expect(AiGenerationConfig::longestDeadlineSeconds())->toBeLessThan(AiGenerationConfig::jobTimeoutSeconds())
        ->and(AiGenerationConfig::jobTimeoutSeconds())->toBeLessThan(AiGenerationConfig::leaseSeconds())
        ->and(AiGenerationConfig::leaseSeconds())->toBeLessThan(AiGenerationConfig::queueRetryAfterSeconds())
        ->and(AiGenerationConfig::leaseSeconds())->toBeLessThan(AiGenerationConfig::maxWaitSeconds())
        ->and(AiGenerationConfig::timingChainIsValid())->toBeTrue();

    // Each inequality is violated on its own, so no term can mask another.
    config(['ai_generation.max_wait_seconds' => 100000]);
    config(['ai_generation.lease_seconds' => AiGenerationConfig::queueRetryAfterSeconds() + 1]);
    expect(AiGenerationConfig::timingChainIsValid())->toBeFalse();

    config(['ai_generation.lease_seconds' => 210, 'ai_generation.max_wait_seconds' => 100]);
    expect(AiGenerationConfig::timingChainIsValid())->toBeFalse();

    config(['ai_generation.max_wait_seconds' => 400, 'ai_generation.job_timeout_seconds' => 500]);
    expect(AiGenerationConfig::timingChainIsValid())->toBeFalse();

    $user = queueUser();
    $attempt = makeAttempt($user);
    fakeCrosswordWords();

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5], []);

    Http::assertNothingSent();
    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_FAILED);
});

it('refuses at the boundary under a broken timing chain instead of reserving a month', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();
    config(['ai_generation.job_timeout_seconds' => AiGenerationConfig::leaseSeconds() + 1]);

    postCrossword($user)
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', __('materials.errors.ai_not_configured'));

    Http::assertNothingSent();
    Queue::assertNothingPushed();
    expect(AiMaterialAttempt::query()->count())->toBe(0)
        ->and(crosswordUsedCount($user))->toBe(0);

    // The branch the refusal must not take: a grid the teacher's own words already fill never
    // reaches the provider, so it keeps answering while the configuration is broken.
    $this->actingAs($user)->postJson('/api/v1/materials/crossword/generate', [
        'topic' => 'Matematika',
        'word_count' => 5,
        'custom_words' => [
            ['word' => 'son', 'clue' => 'Hisoblash birligi'],
            ['word' => 'raqam', 'clue' => 'Yozuv belgisi'],
            ['word' => 'misol', 'clue' => 'Yechim talab qiladigan savol'],
            ['word' => 'amal', 'clue' => 'Hisoblash harakati'],
            ['word' => 'shakl', 'clue' => "Geometrik ko'rinish"],
        ],
    ])->assertOk();

    Http::assertNothingSent();
});

it('returns the finished material to the owner and 404 to everyone else', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    $accepted = postCrossword($user)->assertStatus(202);
    $pollUrl = (string) $accepted->json('poll_url');

    $this->actingAs($user)->getJson($pollUrl)
        ->assertOk()
        ->assertJsonPath('status', 'completed')
        ->assertJsonPath('data.metadata.topic', 'Tabiat')
        ->assertJsonStructure(['saved', 'view_url', 'usage']);

    $this->actingAs(queueUser())->getJson($pollUrl)->assertNotFound();
    $this->actingAs($user)->getJson('/api/v1/materials/attempts/'.Str::ulid())->assertNotFound();

    AiMaterialAttempt::query()->delete();
    $this->actingAs($user)->getJson($pollUrl)->assertNotFound();
});

it('stops reporting success once the completed material has been deleted', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    $pollUrl = (string) postCrossword($user)->assertStatus(202)->json('poll_url');

    $this->actingAs($user)->getJson($pollUrl)
        ->assertOk()
        ->assertJsonPath('status', 'completed');

    SavedItem::query()->where('user_id', $user->getKey())->delete();

    // Not `completed` with no material: the page navigates on a completed status, and
    // there is no longer anything to navigate to. The header is the one `jsonHeaders()`
    // sends from the page, so the sentence is asserted in the locale she reads.
    $this->actingAs($user)->getJson($pollUrl, ['X-Locale' => 'uz'])
        ->assertOk()
        ->assertJsonPath('status', 'superseded')
        // Not the timeout sentence: it finished, was paid for, and asking her to try again
        // invites a second charge against the daily meter and the monthly quota.
        ->assertJsonPath('message', "Material tayyorlangan, lekin keyin Saqlangan materiallar bo'limidan o'chirilgan.")
        ->assertJsonMissingPath('view_url')
        ->assertJsonMissingPath('data');
});

it('saves the material even when the request did not ask for it (O-272)', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    postCrossword($user)->assertStatus(202);

    expect(SavedItem::query()->where('user_id', $user->getKey())->where('item_type', 'crossword')->count())->toBe(1);
});

it('makes no provider call when the job runs again after the attempt finished', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    postCrossword($user)->assertStatus(202);

    $attempt = AiMaterialAttempt::query()->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED);

    Http::fake();
    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5], []);

    Http::assertNothingSent();
    expect(SavedItem::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('claims an attempt once when two runs race on the same row', function (): void {
    $user = queueUser();
    $attempt = makeAttempt($user, ['status' => AiMaterialAttempt::STATUS_RUNNING, 'lease_token' => (string) Str::uuid(), 'lease_expires_at' => now()->addMinutes(5)]);
    fakeCrosswordWords();

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5], []);

    Http::assertNothingSent();
    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_RUNNING);
});

it('refunds a swept attempt exactly once, however many writers try', function (): void {
    $user = queueUser();
    // Two reservations, one failing attempt: a second refund would hand back an
    // allowance the teacher still owes, which a floor-at-zero rollback would hide.
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    expect(crosswordUsedCount($user))->toBe(2);

    $attempt = makeAttempt($user, [
        'status' => AiMaterialAttempt::STATUS_RUNNING,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => now()->subMinutes(10),
        'meter_spent_at' => now()->subMinutes(10),
        'created_at' => now()->subSeconds(AiGenerationConfig::maxWaitSeconds() + 60),
    ]);

    $runner = app(AiMaterialAttemptRunner::class);
    $runner->timedOut((int) $attempt->getKey());
    $runner->failedJob((int) $attempt->getKey());
    $runner->failedJob((int) $attempt->getKey());

    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and($attempt->fresh()->quota_refunded_at)->not->toBeNull()
        ->and(crosswordUsedCount($user))->toBe(1);
});

it('leaves an old attempt alone while a worker still holds its lease', function (): void {
    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);

    // A job claimed late in a backlog: older than max_wait, still inside its lease.
    $attempt = makeAttempt($user, [
        'status' => AiMaterialAttempt::STATUS_RUNNING,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => now()->addMinutes(2),
        'created_at' => now()->subSeconds(AiGenerationConfig::maxWaitSeconds() + 60),
    ]);

    $this->artisan('ai-materials:sweep')->assertExitCode(0);

    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_RUNNING)
        ->and($attempt->fresh()->quota_refunded_at)->toBeNull()
        ->and(crosswordUsedCount($user))->toBe(1);
});

it('sweeps a queued attempt older than max_wait without spending the meter', function (): void {
    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);

    $attempt = makeAttempt($user, [
        'created_at' => now()->subSeconds(AiGenerationConfig::maxWaitSeconds() + 60),
    ]);

    $this->artisan('ai-materials:sweep')->assertExitCode(0);

    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and($attempt->fresh()->meter_spent_at)->toBeNull()
        ->and(crosswordUsedCount($user))->toBe(0)
        ->and(app(AiGenerationMeter::class)->accountSpent($user->getKey()))->toBe(0);
});

it('spends the daily meter into the bucket the throttle reads, in the same window', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    postCrossword($user)->assertStatus(202);

    // Built the way ThrottleRequests builds it - md5($limiterName.$limit->key) - so the
    // expectation never travels through the helper it is pinning.
    $bucket = md5('materials.crossword.generate'.'materials.ai.generate.daily|'.$user->getKey());

    expect(RateLimiter::attempts($bucket))->toBe(1)
        ->and(app(AiGenerationMeter::class)->accountSpent($user->getKey()))->toBe(1)
        ->and(RateLimiter::availableIn($bucket))->toBeLessThanOrEqual(AiGenerationMeter::decaySeconds());
});

it('spends one daily allowance when the first api key is refused and the second answers', function (): void {
    config([
        'edugames.openai.crossword_key' => 'sk-dead-key',
        'edugames.openai.topic_key' => 'sk-live-key',
    ]);

    Http::fakeSequence('https://api.openai.com/*')
        ->push(['error' => ['message' => 'invalid key']], 401)
        ->push(['output_text' => json_encode(['words' => [
            ['word' => 'daraxt', 'clue' => 'Yogoch osimlik'],
            ['word' => 'daryo', 'clue' => 'Oqar suv'],
            ['word' => 'tog', 'clue' => 'Baland joy'],
            ['word' => 'kitob', 'clue' => 'Oqiladigan narsa'],
            ['word' => 'maktab', 'clue' => 'Oquv joyi'],
            ['word' => 'quyosh', 'clue' => 'Osmondagi yulduz'],
            ['word' => 'dengiz', 'clue' => 'Katta suv'],
        ]])]);

    $user = queueUser();
    postCrossword($user)->assertStatus(202);

    expect(AiMaterialAttempt::query()->firstOrFail()->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and(app(AiGenerationMeter::class)->accountSpent($user->getKey()))->toBe(1);
});

it('spends the daily meter once per attempt however often the spend seam is reached', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    $attempt = makeAttempt($user);

    $runner = app(AiMaterialAttemptRunner::class);
    $runner->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5, 'custom_words' => []], []);

    expect($attempt->fresh()->meter_spent_at)->not->toBeNull();

    // A second pass over the same attempt - a re-delivery, a sweep racing the worker -
    // must not buy the provider a second allowance.
    $spend = new ReflectionMethod($runner, 'spendMeter');
    $spend->setAccessible(true);
    $spend->invoke($runner, $attempt->fresh());
    $spend->invoke($runner, $attempt->fresh());

    expect(app(AiGenerationMeter::class)->accountSpent($user->getKey()))->toBe(1);
});

it('refuses an out-of-quota generation with the same 422 the synchronous path gave', function (): void {
    Queue::fake();
    Http::fake();

    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'free')->firstOrFail();
    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => now(),
        'ends_at' => now()->copy()->addMonths(3)->endOfDay(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->copy()->addMonth()->endOfDay(),
    ]);

    $limit = (int) app(App\Services\Materials\CrosswordUsageService::class)->snapshot($user)['limit'];

    foreach (range(1, $limit) as $ignored) {
        postCrossword($user)->assertStatus(202);
        AiMaterialAttempt::query()->update(['status' => AiMaterialAttempt::STATUS_COMPLETED, 'in_flight_owner' => null]);
    }

    postCrossword($user)
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', __('materials.errors.limit_reached'));

    Http::assertNothingSent();
});

it('refuses a second generation while one is still in flight (OD-2)', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();
    postCrossword($user)->assertStatus(202);

    postCrossword($user)
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.ai_in_flight'));

    expect(AiMaterialAttempt::query()->count())->toBe(1)
        ->and(crosswordUsedCount($user))->toBe(1);
});

it('frees the teacher\'s in-flight slot when the generation completes, so the next one is accepted', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    postCrossword($user)->assertStatus(202);

    expect(AiMaterialAttempt::query()->firstOrFail()->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED);

    // Nothing is terminalised by hand and the provider answers enough words, so the attempt
    // really completes: an unreleased slot makes the unique index refuse this teacher for ever.
    postCrossword($user)->assertStatus(202);

    expect(AiMaterialAttempt::query()->where('status', AiMaterialAttempt::STATUS_COMPLETED)->count())->toBe(2)
        ->and(AiMaterialAttempt::query()->whereNotNull('in_flight_owner')->count())->toBe(0)
        ->and(SavedItem::query()->where('user_id', $user->getKey())->where('item_type', 'crossword')->count())->toBe(2)
        ->and(crosswordUsedCount($user))->toBe(2);
});

// OD-2 refuses a second generation for the same teacher before the account bound is read,
// so the account bound carries no in-flight term; the platform term is the one that closes
// the accepted-but-unrun overshoot SEC-02 had bounded by worker count.
it('still refuses a second generation when the one in flight was accepted yesterday', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();
    makeAttempt($user, ['created_at' => now()->subDay()->subHours(2)]);

    postCrossword($user)
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.ai_in_flight'));

    expect(AiMaterialAttempt::query()->count())->toBe(1);
});

it('counts in-flight attempts against the daily platform ceiling', function (): void {
    config(['edugames.openai.daily_platform_limit' => 1]);
    Queue::fake();
    fakeCrosswordWords();

    postCrossword(queueUser())->assertStatus(202);

    expect(app(AiGenerationMeter::class)->platformSpent())->toBe(0);

    postCrossword(queueUser())
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.ai_not_configured'));

    expect(AiMaterialAttempt::query()->count())->toBe(1);
});

it('refuses to admit a generation it cannot serialise against another', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();
    $held = Cache::lock('materials.ai.admission', 10);
    expect($held->get())->toBeTrue();

    config(['ai_generation.admission_lock_wait_seconds' => 0]);

    postCrossword($user)
        ->assertStatus(503)
        ->assertJsonPath('message', __('materials.errors.ai_dispatch_failed'));

    expect(AiMaterialAttempt::query()->count())->toBe(0)
        ->and(crosswordUsedCount($user))->toBe(0);

    $held->release();
});

it('supersedes a queued attempt when the kill switch went off before it ran (OD-6)', function (): void {
    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    $attempt = makeAttempt($user);
    fakeCrosswordWords();

    config(['edugames.openai.generation_enabled' => false]);

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5], []);

    Http::assertNothingSent();
    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_SUPERSEDED)
        ->and($attempt->fresh()->meter_spent_at)->toBeNull()
        ->and(crosswordUsedCount($user))->toBe(0);
});

it('supersedes a queued attempt when the day filled before it ran (OD-6)', function (): void {
    config(['edugames.openai.daily_generation_limit' => 1]);

    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    $attempt = makeAttempt($user);
    fakeCrosswordWords();

    app(AiGenerationMeter::class)->spend($user->getKey());

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5], []);

    Http::assertNothingSent();
    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_SUPERSEDED)
        ->and($attempt->fresh()->meter_spent_at)->toBeNull()
        ->and(crosswordUsedCount($user))->toBe(0);
});

it('stores the failure message in the teacher\'s locale, not the worker\'s', function (): void {
    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);

    $attempt = makeAttempt($user, [
        'locale' => 'ru',
        'created_at' => now()->subSeconds(AiGenerationConfig::maxWaitSeconds() + 60),
    ]);

    $this->artisan('ai-materials:sweep')->assertExitCode(0);

    expect($attempt->fresh()->error_message)
        ->toBe(trans('materials.errors.ai_timeout', [], 'ru'))
        ->not->toBe(trans('materials.errors.ai_timeout', [], 'uz'));
});

it('gives the client a sentence pointing at the saved-materials list, not the failed attempt\'s one', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();
    $accepted = postCrossword($user)->assertStatus(202);
    $attempt = AiMaterialAttempt::query()->latest('id')->firstOrFail();

    // The client gives up at max_wait while the sweep's own cutoff is still up to a minute
    // away, so the sentence it shows there may not be the one a failed attempt stores: the
    // generation is still running and a finished one is always saved (O-272).
    $giveUp = (string) __('materials.errors.ai_wait_ended');

    expect($giveUp)->not->toBe((string) __('materials.errors.ai_timeout'));

    // The surface, in every locale: the three sentences name the section the navigation
    // and the page heading name, and they carry that name so the toast can link it. One
    // term per surface, read from the two keys that already hold it.
    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        $section = (string) trans('materials.saved_title', [], $locale);

        expect((string) trans('navigation.saved_materials', [], $locale))->toBe($section);

        foreach (['ai_wait_ended', 'ai_material_removed', 'ai_in_flight'] as $key) {
            expect((string) trans('materials.errors.'.$key, [], $locale))->toContain($section);
        }
    }

    // The counter the refund actually gives back is the plan's, never the daily AI meter,
    // so the sentence names it with the plan surface's own term in every locale.
    foreach (['en' => 'plan limit', 'uz' => 'tarif limit', 'ru' => 'лимит вашего тарифа', 'de' => 'Tariflimit', 'es' => 'límite del plan'] as $locale => $term) {
        expect((string) trans('materials.errors.ai_wait_ended', [], $locale))->toContain($term);
    }

    $accepted->assertJsonPath('timeout_message', $giveUp);
    $this->actingAs($user)->getJson('/api/v1/materials/attempts/'.$attempt->public_id)
        ->assertOk()
        ->assertJsonPath('timeout_message', $giveUp);

    app(AiMaterialAttemptRunner::class)->timedOut((int) $attempt->getKey());

    $this->actingAs($user)->getJson('/api/v1/materials/attempts/'.$attempt->public_id)
        ->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('message', (string) __('materials.errors.ai_timeout'));
});

it('tells a teacher whose own day filled why, not that generation is unavailable (OD-6)', function (): void {
    config(['edugames.openai.daily_generation_limit' => 1]);

    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    $attempt = makeAttempt($user);
    fakeCrosswordWords();

    app(AiGenerationMeter::class)->spend($user->getKey());

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5], []);

    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_SUPERSEDED)
        ->and($attempt->fresh()->superseded_reason)->toBe('account_day_spent')
        ->and($attempt->fresh()->error_message)->toBe((string) __('materials.errors.daily_ai_limit_reached'));
});

it('refuses an over-polled status endpoint through the shared API limiter body', function (): void {
    config(['ai_generation.status_limit_per_minute' => 2]);

    $user = queueUser();
    $attempt = makeAttempt($user);
    $url = '/api/v1/materials/attempts/'.$attempt->public_id;

    foreach (range(1, 2) as $ignored) {
        $this->actingAs($user)->getJson($url)->assertOk();
    }

    $this->actingAs($user)->getJson($url)
        ->assertStatus(429)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'too_many_attempts')
        ->assertJsonPath('message_key', 'auth.messages.too_many_attempts')
        ->assertJsonStructure(['retry_after']);
});

it('reads the kill switch through the settings service, not the config a worker booted with', function (): void {
    // A queue worker snapshots config at boot and lives for an hour, so OD-6's
    // cancellation can only fire if the gate asks the live source each time.
    $this->mock(App\Services\Admin\AdminSettingsService::class, function ($mock): void {
        $mock->shouldReceive('currentValue')->with('ai.generation_enabled')->andReturn(false);
    });

    config(['edugames.openai.generation_enabled' => true]);

    expect(App\Services\Materials\AiGenerationGate::generationEnabled())->toBeFalse();
});

it('prunes only terminal attempts past the retention window', function (): void {
    $user = queueUser();
    $old = makeAttempt($user, ['status' => AiMaterialAttempt::STATUS_COMPLETED, 'created_at' => now()->subDays(AiGenerationConfig::retentionDays() + 1)]);
    $oldQueued = makeAttempt($user, ['created_at' => now()->subDays(AiGenerationConfig::retentionDays() + 1)]);
    $recent = makeAttempt($user, ['status' => AiMaterialAttempt::STATUS_COMPLETED]);

    $this->artisan('ai-materials:prune')->assertExitCode(0);
    expect(AiMaterialAttempt::query()->count())->toBe(3);

    $this->artisan('ai-materials:prune --apply')->assertExitCode(0);

    expect(AiMaterialAttempt::query()->whereKey($old->getKey())->exists())->toBeFalse()
        ->and(AiMaterialAttempt::query()->whereKey($oldQueued->getKey())->exists())->toBeTrue()
        ->and(AiMaterialAttempt::query()->whereKey($recent->getKey())->exists())->toBeTrue();
});

it('rolls its migration back and forward again', function (): void {
    $migration = require base_path('database/migrations/2026_11_18_120000_create_ai_material_attempts_table.php');

    expect(Schema::hasTable('ai_material_attempts'))->toBeTrue();

    $migration->down();
    expect(Schema::hasTable('ai_material_attempts'))->toBeFalse();

    $migration->up();

    $indexes = collect(Schema::getIndexes('ai_material_attempts'))->pluck('name')->all();

    expect(Schema::hasTable('ai_material_attempts'))->toBeTrue()
        ->and(Schema::hasColumns('ai_material_attempts', ['public_id', 'user_id', 'kind', 'status', 'in_flight_owner', 'meter_spent_at', 'quota_refunded_at']))->toBeTrue()
        ->and($indexes)->toContain(
            'ai_material_attempts_public_id_unique',
            'ai_material_attempts_in_flight_owner_unique',
            'ai_material_attempts_user_status_created_idx',
            'ai_material_attempts_status_created_idx',
            'ai_material_attempts_created_idx',
        );
});

it('refuses a second in-flight generation at the database even without the lock (DB-01)', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();
    postCrossword($user)->assertStatus(202);

    // The lock is what normally refuses this; the unique index is what guarantees it when
    // the lock's TTL expires mid-section.
    expect(fn () => makeAttempt($user, ['in_flight_owner' => (string) $user->getKey()]))
        ->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);
});

it('restores an index an interrupted deploy left behind when it runs again (DB-01)', function (): void {
    $migration = require base_path('database/migrations/2026_11_18_120000_create_ai_material_attempts_table.php');

    Schema::table('ai_material_attempts', function (Illuminate\Database\Schema\Blueprint $table): void {
        $table->dropUnique('ai_material_attempts_in_flight_owner_unique');
        $table->dropIndex('ai_material_attempts_status_created_idx');
    });

    expect(Schema::hasIndex('ai_material_attempts', 'ai_material_attempts_in_flight_owner_unique'))->toBeFalse()
        ->and(Schema::hasIndex('ai_material_attempts', 'ai_material_attempts_status_created_idx'))->toBeFalse();

    $migration->up();

    // The unique index is OD-2's only enforcement, so a re-run that returns at `hasTable`
    // would record the migration applied with the rule unenforced.
    expect(Schema::hasIndex('ai_material_attempts', 'ai_material_attempts_in_flight_owner_unique'))->toBeTrue()
        ->and(Schema::hasIndex('ai_material_attempts', 'ai_material_attempts_status_created_idx'))->toBeTrue()
        ->and(Schema::hasTable('ai_material_attempts'))->toBeTrue();
});

it('throttles both dispatching routes on the limiter name the meter hashes its bucket with', function (): void {
    $routes = app('router')->getRoutes();

    foreach (['api.materials.crossword.generate', 'api.materials.topic.generate'] as $name) {
        expect($routes->getByName($name)?->gatherMiddleware())
            ->toContain('throttle:'.AiGenerationMeter::LIMITER_NAME);
    }

    expect(RateLimiter::limiter(AiGenerationMeter::LIMITER_NAME))->not->toBeNull();
});

it('keeps the keyless topic route answering while the timing chain is broken', function (): void {
    Queue::fake();
    Http::fake();

    config([
        'edugames.openai.topic_key' => '',
        'ai_generation.job_timeout_seconds' => AiGenerationConfig::leaseSeconds() + 1,
    ]);

    expect(AiGenerationConfig::timingChainIsValid())->toBeFalse();

    $user = queueUser();
    ['grade' => $grade, 'subject' => $subject] = queueTopicCatalog();

    $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', [
        'topic_name' => 'Water cycle',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'en',
        'difficulty' => 'mixed',
        'task_count' => 3,
        'task_types' => ['single_choice'],
        'task_type_counts' => [
            'single_choice' => 3,
            'short_answer' => 0,
            'fill_blank' => 0,
        ],
    ])->assertOk()->assertJsonCount(3, 'data.tasks');

    Http::assertNothingSent();
    Queue::assertNotPushed(RunAiMaterialGeneration::class);
    expect(AiMaterialAttempt::query()->count())->toBe(0);
});

it('logs the teacher whose slot the unique index refused after the lock expired', function (): void {
    Queue::fake();
    fakeCrosswordWords();
    Log::spy();

    $user = queueUser();
    makeAttempt($user, [
        'status' => AiMaterialAttempt::STATUS_FAILED,
        'in_flight_owner' => (string) $user->getKey(),
    ]);

    postCrossword($user)
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.ai_in_flight'));

    Log::shouldHaveReceived('warning')
        ->with('materials.ai.admission_slot_taken', Mockery::on(
            fn (array $context): bool => (int) ($context['user_id'] ?? 0) === (int) $user->getKey()
        ))
        ->once();

    expect(AiMaterialAttempt::query()->count())->toBe(1)
        ->and(crosswordUsedCount($user))->toBe(0);
});

it('names the attempt and the teacher in the sweep log, not only a count', function (): void {
    Log::spy();

    $user = queueUser();
    $attempt = makeAttempt($user, [
        'created_at' => now()->subSeconds(AiGenerationConfig::maxWaitSeconds() + 60),
    ]);

    $this->artisan('ai-materials:sweep')->assertExitCode(0);

    Log::shouldHaveReceived('info')
        ->with('materials.ai.attempt_swept', Mockery::on(
            fn (array $context): bool => ($context['attempt_id'] ?? null) === $attempt->public_id
                && (int) ($context['user_id'] ?? 0) === (int) $user->getKey()
        ))
        ->once();
});

it('makes no second provider call when an operator retries an attempt already charged for (SEC-12)', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    // queue:retry resets the attempt count, so the worker reaches a row whose lease died
    // with its killed worker - and whose provider call the platform already paid for.
    $attempt = makeAttempt($user, [
        'status' => AiMaterialAttempt::STATUS_RUNNING,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => now()->subMinutes(10),
        'meter_spent_at' => now()->subMinutes(10),
    ]);

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5, 'custom_words' => []], []);

    Http::assertNothingSent();

    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_RUNNING)
        ->and(SavedItem::query()->where('user_id', $user->getKey())->count())->toBe(0);
});

it('still re-claims an expired lease the provider was never paid for (SEC-12)', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    $attempt = makeAttempt($user, [
        'status' => AiMaterialAttempt::STATUS_RUNNING,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => now()->subMinutes(10),
    ]);

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5, 'custom_words' => []], []);

    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED);
});

it('releases an in-flight slot a terminal row kept, instead of locking the teacher out (SEC-13)', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();
    $stale = makeAttempt($user, [
        'status' => AiMaterialAttempt::STATUS_FAILED,
        'in_flight_owner' => (string) $user->getKey(),
    ]);

    $this->artisan('ai-materials:sweep')->assertExitCode(0);

    postCrossword($user)->assertStatus(202);

    expect($stale->fresh()->in_flight_owner)->toBeNull()
        ->and(crosswordUsedCount($user))->toBe(1);
});

it('leaves the slot of a teacher whose generation is still in flight alone (SEC-13)', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();
    postCrossword($user)->assertStatus(202);

    $this->artisan('ai-materials:sweep')->assertExitCode(0);

    expect(AiMaterialAttempt::query()->firstOrFail()->in_flight_owner)->toBe((string) $user->getKey());

    postCrossword($user)
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.ai_in_flight'));
});

it('hands the month back when the attempt row cannot be inserted at all (SEC-14)', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();

    AiMaterialAttempt::creating(fn () => throw new RuntimeException('insert refused'));

    // The 503 comes from the controller either way; the reservation is what admission owes.
    postCrossword($user)
        ->assertStatus(503)
        ->assertJsonPath('message', __('materials.errors.ai_dispatch_failed'));

    expect(crosswordUsedCount($user))->toBe(0)
        ->and(AiMaterialAttempt::query()->count())->toBe(0);
});

it('counts an attempt accepted just before Tashkent midnight against the new day (SEC-15)', function (): void {
    config(['edugames.openai.daily_platform_limit' => 1]);
    Queue::fake();
    fakeCrosswordWords();

    $this->travelTo(Carbon::parse('2026-11-17 23:59:30'));
    makeAttempt(queueUser());

    // The attempt was accepted yesterday and spends today's bucket when it runs, so the
    // day's in-flight term reaches back one sweep window past midnight.
    $this->travelTo(Carbon::parse('2026-11-18 00:00:30'));

    postCrossword(queueUser())
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.ai_not_configured'));
});

it('encrypts the AI generation queue payload (SEC-16)', function (): void {
    expect(new RunAiMaterialGeneration(1, ['topic' => 'Tabiat'], ['ip' => '203.0.113.10']))
        ->toBeInstanceOf(ShouldBeEncrypted::class);
});

// The daily account bound has two implementations - the throttle's named limiter and
// admission's own read of the same bucket - and both answer 429 with the same sentence.
// Only the throttle's refusal carries Retry-After, so these three cases name which half
// answered instead of only that a 429 arrived.
it('refuses the account\'s spent day at admission itself, which no throttle stands in front of', function (): void {
    config(['edugames.openai.daily_generation_limit' => 1]);
    Queue::fake();
    fakeCrosswordWords();

    $user = queueUser();
    // Filled through the hash ThrottleRequests builds itself, so the fixture does not
    // travel through AiGenerationMeter::bucket().
    RateLimiter::increment(md5('materials.crossword.generate'.'materials.ai.generate.daily|'.$user->getKey()), 3600);

    $result = app(App\Services\Materials\AiGenerationAdmission::class)->admit(
        $user,
        AiMaterialAttempt::KIND_CROSSWORD,
        'uz',
        ['topic' => 'Tabiat', 'word_count' => 5, 'custom_words' => []],
        [],
    );

    expect($result->wasRefused())->toBeTrue()
        ->and($result->status)->toBe(429)
        ->and($result->message)->toBe((string) __('materials.errors.daily_ai_limit_reached'))
        ->and(AiMaterialAttempt::query()->count())->toBe(0)
        ->and(crosswordUsedCount($user))->toBe(0);

    Queue::assertNothingPushed();
});

it('answers a spent account day at the throttle, which sends the Retry-After admission cannot', function (): void {
    config(['edugames.openai.daily_generation_limit' => 1, 'edugames.openai.daily_platform_limit' => 400]);
    fakeCrosswordWords();

    $user = queueUser();
    postCrossword($user)->assertStatus(202);

    postCrossword($user)
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.daily_ai_limit_reached'))
        ->assertHeader('Retry-After');
});

it('answers a spent platform day at the throttle, which sends the Retry-After admission cannot', function (): void {
    config(['edugames.openai.daily_platform_limit' => 1, 'edugames.openai.daily_generation_limit' => 40]);
    fakeCrosswordWords();

    postCrossword(queueUser())->assertStatus(202);

    postCrossword(queueUser())
        ->assertStatus(429)
        ->assertJsonPath('message', __('materials.errors.ai_not_configured'))
        ->assertHeader('Retry-After');
});

it('spends no allowance on a queued generation the provider never saw', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    $attempt = makeAttempt($user);

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => '', 'word_count' => 5, 'custom_words' => []], []);

    Http::assertNothingSent();
    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and($attempt->fresh()->meter_spent_at)->toBeNull()
        ->and(app(AiGenerationMeter::class)->accountSpent($user->getKey()))->toBe(0)
        ->and(crosswordUsedCount($user))->toBe(0);
});

it('has already spent the meter by the time the material is persisted', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    $attempt = makeAttempt($user);
    $spentDuringPersist = null;

    SavedItem::creating(function () use ($attempt, &$spentDuringPersist): void {
        $spentDuringPersist = AiMaterialAttempt::query()->whereKey($attempt->getKey())->value('meter_spent_at');
    });

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5, 'custom_words' => []], []);

    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED)
        ->and($spentDuringPersist)->not->toBeNull();
});

it('charges and fails a generation whose worker threw after the provider was already paid', function (): void {
    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    $attempt = makeAttempt($user);

    // Outside the three refusal types the inner arm catches, so only the finally block can
    // still charge the provider call the platform already made.
    Http::fake(function (): void {
        throw new RuntimeException('worker died between the answer and the decode');
    });

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5, 'custom_words' => []], []);

    expect(app(AiGenerationMeter::class)->accountSpent($user->getKey()))->toBe(1)
        ->and($attempt->fresh()->meter_spent_at)->not->toBeNull()
        ->and($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and($attempt->fresh()->error_code)->toBe('internal_error')
        ->and($attempt->fresh()->error_message)->toBe((string) __('materials.errors.unexpected'))
        ->and(crosswordUsedCount($user))->toBe(0);
});

it('refuses to complete an attempt another worker has since re-claimed', function (): void {
    fakeCrosswordWords();

    $user = queueUser();
    $attempt = makeAttempt($user, [
        'status' => AiMaterialAttempt::STATUS_RUNNING,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => now()->subMinutes(10),
    ]);

    SavedItem::creating(function () use ($attempt): void {
        Illuminate\Support\Facades\DB::table('ai_material_attempts')
            ->where('id', $attempt->getKey())
            ->update(['lease_token' => 'held-by-the-worker-that-re-claimed-it']);
    });

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5, 'custom_words' => []], []);

    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_RUNNING)
        ->and($attempt->fresh()->saved_item_id)->toBeNull()
        ->and($attempt->fresh()->finished_at)->toBeNull()
        ->and(SavedItem::query()->where('user_id', $user->getKey())->count())->toBe(0);
});

it('refuses to fail an attempt another worker has since re-claimed', function (): void {
    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    $attempt = makeAttempt($user, [
        'status' => AiMaterialAttempt::STATUS_RUNNING,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => now()->subMinutes(10),
    ]);

    Http::fake(function () use ($attempt): void {
        Illuminate\Support\Facades\DB::table('ai_material_attempts')
            ->where('id', $attempt->getKey())
            ->update(['lease_token' => 'held-by-the-worker-that-re-claimed-it']);

        throw new RuntimeException('worker died after losing its lease');
    });

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5, 'custom_words' => []], []);

    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_RUNNING)
        ->and($attempt->fresh()->error_code)->toBeNull()
        ->and($attempt->fresh()->quota_refunded_at)->toBeNull()
        ->and(crosswordUsedCount($user))->toBe(1);
});

it('pushes the generation onto its own connection and queue, and only after the commit', function (): void {
    Queue::fake();
    fakeCrosswordWords();

    config([
        'ai_generation.queue.connection' => 'ai-generation',
        'ai_generation.queue.name' => 'ai-generation',
    ]);

    postCrossword(queueUser())->assertStatus(202);

    $job = null;
    Queue::assertPushed(RunAiMaterialGeneration::class, function (RunAiMaterialGeneration $pushed) use (&$job): bool {
        $job = $pushed;

        return true;
    });

    // Pinned as literals: the suite forces AI_GENERATION_QUEUE_CONNECTION=sync, so reading
    // the expectation back through AiGenerationConfig would assert nothing.
    expect($job->connection)->toBe('ai-generation')
        ->and($job->queue)->toBe('ai-generation')
        ->and($job->afterCommit)->toBeTrue();
});

it('treats a superseded attempt as terminal, so its slot is released and its row pruned', function (): void {
    $user = queueUser();
    $attempt = makeAttempt($user, [
        'status' => AiMaterialAttempt::STATUS_SUPERSEDED,
        'in_flight_owner' => (string) $user->getKey(),
        'created_at' => now()->subDays(AiGenerationConfig::retentionDays() + 1),
    ]);

    $this->artisan('ai-materials:sweep')->assertExitCode(0);

    expect($attempt->fresh()->in_flight_owner)->toBeNull();

    $this->artisan('ai-materials:prune --apply')->assertExitCode(0);

    expect(AiMaterialAttempt::query()->whereKey($attempt->getKey())->exists())->toBeFalse();
});

it('keeps sweeping and reporting while the broadcast channel is down', function (): void {
    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    $attempt = makeAttempt($user, [
        'created_at' => now()->subSeconds(AiGenerationConfig::maxWaitSeconds() + 60),
    ]);

    Illuminate\Support\Facades\Broadcast::extend('exploding', fn () => new class implements Illuminate\Contracts\Broadcasting\Broadcaster
    {
        public function auth($request) {}

        public function validAuthenticationResponse($request, $result) {}

        public function broadcast(array $channels, $event, array $payload = [])
        {
            throw new RuntimeException('reverb is unreachable');
        }
    });
    config([
        'broadcasting.connections.exploding' => ['driver' => 'exploding'],
        'broadcasting.default' => 'exploding',
    ]);

    $this->artisan('ai-materials:sweep')
        ->expectsOutputToContain('materials.ai.sweep attempts=1 released=0')
        ->assertExitCode(0);

    expect($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_FAILED)
        ->and(crosswordUsedCount($user))->toBe(0);
});

it('supersedes a queued attempt when the platform day filled before it ran (OD-6)', function (): void {
    config([
        'edugames.openai.daily_platform_limit' => 1,
        'edugames.openai.daily_generation_limit' => 40,
    ]);

    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    $attempt = makeAttempt($user);
    fakeCrosswordWords();

    app(AiGenerationMeter::class)->spend($user->getKey());

    app(AiMaterialAttemptRunner::class)->run((int) $attempt->getKey(), ['topic' => 'Tabiat', 'word_count' => 5], []);

    expect($attempt->fresh()->superseded_reason)->toBe('platform_day_spent')
        ->and($attempt->fresh()->status)->toBe(AiMaterialAttempt::STATUS_SUPERSEDED)
        ->and($attempt->fresh()->meter_spent_at)->toBeNull()
        ->and(crosswordUsedCount($user))->toBe(0);

    Http::assertNothingSent();
});

it('refuses a keyed topic generation at the boundary under a broken timing chain', function (): void {
    Queue::fake();
    Http::fake();

    config([
        'edugames.openai.topic_key' => 'sk-topic-test',
        'ai_generation.job_timeout_seconds' => AiGenerationConfig::leaseSeconds() + 1,
    ]);

    expect(AiGenerationConfig::timingChainIsValid())->toBeFalse();

    $user = queueUser();
    ['grade' => $grade, 'subject' => $subject] = queueTopicCatalog();

    $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', [
        'topic_name' => 'Water cycle',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'en',
        'difficulty' => 'mixed',
        'task_count' => 3,
        'task_types' => ['single_choice'],
        'task_type_counts' => [
            'single_choice' => 3,
            'short_answer' => 0,
            'fill_blank' => 0,
        ],
    ])
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', __('materials.errors.ai_not_configured'));

    Http::assertNothingSent();
    Queue::assertNotPushed(RunAiMaterialGeneration::class);
    expect(AiMaterialAttempt::query()->count())->toBe(0)
        ->and((int) (app(App\Services\Materials\MaterialUsageService::class)->snapshot($user, 'topic')['used'] ?? 0))->toBe(0);
});

function subscribeToPremium(User $user): void
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $now = now();

    Subscription::query()->where('user_id', $user->getKey())->update(['status' => 'canceled']);
    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonth()->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);
    $user->unsetRelation('activeSubscription');
}

it('refunds the bucket the reservation was taken from after the plan changed', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    postCrossword($user)->assertStatus(202);

    $attempt = AiMaterialAttempt::query()->firstOrFail();
    $taken = FeatureUsage::query()->findOrFail($attempt->feature_usage_id);
    expect($attempt->usage_unit)->toBe('plan')->and((int) $taken->used_count)->toBe(1);

    subscribeToPremium($user);
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);

    app(AiMaterialAttemptRunner::class)->failedJob((int) $attempt->getKey());

    expect((int) $taken->fresh()->used_count)->toBe(0)
        ->and(crosswordUsedCount($user))->toBe(1)
        ->and($attempt->fresh()->quota_refunded_at)->not->toBeNull();
});

it('returns a reserved credit after the plan changed', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $usage = app(App\Services\Materials\MaterialUsageService::class);
    FeatureCredit::query()->create(['user_id' => $user->getKey(), 'feature_key' => 'crossword', 'credits' => 1, 'consumed' => 0]);

    while ($usage->snapshot($user, 'crossword')['used'] < $usage->snapshot($user, 'crossword')['limit']) {
        $usage->consume($user, 'crossword');
    }

    postCrossword($user)->assertStatus(202);
    $attempt = AiMaterialAttempt::query()->firstOrFail();
    $taken = FeatureUsage::query()->findOrFail($attempt->feature_usage_id);
    $planUnits = (int) $taken->used_count;
    expect($attempt->usage_unit)->toBe('credit')->and($usage->creditsRemaining($user, 'crossword'))->toBe(0);

    subscribeToPremium($user);
    app(AiMaterialAttemptRunner::class)->failedJob((int) $attempt->getKey());

    expect($usage->creditsRemaining($user, 'crossword'))->toBe(1)
        ->and((int) $taken->fresh()->credits_used)->toBe(0)
        ->and((int) $taken->fresh()->used_count)->toBe($planUnits);
});

it('leaves the counter as it was when the attempt insert fails', function (Closure $failure, int $status): void {
    Queue::fake();

    $user = queueUser();
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    app(App\Services\Materials\CrosswordUsageService::class)->consume($user);
    AiMaterialAttempt::creating($failure);

    postCrossword($user)->assertStatus($status);

    expect(crosswordUsedCount($user))->toBe(2)
        ->and(AiMaterialAttempt::query()->count())->toBe(0);
})->with([
    'generic failure' => [fn () => throw new RuntimeException('insert refused'), 503],
    'slot taken' => [fn () => throw new Illuminate\Database\UniqueConstraintViolationException('sqlite', 'insert', [], new RuntimeException('duplicate')), 429],
]);

it('adds and drops only the two reservation columns', function (): void {
    $migration = require base_path('database/migrations/2026_12_23_100000_add_reservation_to_ai_material_attempts_table.php');
    $columns = Schema::getColumnListing('ai_material_attempts');

    $migration->down();
    expect(Schema::getColumnListing('ai_material_attempts'))
        ->toEqualCanonicalizing(array_values(array_diff($columns, ['feature_usage_id', 'usage_unit'])));

    $migration->up();
    expect(Schema::getColumnListing('ai_material_attempts'))->toEqualCanonicalizing($columns);
});
