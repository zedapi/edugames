<?php

use App\Models\MediaAsset;
use App\Models\Profile;
use App\Models\User;
use App\Services\Auth\GoogleProfileAvatarService;
use App\Services\Media\CdnMediaRefused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.fail_open', false);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 1);
    config()->set('edugames.media.cdn.poll_ready_sleep_ms', 50);

    $this->cdnUuid = (string) Str::uuid();
});

function busBlockedState(): array
{
    return ['data' => [
        'uuid' => test()->cdnUuid,
        'type' => 'image',
        'status' => 'failed',
        'visibility' => 'public',
        'scan_status' => 'clean',
        'detected_mime_type' => 'image/webp',
        'preview_url' => null,
        'variants' => [],
        'width' => 640,
        'height' => 480,
        'created_at' => '2026-11-01T10:00:00Z',
        'unavailable_reason' => 'blocked',
    ]];
}

/**
 * A published set of `$type` whose single item carries a blocked CDN picture, plus whatever the
 * game needs to be playable at all (an answer option for match pairs, points for jeopardy).
 */
function busSetWithRefusedImage(User $owner, string $type): App\Models\ContentSet
{
    $set = App\Models\ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'type' => $type,
        'title' => 'Refused picture set',
        'slug' => 'refused-picture-set-'.Str::lower((string) Str::ulid()),
        'visibility' => 'public',
        'status' => 'published',
        'items_count' => 1,
        'plays_count' => 0,
    ]);

    $cdnUuid = (string) Str::uuid();
    $blocked = MediaAsset::query()->create([
        'uuid' => $cdnUuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$cdnUuid,
        'original_name' => 'blocked.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 1024,
        'kind' => 'content-question-image',
        'metadata' => ['cdn' => [
            'uuid' => $cdnUuid,
            'status' => 'failed',
            'scan_status' => 'clean',
            'unavailable_reason' => 'blocked',
            'preview_url' => null,
        ]],
    ]);

    $payload = match ($type) {
        App\Services\Games\GameContentService::GAME_MATCH_PAIRS => ['left' => ['type' => 'image'], 'right' => ['type' => 'text']],
        App\Services\Games\GameContentService::GAME_JEOPARDY => ['kind' => 'jeopardy', 'category' => 'Rasm', 'points' => 100, 'content_type' => 'image', 'answer' => 'Javob'],
        App\Services\Games\GameContentService::GAME_TICKETS => ['kind' => 'tickets', 'ticket' => 1, 'answer' => 'Javob'],
        default => ['kind' => 'boolean', 'content_type' => 'image', 'correct' => true],
    };

    $item = App\Models\ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'type' => match ($type) {
            App\Services\Games\GameContentService::GAME_MATCH_PAIRS => App\Services\Games\GameContentService::ITEM_MATCH_PAIR,
            App\Services\Games\GameContentService::GAME_JEOPARDY => App\Services\Games\GameContentService::ITEM_JEOPARDY,
            App\Services\Games\GameContentService::GAME_TICKETS => App\Services\Games\GameContentService::ITEM_TICKETS,
            default => App\Services\Games\GameContentService::ITEM_TRUE_FALSE,
        },
        'prompt' => 'A blocked picture',
        'sort_order' => 1,
        'media_id' => $blocked->getKey(),
        'answer_payload' => $payload,
    ]);

    if ($type === App\Services\Games\GameContentService::GAME_MATCH_PAIRS) {
        App\Models\ContentItemOption::query()->create([
            'item_id' => $item->getKey(),
            'text' => 'Juftlik',
            'is_correct' => true,
            'sort_order' => 1,
        ]);
    }

    return $set->fresh();
}

function busBlockedTempAsset(User $owner, string $kind): MediaAsset
{
    $cdnUuid = (string) Str::uuid();

    return MediaAsset::query()->create([
        'uuid' => $cdnUuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$cdnUuid,
        'original_name' => 'blocked.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 2048,
        'kind' => $kind,
        'metadata' => [
            'refused' => true,
            'cdn' => [
                'uuid' => $cdnUuid,
                'status' => 'failed',
                'scan_status' => 'clean',
                'unavailable_reason' => 'blocked',
                'preview_url' => null,
            ],
        ],
    ]);
}

function busFakeBlockedUpload(): void
{
    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response(busBlockedState(), 201),
        'https://cdn.test/api/v1/media/'.test()->cdnUuid => Http::response(busBlockedState(), 200),
    ]);
}

