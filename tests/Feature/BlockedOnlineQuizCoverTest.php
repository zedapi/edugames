<?php

use App\Models\EducationGrade;
use App\Models\MediaAsset;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\OnlineQuizEdit;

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

function oqcBlockedAsset(User $owner, string $kind): MediaAsset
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

function oqcSubject(User $owner, ?MediaAsset $cover = null): OnlineQuizSubject
{
    return OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Cover refusal subject',
        'slug' => 'cover-refusal-'.Str::random(6),
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'cover_media_id' => $cover?->getKey(),
        'is_active' => true,
    ]);
}

function oqcSubjectPayload(array $overrides = []): array
{
    return array_replace([
        'name' => 'Cover refusal subject',
        'description' => 'Refusal fixture',
        'language' => 'uz',
        'grade_ids' => [(int) EducationGrade::query()->value('id')],
        'subject_id' => 'other',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => [[
            'question_text' => 'Bu nima?',
            'option_a' => 'A',
            'option_b' => 'B',
            'correct_option' => 0,
            'time_limit_sec' => 30,
            'points' => 100,
        ]],
    ], $overrides);
}

function oqcCdnRefusesTheUpload(): void
{
    $accepted = ['data' => [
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
        'created_at' => '2026-11-02T10:00:00Z',
        'unavailable_reason' => null,
    ]];

    $blocked = $accepted;
    $blocked['data']['status'] = 'failed';
    $blocked['data']['scan_status'] = 'clean';
    $blocked['data']['unavailable_reason'] = 'blocked';

    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response($accepted, 201),
        'https://cdn.test/api/v1/media/*' => Http::sequence()->push($blocked, 200)->whenEmpty(Http::response($blocked, 200)),
    ]);
}

it('refuses a claimed cover the CDN will never serve, on create', function (): void {
    $owner = User::factory()->create();
    $asset = oqcBlockedAsset($owner, GameContentService::TEMP_COVER_IMAGE_KIND);

    $this->actingAs($owner)
        ->post('/uz/games/online-quiz/subjects', oqcSubjectPayload([
            'cover_media_uuid' => (string) $asset->uuid,
        ]))
        ->assertSessionHasErrors('cover_image');

    expect(OnlineQuizSubject::query()->where('user_id', $owner->getKey())->count())->toBe(0);
});

it('refuses a claimed cover the CDN will never serve, on update', function (): void {
    $owner = User::factory()->create();
    $subject = oqcSubject($owner);
    $asset = oqcBlockedAsset($owner, GameContentService::TEMP_COVER_IMAGE_KIND);

    $this->actingAs($owner)
        ->put('/uz/games/online-quiz/subjects/'.$subject->getKey(), OnlineQuizEdit::opened($subject, oqcSubjectPayload([
            'cover_media_uuid' => (string) $asset->uuid,
        ])))
        ->assertSessionHasErrors('cover_image');

    expect((int) $subject->fresh()->cover_media_id)->toBe(0);
});

it('refuses an existing cover the CDN will never serve', function (): void {
    $owner = User::factory()->create();
    $subject = oqcSubject($owner);
    $asset = oqcBlockedAsset($owner, GameContentService::COVER_IMAGE_KIND);

    $this->actingAs($owner)
        ->put('/uz/games/online-quiz/subjects/'.$subject->getKey(), OnlineQuizEdit::opened($subject, oqcSubjectPayload([
            'existing_cover_media_uuid' => (string) $asset->uuid,
        ])))
        ->assertSessionHasErrors('cover_image');

    expect((int) $subject->fresh()->cover_media_id)->toBe(0);
});

it('names the field instead of answering 500 when the CDN refuses a cover uploaded in the update', function (): void {
    oqcCdnRefusesTheUpload();

    $owner = User::factory()->create();
    $subject = oqcSubject($owner);

    $this->actingAs($owner)
        ->put('/uz/games/online-quiz/subjects/'.$subject->getKey(), OnlineQuizEdit::opened($subject, oqcSubjectPayload([
            'cover_image' => UploadedFile::fake()->image('cover.png', 640, 480),
        ])))
        ->assertStatus(302)
        ->assertSessionHasErrors('cover_image');

    expect((int) $subject->fresh()->cover_media_id)->toBe(0);
});

it('still saves a subject whose cover was blocked after it was stored', function (): void {
    $owner = User::factory()->create();
    $blocked = oqcBlockedAsset($owner, GameContentService::COVER_IMAGE_KIND);
    $subject = oqcSubject($owner, $blocked);

    $this->actingAs($owner)
        ->put('/uz/games/online-quiz/subjects/'.$subject->getKey(), OnlineQuizEdit::opened($subject, oqcSubjectPayload([
            'name' => 'Renamed while the cover is blocked',
        ])))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($subject->fresh()->name)->toBe('Renamed while the cover is blocked')
        ->and((int) $subject->fresh()->cover_media_id)->toBe((int) $blocked->getKey());
});
