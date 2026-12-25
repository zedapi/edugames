<?php

use App\Enums\SubscriptionStatus;
use App\Http\Controllers\MediaImageController;
use App\Jobs\DeleteCdnObject;
use App\Jobs\DeleteMediaAsset;
use App\Jobs\ImportGoogleProfileAvatar;
use App\Models\ContentSet;
use App\Models\FeatureUsage;
use App\Models\MediaAsset;
use App\Models\OnlineQuizSubject;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Media\CdnTimeBudget;
use App\Services\Media\MediaUploadService;
use Carbon\CarbonInterval;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Http::preventStrayRequests();
    Queue::fake();
    config([
        'edugames.media.cdn.enabled' => true,
        'edugames.media.cdn.internal_url' => 'https://cdn.edugames.uz',
        'edugames.media.cdn.base_url' => 'https://cdn.edugames.uz',
        'edugames.media.cdn.api_prefix' => '/api/v1',
        'edugames.media.cdn.hmac_secret' => 'test-secret',
        'edugames.media.cdn.ca_bundle' => null,
    ]);

    $this->clock = 1000.0;
    Sleep::fake();
    Sleep::whenFakingSleep(function (CarbonInterval $duration): void {
        $this->clock += $duration->totalSeconds;
    });
});

function budgetFor(?int $seconds): void
{
    app()->instance(CdnTimeBudget::class, new CdnTimeBudget($seconds, fn (): float => test()->clock));
}

/**
 * @param  array<string, float>  $seconds  how long each kind of call takes
 */
function budgetCdn(array $seconds, string $status, ?Closure $during = null): void
{
    Http::fake(function (Request $request, array $options) use ($seconds, $status, $during) {
        $kind = match (true) {
            ! str_starts_with($request->url(), 'https://cdn.edugames.uz/') => 'picture',
            str_ends_with($request->url(), '/upload') => 'upload',
            str_ends_with($request->url(), '/signed-url') => 'sign',
            default => $request->method(),
        };
        $needed = $seconds[$kind] ?? 0.0;
        $allowed = (float) $options['timeout'];
        test()->clock += $allowed > 0 ? min($needed, $allowed) : $needed;

        if ($during !== null) {
            $during();
        }

        if ($allowed > 0 && $needed > $allowed) {
            throw new ConnectionException('timed out');
        }

        if ($kind === 'picture') {
            $picture = UploadedFile::fake()->image('a.png', 200, 200);

            return str_contains($request->url(), 'moved')
                ? Http::response((string) $picture->get(), 200, ['Content-Type' => 'image/png'])
                : Http::response('', 302, ['Location' => 'https://lh3.googleusercontent.com/a/moved=s96-c']);
        }

        $uuid = $kind === 'upload' ? (string) Str::uuid() : basename((string) parse_url($request->url(), PHP_URL_PATH));

        return Http::response(['data' => [
            'uuid' => $uuid,
            'status' => $status,
            'scan_status' => $status === 'ready' ? 'clean' : 'pending',
            'preview_url' => $status === 'ready' ? 'https://cdn.edugames.uz/f/'.$uuid.'.webp' : null,
        ]]);
    });
}

function budgetTeacher(): User
{
    $user = User::factory()->create();
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subDays(10),
        'ends_at' => now()->addDays(80),
        'current_period_starts_at' => now()->subDays(10),
        'current_period_ends_at' => now()->addDays(80),
    ]);

    return $user;
}

function budgetGamePayload(): array
{
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
    $payload['cover_image'] = UploadedFile::fake()->image('cover.png', 640, 480);
    $payload['questions'][0]['image'] = UploadedFile::fake()->image('one.png', 640, 480);
    $payload['questions'][1]['image'] = UploadedFile::fake()->image('two.png', 640, 480);

    return $payload;
}

function budgetAsset(string $status = 'processing', string $kind = GameContentService::TEMP_QUESTION_IMAGE_KIND): MediaAsset
{
    $uuid = (string) Str::uuid();

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => User::factory()->create()->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'a.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => $kind,
        'metadata' => ['cdn' => ['uuid' => $uuid, 'status' => $status, 'scan_status' => 'pending']],
    ]);
}

