<?php

use App\Models\AiMaterialAttempt;
use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Materials\CrosswordGeneratorService;
use App\Services\Materials\CrosswordUsageService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
    config(['edugames.openai.topic_key' => 'sk-topic-test']);
});

afterEach(function (): void {
    set_time_limit(0);
});

function readingGenerationUser(): User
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

function fakeGeneratedPassage(): void
{
    Http::fake([
        'https://api.openai.com/*' => Http::response(['output_text' => json_encode([
            'title' => 'Kuzgi bog',
            'body' => "Kuzda bog sarg'ayadi va daraxtlar barglarini to'kadi. Bolalar bog ichida yurib, tushgan barglarni yig'ishadi.\n\n".
                "Ular barglarni rangiga qarab ajratadilar va eng chiroylisini daftarga joylashtirib qo'yishadi. Shamol esganda barglar yana uchadi, bolalar esa kulib quvib yurishadi.",
        ])]),
    ]);
}

function postReadingGeneration(User $user): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->postJson('/api/v1/reading/passages/generate', [
        'topic' => 'Kuz',
        'language' => 'uz',
        'grade_label' => '3-sinf',
        'word_count' => 60,
    ]);
}

it('writes a passage for the teacher and never calls the crossword generator', function (): void {
    $user = readingGenerationUser();
    fakeGeneratedPassage();
    $this->mock(CrosswordGeneratorService::class);

    $response = postReadingGeneration($user);

    $response->assertStatus(202);
    expect($response->json('data.attempt_id'))->not->toBeEmpty();

    $attempt = AiMaterialAttempt::query()->firstOrFail();
    expect($attempt->kind)->toBe(AiMaterialAttempt::KIND_READING);
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_COMPLETED);
    expect($attempt->saved_item_id)->toBeNull();

    $passage = ReadingPassage::query()->firstOrFail();
    expect($passage->user_id)->toBe($user->getKey());
    expect($passage->visibility)->toBe(ReadingPassage::VISIBILITY_PRIVATE);
    expect($passage->source)->toBe(ReadingPassage::SOURCE_AI);
    expect($passage->ai_material_attempt_id)->toBe($attempt->getKey());
    expect($passage->word_count)->toBeGreaterThan(30);
});

it('spends the crossword allowance on a passage generation', function (): void {
    $user = readingGenerationUser();
    fakeGeneratedPassage();

    $before = app(CrosswordUsageService::class)->snapshot($user)['used'];

    postReadingGeneration($user)->assertStatus(202);

    expect(app(CrosswordUsageService::class)->snapshot($user->fresh())['used'])->toBe($before + 1);
});

it('refunds the crossword allowance when the passage is not written', function (): void {
    $user = readingGenerationUser();
    Http::fake(['https://api.openai.com/*' => Http::response([], 500)]);

    $before = app(CrosswordUsageService::class)->snapshot($user)['used'];

    postReadingGeneration($user)->assertStatus(202);

    $attempt = AiMaterialAttempt::query()->firstOrFail();
    expect($attempt->status)->toBe(AiMaterialAttempt::STATUS_FAILED);
    expect(ReadingPassage::query()->count())->toBe(0);
    expect(app(CrosswordUsageService::class)->snapshot($user->fresh())['used'])->toBe($before);
});

it('reports the written passage through the shared attempt status route', function (): void {
    $user = readingGenerationUser();
    fakeGeneratedPassage();

    $accepted = postReadingGeneration($user);
    $status = $this->actingAs($user)->getJson((string) $accepted->json('data.poll_url'));

    $status->assertOk();
    expect($status->json('status'))->toBe(AiMaterialAttempt::STATUS_COMPLETED);
    expect($status->json('passage.title'))->toBe('Kuzgi bog');
    expect($status->json('view_url'))->toContain('/games/speed-reading/');
});

it('refuses a passage generation with no provider key', function (): void {
    $user = readingGenerationUser();
    config(['edugames.openai.topic_key' => '', 'edugames.openai.crossword_key' => '']);

    postReadingGeneration($user)->assertStatus(422);

    expect(AiMaterialAttempt::query()->count())->toBe(0);
});
