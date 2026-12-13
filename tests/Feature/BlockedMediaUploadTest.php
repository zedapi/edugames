<?php

use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\MediaAssetUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(Database\Seeders\EducationSeeder::class);
    Storage::fake('local');
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.fail_open', false);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 8);
    config()->set('edugames.media.cdn.poll_ready_sleep_ms', 50);

    $this->cdnUuid = (string) Str::uuid();
});

function bmuUploadReply(array $overrides = []): array
{
    return ['data' => array_merge([
        'uuid' => test()->cdnUuid,
        'type' => 'image',
        'status' => 'processing',
        'visibility' => 'public',
        'scan_status' => 'pending',
        'detected_mime_type' => 'image/webp',
        'preview_url' => null,
        'variants' => [],
        'width' => 640,
        'height' => 480,
        'created_at' => '2026-11-01T10:00:00Z',
        'unavailable_reason' => null,
    ], $overrides)];
}

function bmuFake(array $states): void
{
    $uploadReply = array_shift($states);

    $sequence = Http::sequence();

    foreach ($states as $state) {
        $sequence = $sequence->push($state, 200);
    }

    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response($uploadReply, 201),
        'https://cdn.test/api/v1/media/'.test()->cdnUuid => $sequence,
    ]);
}

function bmuUpload(User $user, string $endpoint = '/uz/games/questions/image/upload', array $extra = []): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->post($endpoint, array_merge([
        'image' => UploadedFile::fake()->image('question.png', 640, 480),
    ], $extra), ['Accept' => 'application/json']);
}

it('refuses a blocked upload with the message the uploader can act on', function (string $endpoint): void {
    bmuFake([
        bmuUploadReply(),
        bmuUploadReply(['status' => 'failed', 'scan_status' => 'clean', 'unavailable_reason' => 'blocked']),
    ]);

    $response = bmuUpload(User::factory()->create(), $endpoint);

    $response->assertStatus(422)
        ->assertJsonMissingPath('reason')
        ->assertJsonPath('reference', substr($this->cdnUuid, 0, 8))
        ->assertJsonPath('errors.image.0', __('uploads.image_blocked', ['ref' => substr($this->cdnUuid, 0, 8)]));

    expect(Http::recorded())->toHaveCount(2)
        ->and(MediaAsset::query()->count())->toBe(1)
        ->and(MediaAsset::query()->first()->metadata['refused'] ?? null)->toBeTrue()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'question image' => ['/uz/games/questions/image/upload'],
    'cover image' => ['/uz/games/cover-image/upload'],
]);

it('stops polling as soon as the CDN answers a state no waiting can improve', function (): void {
    bmuFake([
        bmuUploadReply(),
        bmuUploadReply(['status' => 'failed', 'scan_status' => 'clean', 'unavailable_reason' => 'blocked']),
    ]);

    bmuUpload(User::factory()->create())->assertStatus(422);

    expect(Http::recorded())->toHaveCount(2);
});

it('keeps an infected and an undecodable upload apart in the message', function (array $state, string $reason, string $key): void {
    bmuFake([bmuUploadReply(), bmuUploadReply($state)]);

    bmuUpload(User::factory()->create())
        ->assertStatus(422)
        ->assertJsonMissingPath('reason')
        ->assertJsonPath('errors.image.0', __($key));
})->with([
    'infected' => [['status' => 'quarantined', 'scan_status' => 'infected', 'unavailable_reason' => 'infected'], 'infected', 'uploads.image_infected'],
    'undecodable' => [['status' => 'failed', 'scan_status' => 'clean', 'unavailable_reason' => 'encode_failed'], 'encode_failed', 'uploads.image_encode_failed'],
]);