function budgetSpentAllowance(User $user): int
{
    return (int) FeatureUsage::query()->where('user_id', $user->getKey())->sum('used_count');
}

it('ends a save of three files within one budget and gives the allowance back', function (): void {
    budgetFor(45);
    budgetCdn(['upload' => 2, 'GET' => 12, 'DELETE' => 12], 'processing');
    $user = budgetTeacher();

    $this->actingAs($user)
        ->from('/en/games/create')
        ->post('/en/games', budgetGamePayload())
        ->assertRedirect('/en/games/create')
        ->assertSessionHasErrors();

    expect(collect(session('errors')->all())->unique()->values()->all())->toBe(['Image upload failed.'])
        ->and($this->clock - 1000.0)->toBeLessThanOrEqual(45.2)
        ->and(ContentSet::withTrashed()->count())->toBe(0)
        ->and(MediaAsset::withTrashed()->count())->toBe(0)
        ->and(budgetSpentAllowance($user))->toBe(0);
    Queue::assertPushed(DeleteCdnObject::class);
});

it('ends a quiz save within the budget and gives the allowance back', function (): void {
    budgetFor(45);
    budgetCdn(['upload' => 300, 'DELETE' => 300], 'ready');
    $user = budgetTeacher();
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);

    $this->actingAs($user)
        ->from('/en/games/online-quiz/subjects/create')
        ->post('/en/games/online-quiz/subjects', [
            'name' => 'Viktorina',
            'language' => 'uz',
            'grade_id' => $payload['grade_id'],
            'grade_ids' => $payload['grade_ids'],
            'subject_id' => 'other',
            'visibility' => 'private',
            'cover_image' => UploadedFile::fake()->image('cover.png', 640, 480),
            'questions' => [[
                'question_text' => 'Savol', 'option_a' => 'A', 'option_b' => 'B', 'option_c' => 'C', 'option_d' => 'D',
                'correct_option' => 1, 'time_limit_sec' => 30, 'points' => 1000,
            ]],
        ])
        ->assertSessionHasErrors(['cover_image' => 'Image upload failed.']);

    expect($this->clock - 1000.0)->toBeLessThanOrEqual(45.2)
        ->and(OnlineQuizSubject::query()->count())->toBe(0)
        ->and(budgetSpentAllowance($user))->toBe(0);
});

it('saves three files as before while the service answers normally', function (): void {
    budgetFor(45);
    budgetCdn(['upload' => 3], 'ready');
    $user = budgetTeacher();

    $this->actingAs($user)->post('/en/games', budgetGamePayload())->assertSessionHasNoErrors();

    expect(ContentSet::query()->count())->toBe(1)
        ->and(MediaAsset::query()->count())->toBe(3)
        ->and(budgetSpentAllowance($user))->toBe(1)
        ->and(Http::recorded())->toHaveCount(3);
    Queue::assertNotPushed(DeleteCdnObject::class);
});

it('keeps a stored file whose readiness is still unknown when the time is up', function (): void {
    budgetFor(45);
    budgetCdn(['upload' => 2, 'GET' => 12], 'processing');

    $asset = app(MediaUploadService::class)->storeBinary(
        User::factory()->create(), 'bytes', 'a.webp', 'image/webp', 'avatar', 'public', fn () => throw new LogicException,
    );

    expect(data_get($asset->metadata, 'cdn.status'))->toBe('processing')
        ->and($this->clock - 1000.0)->toBeLessThanOrEqual(45.2);
});

it('leaves a console command its longer limits', function (): void {
    budgetFor(null);
    budgetCdn(['upload' => 50, 'GET' => 50], 'processing');

    app(MediaUploadService::class)->storeBinary(
        User::factory()->create(), 'bytes', 'a.webp', 'image/webp', 'avatar', 'public', fn () => throw new LogicException,
    );

    expect(Http::recorded())->toHaveCount(9)
        ->and($this->clock - 1000.0)->toBeGreaterThan(450.0);
});