it('tells the uploader why an avatar was refused, on the avatar field', function (): void {
    busFakeBlockedUpload();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeaders(trustedBrowserUploadHeaders())
        ->post('/api/v1/me/avatar', [
            'avatar' => new UploadedFile(base_path('tests/Fixtures/avatar-fixture.png'), 'avatar-fixture.png', 'image/png', null, true),
            'crop' => ['x' => 0, 'y' => 0, 'size' => 512, 'zoom' => 1, 'source_width' => 512, 'source_height' => 512],
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.avatar.0.message', __('uploads.image_blocked', ['ref' => substr($this->cdnUuid, 0, 8)]));

    expect($user->fresh()->profile?->avatar_media_id)->toBeNull();
});

it('stops importing a refused Google picture instead of fetching it on every sign-in', function (): void {
    busFakeBlockedUpload();
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->getKey(), 'display_name' => 'Teacher']);

    Http::fake([
        'https://lh3.googleusercontent.com/*' => Http::response(file_get_contents(base_path('tests/Fixtures/avatar-fixture.png')), 200, ['Content-Type' => 'image/png']),
        'https://cdn.test/api/v1/media/upload' => Http::response(busBlockedState(), 201),
        'https://cdn.test/api/v1/media/'.$this->cdnUuid => Http::response(busBlockedState(), 200),
    ]);

    $imported = app(GoogleProfileAvatarService::class)->sync($user, [
        'picture' => 'https://lh3.googleusercontent.com/a/blocked-picture',
        'sub' => 'google-123',
    ]);

    expect($imported)->toBeFalse()
        ->and($user->fresh()->profile?->google_avatar_imported_at)->toBeNull()
        ->and($user->fresh()->profile?->avatar_media_id)->toBeNull()
        ->and(Cache::has('profile:google-avatar-refused:'.$user->getKey()))->toBeTrue();

    // A second sign-in inside the cooldown asks the CDN for nothing at all.
    Http::fake();

    app(GoogleProfileAvatarService::class)->sync($user->fresh(), [
        'picture' => 'https://lh3.googleusercontent.com/a/blocked-picture',
        'sub' => 'google-123',
    ]);

    Http::assertNothingSent();
});

it('keeps a working local file when a migration to the CDN would land on a refused state', function (): void {
    busFakeBlockedUpload();
    $owner = User::factory()->create();
    Storage::disk('local')->put('content/questions/local.webp', 'binary');

    $asset = MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => 'content/questions/local.webp',
        'original_name' => 'local.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 6,
        'kind' => 'content-question-image',
    ]);

    expect(fn () => app(App\Services\Media\MediaUploadService::class)->migrateAssetToCdn($asset, $owner, 'public'))
        ->toThrow(CdnMediaRefused::class);

    $fresh = $asset->fresh();

    expect((string) $fresh->disk)->toBe('local')
        ->and((string) $fresh->path)->toBe('content/questions/local.webp')
        ->and(Storage::disk('local')->exists('content/questions/local.webp'))->toBeTrue();
});

it('words a refusal the same way on every surface', function (): void {
    $blocked = new CdnMediaRefused('blocked', 'abcdef1234567890');
    $infected = new CdnMediaRefused('infected', 'abcdef1234567890');
    $failed = new CdnMediaRefused('encode_failed', null);

    expect($blocked->userMessage())->toBe(__('uploads.image_blocked', ['ref' => 'abcdef12']))
        ->and($blocked->reference())->toBe('abcdef12')
        ->and($infected->userMessage())->toBe(__('uploads.image_infected'))
        ->and($failed->userMessage())->toBe(__('uploads.image_encode_failed'));
});

it('keeps a true-false question whose picture the CDN will never serve', function (): void {
    $owner = User::factory()->create();
    $set = App\Models\ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'type' => App\Services\Games\GameContentService::GAME_TRUE_FALSE,
        'title' => 'Blocked picture set',
        'slug' => 'blocked-picture-set',
        'visibility' => 'public',
        'status' => 'published',
        'items_count' => 1,
        'plays_count' => 0,
    ]);

    $blocked = MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/blocked',
        'original_name' => 'blocked.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 1024,
        'kind' => 'content-question-image',
        'metadata' => ['cdn' => [
            'uuid' => (string) Str::uuid(),
            'status' => 'failed',
            'scan_status' => 'clean',
            'unavailable_reason' => 'blocked',
            'preview_url' => null,
        ]],
    ]);

    App\Models\ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'type' => App\Services\Games\GameContentService::ITEM_TRUE_FALSE,
        'prompt' => 'A blocked picture',
        'sort_order' => 1,
        'media_id' => $blocked->getKey(),
        'answer_payload' => ['kind' => 'boolean', 'content_type' => 'image', 'correct' => true],
    ]);

    $questions = app(App\Services\Games\GameContentService::class)->trueFalseQuestions($set->fresh(), 'uz');

    expect($questions)->toHaveCount(1)
        ->and($questions[0]['image_unavailable'])->toBeTrue()
        ->and($questions[0]['content'])->toBe('');
});