it('never writes the refused image to the local disk, even with the local fallback switched on', function (): void {
    config()->set('edugames.media.cdn.fail_open', true);
    bmuFake([
        bmuUploadReply(),
        bmuUploadReply(['status' => 'failed', 'scan_status' => 'clean', 'unavailable_reason' => 'blocked']),
    ]);

    bmuUpload(User::factory()->create())->assertStatus(422);

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('answers an unfinished upload as processing rather than as a usable image', function (): void {
    config()->set('edugames.media.cdn.poll_ready_attempts', 1);
    bmuFake([bmuUploadReply(), bmuUploadReply()]);

    bmuUpload(User::factory()->create())
        ->assertStatus(202)
        ->assertJsonPath('data.state', 'processing')
        ->assertJsonPath('data.media_uuid', fn (mixed $value): bool => is_string($value) && $value !== '');
});

it('reads the live state of an unfinished upload, and refuses it once the CDN has judged it', function (): void {
    config()->set('edugames.media.cdn.poll_ready_attempts', 1);
    bmuFake([
        bmuUploadReply(),
        bmuUploadReply(),
        bmuUploadReply(['status' => 'failed', 'scan_status' => 'clean', 'unavailable_reason' => 'blocked']),
    ]);

    $user = User::factory()->create();
    $uuid = bmuUpload($user)->assertStatus(202)->json('data.media_uuid');

    $this->actingAs($user)
        ->get('/uz/games/temp-media/'.$uuid.'/state', ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.state', 'refused')
        ->assertJsonPath('data.reference', substr($this->cdnUuid, 0, 8));
});

it('reports an upload the CDN has finished as ready, with its preview url', function (): void {
    config()->set('edugames.media.cdn.poll_ready_attempts', 1);
    bmuFake([
        bmuUploadReply(),
        bmuUploadReply(),
        bmuUploadReply([
            'status' => 'ready',
            'scan_status' => 'clean',
            'preview_url' => 'https://cdn.test/f/'.test()->cdnUuid.'.webp',
        ]),
    ]);

    $user = User::factory()->create();
    $uuid = bmuUpload($user)->assertStatus(202)->json('data.media_uuid');

    $this->actingAs($user)
        ->get('/uz/games/temp-media/'.$uuid.'/state', ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.state', 'ready')
        ->assertJsonPath('data.preview_url', 'https://cdn.test/f/'.$this->cdnUuid.'.webp');
});

it('hides the state of a temporary image from everyone but its owner', function (): void {
    config()->set('edugames.media.cdn.poll_ready_attempts', 1);
    bmuFake([bmuUploadReply(), bmuUploadReply()]);

    $uuid = bmuUpload(User::factory()->create())->assertStatus(202)->json('data.media_uuid');

    $this->actingAs(User::factory()->create())
        ->get('/uz/games/temp-media/'.$uuid.'/state', ['Accept' => 'application/json'])
        ->assertNotFound();
});

it('keeps the picture a question already had when its replacement is refused', function (): void {
    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::sequence()
            ->push(bmuUploadReply(['status' => 'ready', 'scan_status' => 'clean', 'preview_url' => 'https://cdn.test/f/first.webp']), 201)
            ->push(['data' => array_merge(bmuUploadReply()['data'], [
                'uuid' => 'bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb',
                'status' => 'failed',
                'scan_status' => 'clean',
                'unavailable_reason' => 'blocked',
            ])], 201),
    ]);

    $user = User::factory()->create();
    $first = bmuUpload($user)->assertOk()->json('data.media_uuid');

    bmuUpload($user, '/uz/games/questions/image/upload', ['replace_media_uuid' => $first])
        ->assertStatus(422);

    expect(MediaAsset::query()->where('uuid', $first)->exists())->toBeTrue();
});

it('links no picture for an image the CDN will never serve', function (): void {
    $asset = MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => User::factory()->create()->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/blocked',
        'original_name' => 'blocked.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 1024,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
        'metadata' => ['cdn' => [
            'uuid' => (string) Str::uuid(),
            'status' => 'failed',
            'scan_status' => 'clean',
            'unavailable_reason' => 'blocked',
            'preview_url' => null,
        ]],
    ]);

    expect(MediaAssetUrl::image($asset))->toBeNull()
        ->and(MediaAssetUrl::cdnTerminalUnusable((array) $asset->metadata['cdn']))->toBe('blocked');
});

it('keeps linking a picture the CDN is still working on, so the origin route can heal it', function (): void {
    $asset = MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => User::factory()->create()->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/pending',
        'original_name' => 'pending.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 1024,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
        'metadata' => ['cdn' => [
            'uuid' => (string) Str::uuid(),
            'status' => 'processing',
            'scan_status' => 'pending',
            'preview_url' => null,
        ]],
    ]);

    expect(MediaAssetUrl::image($asset, 'uz'))->toContain('/images/')
        ->and(MediaAssetUrl::cdnTerminalUnusable((array) $asset->metadata['cdn']))->toBeNull();
});