it('limits a web request and not a console process', function (bool $console, float $expected): void {
    (fn () => $this->isRunningInConsole = $console)->call(app());
    app()->forgetInstance(CdnTimeBudget::class);

    $timeout = app(CdnTimeBudget::class)->timeout(60);

    (fn () => $this->isRunningInConsole = null)->call(app());

    expect($timeout)->toBeLessThanOrEqual($expected)->toBeGreaterThan($expected - 1);
})->with(['web' => [false, 45.0], 'console' => [true, 60.0]]);

it('holds the lock for as long as the call it guards may take', function (string $key): void {
    budgetFor(45);
    $asset = budgetAsset();
    $user = $key === 'game-set-create' ? budgetTeacher() : $asset->user()->firstOrFail();
    $name = match ($key) {
        'game-set-create' => 'game-set-create:'.$user->getKey(),
        'media.cdn-preview-url' => 'media.cdn-preview-url.'.$asset->getKey().':lock',
        'media.room-grant' => 'media.room-grant.'.$asset->getKey().':lock',
        'games:media-state' => 'games:media-state:'.$asset->uuid.':lock',
    };
    $taken = [];
    budgetCdn(['upload' => 45, 'GET' => 45, 'sign' => 45], 'ready', function () use ($name, &$taken): void {
        $this->travel(45)->seconds();
        $taken[] = Cache::lock($name, 1)->get();
    });

    $this->actingAs($user);

    match ($key) {
        'game-set-create' => $this->post('/en/games', budgetGamePayload()),
        'media.cdn-preview-url' => $this->get('/en/images/'.$asset->uuid),
        'media.room-grant' => (function () use ($asset): void {
            $asset->metadata = ['cdn' => ['uuid' => $asset->uuid, 'status' => 'ready', 'scan_status' => 'clean']];
            (fn () => $this->signedRoomGrantUrl($asset))->call(app(MediaImageController::class));
        })(),
        'games:media-state' => $this->getJson('/en/games/temp-media/'.$asset->uuid.'/state'),
    };

    expect($taken[0] ?? null)->toBeFalse();
})->with(['game-set-create', 'media.cdn-preview-url', 'media.room-grant', 'games:media-state']);

it('ends a queued job before its own timeout and before the queue hands it out again', function (string $job): void {
    budgetFor(null);
    budgetCdn(['upload' => 300, 'DELETE' => 300, 'GET' => 300, 'picture' => 9.9], 'processing');
    $asset = budgetAsset();

    $queued = match ($job) {
        'object' => new DeleteCdnObject((string) Str::uuid(), 1),
        'asset' => new DeleteMediaAsset($asset->getKey()),
        'avatar' => new ImportGoogleProfileAvatar(User::factory()->create()->getKey(), 'https://lh3.googleusercontent.com/a/photo=s96-c', 'google-1'),
    };

    try {
        app()->call([$queued, 'handle']);
    } catch (App\Services\Media\CdnMediaException $exception) {
        expect($job)->toBe('object');
    }

    $elapsed = $this->clock - 1000.0;

    expect($elapsed)->toBeGreaterThan(40.0)
        ->and($elapsed + 10)->toBeLessThanOrEqual((float) $queued->timeout)
        ->and($queued->timeout)->toBeLessThan(90)
        ->and(config('queue.connections.redis.retry_after'))->toBe(90);
})->with(['object', 'asset', 'avatar']);

it('never widens a running limit and restores it afterwards', function (): void {
    $budget = new CdnTimeBudget(45, fn (): float => $this->clock);
    $budget->timeout(60);
    $this->clock += 40;

    expect($budget->within(60, fn () => $budget->timeout(60)))->toBe(5.0)
        ->and($budget->within(2, fn () => $budget->timeout(60)))->toBe(2.0)
        ->and($budget->timeout(60))->toBe(5.0)
        ->and($budget->timeout(0))->toBe(5.0);

    $this->clock += 4.95;

    expect($budget->spent())->toBeTrue();

    $this->clock += 10;

    expect($budget->spent())->toBeTrue()
        ->and($budget->timeout(60))->toBeGreaterThan(0.0);
});