it('answers the state of a stored terminal asset without asking the CDN again', function (): void {
    Http::fake();
    $owner = User::factory()->create();
    $cdnUuid = (string) Str::uuid();

    $asset = MediaAsset::query()->create([
        'uuid' => $cdnUuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$cdnUuid,
        'original_name' => 'blocked.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 2048,
        'kind' => App\Services\Games\GameContentService::TEMP_QUESTION_IMAGE_KIND,
        'metadata' => ['cdn' => [
            'uuid' => $cdnUuid,
            'status' => 'failed',
            'scan_status' => 'clean',
            'unavailable_reason' => 'blocked',
            'preview_url' => null,
        ]],
    ]);

    $this->actingAs($owner)
        ->get('/uz/games/temp-media/'.$asset->uuid.'/state', ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.state', 'refused');

    Http::assertNothingSent();
});

it('answers the state of a stored ready asset without asking the CDN again', function (): void {
    Http::fake();
    $owner = User::factory()->create();
    $cdnUuid = (string) Str::uuid();

    $asset = MediaAsset::query()->create([
        'uuid' => $cdnUuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$cdnUuid,
        'original_name' => 'ready.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 2048,
        'kind' => App\Services\Games\GameContentService::TEMP_QUESTION_IMAGE_KIND,
        'metadata' => ['cdn' => [
            'uuid' => $cdnUuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'preview_url' => 'https://cdn.test/f/'.$cdnUuid.'.webp',
        ]],
    ]);

    $this->actingAs($owner)
        ->get('/uz/games/temp-media/'.$asset->uuid.'/state', ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.state', 'ready')
        ->assertJsonPath('data.preview_url', 'https://cdn.test/f/'.$cdnUuid.'.webp');

    Http::assertNothingSent();
});

it('leaves a blocked row and its object in place when a purge sweeps it', function (): void {
    Http::fake();
    $owner = User::factory()->create();
    $asset = busBlockedTempAsset($owner, App\Services\Games\GameContentService::TEMP_QUESTION_IMAGE_KIND);

    App\Support\MediaAssetReferences::purge($asset, fn (MediaAsset $row) => app(App\Services\Media\MediaUploadService::class)->deleteAssetFile($row));

    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
    Http::assertNothingSent();
});

it('re-reads a blocked row once it is old enough, so a lifted block comes back', function (): void {
    $owner = User::factory()->create();
    $asset = busBlockedTempAsset($owner, App\Services\Games\GameContentService::TEMP_QUESTION_IMAGE_KIND);
    $asset->newQuery()->whereKey($asset->getKey())->update(['updated_at' => now()->subHours(2)]);

    $candidates = app(App\Services\Media\CdnStateReconciler::class)->candidates(10, 0);

    expect($candidates->pluck('id')->all())->toContain($asset->getKey());
});

it('leaves a freshly blocked row alone until its re-read window passes', function (): void {
    $owner = User::factory()->create();
    $asset = busBlockedTempAsset($owner, App\Services\Games\GameContentService::TEMP_QUESTION_IMAGE_KIND);

    $candidates = app(App\Services\Media\CdnStateReconciler::class)->candidates(10, 0);

    expect($candidates->pluck('id')->all())->not->toContain($asset->getKey());
});

it('clears the refusal once the CDN reports the lifted upload as ready', function (): void {
    $owner = User::factory()->create();
    $asset = busBlockedTempAsset($owner, App\Services\Games\GameContentService::TEMP_QUESTION_IMAGE_KIND);
    $cdnUuid = (string) data_get($asset->metadata, 'cdn.uuid');
    $asset->newQuery()->whereKey($asset->getKey())->update(['updated_at' => now()->subHours(2)]);

    Http::fake([
        '*/api/v1/media/'.$cdnUuid => Http::response([
            'data' => ['uuid' => $cdnUuid, 'status' => 'ready', 'scan_status' => 'clean', 'preview_url' => 'https://cdn.test/f/'.$cdnUuid.'.webp'],
        ], 200),
    ]);

    $report = app(App\Services\Media\CdnStateReconciler::class)->run(10, true);
    $asset->refresh();

    expect($report['updated'])->toBe(1)
        ->and(data_get($asset->metadata, 'cdn.status'))->toBe('ready')
        ->and(data_get($asset->metadata, 'cdn.unavailable_reason'))->toBeNull()
        ->and(data_get($asset->metadata, 'refused'))->toBeNull()
        ->and(App\Support\MediaAssetUrl::image($asset))->not->toBeNull();
});

it('stamps a still-blocked row so the hourly window applies to the next read', function (): void {
    $owner = User::factory()->create();
    $asset = busBlockedTempAsset($owner, App\Services\Games\GameContentService::TEMP_QUESTION_IMAGE_KIND);
    $cdnUuid = (string) data_get($asset->metadata, 'cdn.uuid');
    $asset->newQuery()->whereKey($asset->getKey())->update(['updated_at' => now()->subHours(2)]);

    Http::fake([
        '*/api/v1/media/'.$cdnUuid => Http::response([
            'data' => ['uuid' => $cdnUuid, 'status' => 'failed', 'scan_status' => 'clean', 'unavailable_reason' => 'blocked', 'preview_url' => null],
        ], 200),
    ]);

    app(App\Services\Media\CdnStateReconciler::class)->run(10, true);

    $candidates = app(App\Services\Media\CdnStateReconciler::class)->candidates(10, 0);

    expect($candidates->pluck('id')->all())->not->toContain($asset->getKey());
});

it('leaves a blocked row and its object in place when the delete job sweeps it', function (): void {
    Http::fake();
    $owner = User::factory()->create();
    $asset = busBlockedTempAsset($owner, App\Services\Games\GameContentService::TEMP_QUESTION_IMAGE_KIND);

    app(App\Jobs\DeleteMediaAsset::class, ['mediaAssetId' => $asset->getKey()])
        ->handle(app(App\Services\Media\MediaUploadService::class));

    expect(MediaAsset::withTrashed()->whereKey($asset->getKey())->exists())->toBeTrue();
    Http::assertNothingSent();
});

it('takes the blocked object with the row when an account is erased', function (): void {
    $owner = User::factory()->create();
    Profile::query()->create(['user_id' => $owner->getKey(), 'display_name' => 'Teacher']);
    $asset = busBlockedTempAsset($owner, App\Services\Games\GameContentService::TEMP_QUESTION_IMAGE_KIND);
    $cdnUuid = (string) data_get($asset->metadata, 'cdn.uuid');

    Http::fake(['*' => Http::response(['data' => ['deleted' => true]], 200)]);

    app(App\Services\Profile\AccountDeletionService::class)->delete($owner);

    expect(MediaAsset::withTrashed()->whereKey($asset->getKey())->exists())->toBeFalse();
    Http::assertSent(fn ($request): bool => str_contains($request->url(), $cdnUuid) && $request->method() === 'DELETE');
});

it('keeps a pair whose picture is refused and says the picture is missing', function (): void {
    Http::fake();
    $owner = User::factory()->create();
    $set = busSetWithRefusedImage($owner, App\Services\Games\GameContentService::GAME_MATCH_PAIRS);

    $cards = app(App\Services\Games\GameContentService::class)->matchPairsCards($set, 'uz');

    expect($cards)->toHaveCount(1)
        ->and($cards[0]['left']['image_unavailable'])->toBeTrue()
        ->and($cards[0]['left']['value'])->toBe('')
        ->and($cards[0]['right']['value'])->not->toBe('');
});

it('keeps a jeopardy question whose picture is refused', function (): void {
    Http::fake();
    $owner = User::factory()->create();
    $set = busSetWithRefusedImage($owner, App\Services\Games\GameContentService::GAME_JEOPARDY);

    $board = app(App\Services\Games\GameContentService::class)->jeopardyBoard($set, 'uz');
    $questions = collect($board['questions'] ?? [])->values()->all();

    expect($questions)->not->toBeEmpty()
        ->and($questions[0]['imageUnavailable'] ?? null)->toBeTrue()
        ->and($questions[0]['imageUrl'] ?? null)->toBeNull();
});

it('keeps a ticket question whose picture is refused', function (): void {
    Http::fake();
    $owner = User::factory()->create();
    $set = busSetWithRefusedImage($owner, App\Services\Games\GameContentService::GAME_TICKETS);

    $board = app(App\Services\Games\GameContentService::class)->ticketsBoard($set);

    expect($board['tickets'][0]['questions'][0]['imageUnavailable'])->toBeTrue()
        ->and($board['tickets'][0]['questions'][0]['imageUrl'])->toBe('');
});

it('keeps a wheel question whose picture is refused', function (): void {
    Http::fake();
    $owner = User::factory()->create();
    $set = busSetWithRefusedImage($owner, App\Services\Games\GameContentService::GAME_TRUE_FALSE);

    $bundle = app(App\Services\Games\GameContentService::class)->barabanQuestionBundle($set);
    $questions = array_values($bundle['questions'] ?? []);

    expect($questions)->not->toBeEmpty()
        ->and($questions[0]['imageUnavailable'] ?? null)->toBeTrue();
});

it('keeps an online-game question whose picture is refused', function (): void {
    Http::fake();
    $owner = User::factory()->create();
    $set = busSetWithRefusedImage($owner, App\Services\Games\GameContentService::GAME_TRUE_FALSE);
    $item = $set->items->first();

    // The online game needs two distinct options with one marked correct.
    foreach ([['Birinchi', true], ['Ikkinchi', false]] as $index => [$text, $correct]) {
        App\Models\ContentItemOption::query()->create([
            'item_id' => $item->getKey(),
            'text' => $text,
            'is_correct' => $correct,
            'sort_order' => $index + 1,
        ]);
    }

    $set = $set->fresh();
    $item = $set->items->first();
    $service = app(App\Services\Games\OnlineGameService::class);

    $method = new ReflectionMethod($service, 'presentOnlineQuestion');
    $method->setAccessible(true);
    $payload = $method->invoke($service, $set, $item);

    expect($payload['imageUnavailable'] ?? null)->toBeTrue()
        ->and($payload['imageUrl'] ?? null)->toBeNull();
});

it('asks the CDN once for an asset two polls arrive for', function (): void {
    $owner = User::factory()->create();
    $cdnUuid = (string) Str::uuid();

    $asset = MediaAsset::query()->create([
        'uuid' => $cdnUuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$cdnUuid,
        'original_name' => 'pending.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 2048,
        'kind' => App\Services\Games\GameContentService::TEMP_QUESTION_IMAGE_KIND,
        'metadata' => ['cdn' => ['uuid' => $cdnUuid, 'status' => 'processing', 'scan_status' => 'pending', 'preview_url' => null]],
    ]);

    Http::fake([
        '*/api/v1/media/'.$cdnUuid => Http::response([
            'data' => ['uuid' => $cdnUuid, 'status' => 'processing', 'scan_status' => 'pending', 'preview_url' => null],
        ], 200),
    ]);

    foreach (range(1, 3) as $ignored) {
        $this->actingAs($owner)
            ->get('/uz/games/temp-media/'.$asset->uuid.'/state', ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.state', 'processing');
    }

    // Three polls inside the window share one CDN read.
    expect(Http::recorded())->toHaveCount(1);
});

it('holds the state lock past the CDN read it guards', function (): void {
    $timeout = (int) config('edugames.media.cdn.timeout');

    // The lease outlives the read it guards and is not so long that a crashed request would hold
    // the key for minutes; asserted at two timeouts, so a constant cannot satisfy both.
    foreach ([$timeout, 123, 7] as $configured) {
        config()->set('edugames.media.cdn.timeout', $configured);
        $lease = App\Http\Controllers\GameMediaController::stateLockSeconds();

        expect($configured)->toBeGreaterThan(0)
            ->and($lease)->toBeGreaterThan($configured)
            ->and($lease)->toBeLessThanOrEqual($configured + 30);
    }
});

it('allows a whole form of polls inside one minute', function (): void {
    $limiter = Illuminate\Support\Facades\RateLimiter::limiter('games.media-state');

    expect($limiter)->not->toBeNull();

    $request = Illuminate\Http\Request::create('/uz/games/temp-media/x/state');
    $request->setUserResolver(fn () => User::factory()->create());
    $resolved = $limiter($request);
    $perMinute = collect(is_array($resolved) ? $resolved : [$resolved])
        ->filter(fn ($limit): bool => (int) $limit->decaySeconds === 60)
        ->map(fn ($limit): int => (int) $limit->maxAttempts)
        ->max();

    // Six pictures in one form, ten polls each, must not hit the one-minute ceiling — and the
    // window is not so wide that it stops bounding anything.
    expect($perMinute)->toBeGreaterThanOrEqual(60)
        ->and($perMinute)->toBeLessThanOrEqual(120);
});