it('reads a ready image as usable although a stale block is still stored beside it', function (): void {
    expect(MediaAssetUrl::cdnTerminalUnusable([
        'status' => 'ready',
        'scan_status' => 'clean',
        'unavailable_reason' => 'blocked',
    ]))->toBeNull();
});

function bmuBlockedTempAsset(User $owner, string $kind): MediaAsset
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

function bmuGamePayload(array $questionOverrides = []): array
{
    $questions = array_map(fn (int $index): array => [
        'type' => GameContentService::ITEM_TEST,
        'prompt' => 'Savol '.($index + 1),
        'correct_option' => 0,
        'options' => [
            ['text' => 'A'.$index],
            ['text' => 'B'.$index],
        ],
    ], range(0, 4));

    $questions[0] = array_merge($questions[0], $questionOverrides);

    return [
        'game_key' => GameContentService::GAME_BARABAN,
        'title' => 'Blocked media set',
        'description' => 'Refusal fixture for the blocked media suite.',
        'language' => 'uz',
        'grade_ids' => [(int) App\Models\EducationGrade::query()->value('id')],
        'subject_id' => 'other',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => $questions,
    ];
}

it('refuses to save a question whose picture the CDN will never serve', function (): void {
    $owner = User::factory()->create();
    $asset = bmuBlockedTempAsset($owner, GameContentService::TEMP_QUESTION_IMAGE_KIND);

    $this->actingAs($owner)
        ->post('/uz/games', bmuGamePayload(['temp_image_uuid' => (string) $asset->uuid]))
        ->assertSessionHasErrors('questions.0.image');

    expect(App\Models\ContentSet::query()->where('owner_id', $owner->getKey())->count())->toBe(0);
});

it('refuses to save a cover the CDN will never serve', function (): void {
    $owner = User::factory()->create();
    $asset = bmuBlockedTempAsset($owner, GameContentService::TEMP_COVER_IMAGE_KIND);

    $payload = bmuGamePayload();
    $payload['cover_media_uuid'] = (string) $asset->uuid;

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('cover_image');
});

it('saves a question whose picture the CDN serves', function (): void {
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
        'kind' => GameContentService::TEMP_QUESTION_IMAGE_KIND,
        'metadata' => ['cdn' => [
            'uuid' => $cdnUuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'preview_url' => 'https://cdn.test/f/'.$cdnUuid.'.webp',
        ]],
    ]);

    $this->actingAs($owner)
        ->post('/uz/games', bmuGamePayload(['temp_image_uuid' => (string) $asset->uuid]))
        ->assertSessionHasNoErrors();

    expect((int) App\Models\ContentSet::query()->where('owner_id', $owner->getKey())->firstOrFail()->items()->firstOrFail()->media_id)
        ->toBe((int) $asset->getKey());
});

it('never asks the CDN to delete a blocked object', function (): void {
    Http::fake();
    $owner = User::factory()->create();
    $asset = bmuBlockedTempAsset($owner, GameContentService::TEMP_QUESTION_IMAGE_KIND);

    app(App\Services\Media\MediaUploadService::class)->deleteAssetFile($asset);

    Http::assertNothingSent();
});

it('still deletes an infected object, which is nobody decision to undo', function (): void {
    Http::fake(['https://cdn.test/api/v1/media/*' => Http::response([], 204)]);
    $owner = User::factory()->create();
    $asset = bmuBlockedTempAsset($owner, GameContentService::TEMP_QUESTION_IMAGE_KIND);
    $metadata = $asset->metadata;
    $metadata['cdn']['unavailable_reason'] = 'infected';
    $metadata['cdn']['status'] = 'quarantined';
    $metadata['cdn']['scan_status'] = 'infected';
    $asset->forceFill(['metadata' => $metadata])->save();

    app(App\Services\Media\MediaUploadService::class)->deleteAssetFile($asset->fresh());

    Http::assertSentCount(1);
});
