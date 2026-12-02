<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    Cache::flush();
});

function makeQuestionImageAsset(User $owner): MediaAsset
{
    Storage::disk('local')->put('questions/test.webp', 'img');

    return MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'questions/test.webp',
        'original_name' => 'test.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
    ]);
}

function makeContentSet(User $owner, string $visibility): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Test Set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);
}

it('denies cross-user access to a private question image (IDOR guard)', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $asset = makeQuestionImageAsset($owner);
    $set = makeContentSet($owner, GameContentService::VISIBILITY_PRIVATE);

    ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'media_id' => $asset->getKey(),
        'type' => 'question',
        'prompt' => 'Test question?',
        'sort_order' => 1,
    ]);

    // Non-owner should get 404, not 403 (no information leak)
    $this->actingAs($other)
        ->get('/uz/images/'.$asset->uuid)
        ->assertNotFound();
});

it('allows the owner to access their own private question image', function (): void {
    $owner = User::factory()->create();

    $asset = makeQuestionImageAsset($owner);
    $set = makeContentSet($owner, GameContentService::VISIBILITY_PRIVATE);

    ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'media_id' => $asset->getKey(),
        'type' => 'question',
        'prompt' => 'Test question?',
        'sort_order' => 1,
    ]);

    $this->actingAs($owner)
        ->get('/uz/images/'.$asset->uuid)
        ->assertOk();
});

it('allows any visitor to access a public question image', function (): void {
    $owner = User::factory()->create();

    $asset = makeQuestionImageAsset($owner);
    $set = makeContentSet($owner, GameContentService::VISIBILITY_PUBLIC);

    ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'media_id' => $asset->getKey(),
        'type' => 'question',
        'prompt' => 'Test question?',
        'sort_order' => 1,
    ]);

    $this->get('/uz/images/'.$asset->uuid)
        ->assertOk();
});

it('stops serving a question image after it is detached from content', function (): void {
    $owner = User::factory()->create();

    $asset = makeQuestionImageAsset($owner);
    $set = makeContentSet($owner, GameContentService::VISIBILITY_PUBLIC);

    $item = ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'media_id' => $asset->getKey(),
        'type' => 'question',
        'prompt' => 'Detached question?',
        'sort_order' => 1,
    ]);

    $this->get('/uz/images/'.$asset->uuid)->assertOk();

    $item->delete();

    $this->get('/uz/images/'.$asset->uuid)->assertNotFound();
});

it('denies a guest access to an orphaned question image', function (): void {
    $owner = User::factory()->create();

    $asset = makeQuestionImageAsset($owner);

    // No ContentItem links the asset → orphan
    $this->get('/uz/images/'.$asset->uuid)
        ->assertNotFound();
});

it('revalidates an authorized question image with an etag and answers 304', function (): void {
    $owner = User::factory()->create();

    $asset = makeQuestionImageAsset($owner);
    $set = makeContentSet($owner, GameContentService::VISIBILITY_PRIVATE);

    ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'media_id' => $asset->getKey(),
        'type' => 'question',
        'prompt' => 'Test question?',
        'sort_order' => 1,
    ]);

    $first = $this->actingAs($owner)
        ->get('/uz/images/'.$asset->uuid)
        ->assertOk();

    $etag = (string) $first->headers->get('ETag');

    expect($etag)->not->toBe('');

    $this->actingAs($owner)
        ->get('/uz/images/'.$asset->uuid, ['If-None-Match' => $etag])
        ->assertStatus(304);
});

it('authorizes before revalidating so a stale etag never leaks a 304 to a stranger', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $asset = makeQuestionImageAsset($owner);
    $set = makeContentSet($owner, GameContentService::VISIBILITY_PRIVATE);

    ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'media_id' => $asset->getKey(),
        'type' => 'question',
        'prompt' => 'Test question?',
        'sort_order' => 1,
    ]);

    $etag = (string) $this->actingAs($owner)
        ->get('/uz/images/'.$asset->uuid)
        ->assertOk()
        ->headers->get('ETag');

    // A valid validator must not short-circuit the ownership check: a non-owner
    // holding the etag still gets 404, never a 304 "yes, that file is current".
    $this->actingAs($other)
        ->get('/uz/images/'.$asset->uuid, ['If-None-Match' => $etag])
        ->assertNotFound();
});

it('forces an svg question image to download instead of rendering inline', function (): void {
    $owner = User::factory()->create();

    Storage::disk('local')->put('questions/legacy.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

    $asset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'questions/legacy.svg',
        'original_name' => 'legacy.svg',
        'mime_type' => 'image/svg+xml',
        'size_bytes' => 42,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
    ]);

    $set = makeContentSet($owner, GameContentService::VISIBILITY_PUBLIC);

    ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'media_id' => $asset->getKey(),
        'type' => 'question',
        'prompt' => 'Legacy svg question?',
        'sort_order' => 1,
    ]);

    $response = $this->get('/uz/images/'.$asset->uuid)->assertOk();

    expect((string) $response->headers->get('Content-Disposition'))->toContain('attachment');
});

it('denies cross-user access to a private online-quiz question image', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    Storage::disk('local')->put('questions/quiz.webp', 'img');

    $asset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'questions/quiz.webp',
        'original_name' => 'quiz.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => 'online-quiz-question-image',
    ]);

    $subject = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Test Subject',
        'slug' => 'test-subject-'.Str::random(6),
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
    ]);

    OnlineQuizQuestion::query()->create([
        'subject_id' => $subject->getKey(),
        'image_media_id' => $asset->getKey(),
        'question_text' => 'What is this?',
        'option_a' => 'A',
        'option_b' => 'B',
        'option_c' => 'C',
        'option_d' => 'D',
        'correct_option' => 0,
    ]);

    $this->actingAs($other)
        ->get('/uz/images/'.$asset->uuid)
        ->assertNotFound();
});

it('serves a question image shared across sets when a later holder is viewable', function (string $firstHolder): void {
    $owner = User::factory()->create();
    $asset = makeQuestionImageAsset($owner);
    $first = makeContentSet($owner, GameContentService::VISIBILITY_PRIVATE);
    $public = makeContentSet($owner, GameContentService::VISIBILITY_PUBLIC);

    foreach ([$first, $public] as $sort => $set) {
        ContentItem::query()->create([
            'set_id' => $set->getKey(),
            'media_id' => $asset->getKey(),
            'type' => 'question',
            'prompt' => 'Shared picture?',
            'sort_order' => $sort,
        ]);
    }

    if ($firstHolder === 'trashed') {
        $first->delete();
    }

    $response = $this->get('/uz/images/'.$asset->uuid)->assertOk();

    expect((string) $response->headers->get('Cache-Control'))->toContain('public');
})->with(['private set first' => 'private', 'trashed set first' => 'trashed']);

it('still hides a question image shared only by private sets from a stranger', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $asset = makeQuestionImageAsset($owner);

    foreach ([0, 1] as $sort) {
        ContentItem::query()->create([
            'set_id' => makeContentSet($owner, GameContentService::VISIBILITY_PRIVATE)->getKey(),
            'media_id' => $asset->getKey(),
            'type' => 'question',
            'prompt' => 'Private picture?',
            'sort_order' => $sort,
        ]);
    }

    $this->actingAs($stranger)->get('/uz/images/'.$asset->uuid)->assertNotFound();

    $cacheControl = (string) $this->actingAs($owner)->get('/uz/images/'.$asset->uuid)->assertOk()->headers->get('Cache-Control');

    expect($cacheControl)->toContain('private')
        ->and($cacheControl)->not->toContain('public');
});

it('falls through to a public quiz holder when the set holding the same image is not viewable', function (): void {
    $owner = User::factory()->create();
    $asset = makeQuestionImageAsset($owner);

    ContentItem::query()->create([
        'set_id' => makeContentSet($owner, GameContentService::VISIBILITY_PRIVATE)->getKey(),
        'media_id' => $asset->getKey(),
        'type' => 'question',
        'prompt' => 'Private set picture?',
        'sort_order' => 0,
    ]);

    $subject = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Public quiz',
        'slug' => 'public-quiz-'.Str::random(6),
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);

    OnlineQuizQuestion::query()->create([
        'subject_id' => $subject->getKey(),
        'image_media_id' => $asset->getKey(),
        'question_text' => 'Public quiz picture?',
        'option_a' => 'A',
        'option_b' => 'B',
        'option_c' => 'C',
        'option_d' => 'D',
        'correct_option' => 0,
    ]);

    $response = $this->get('/uz/images/'.$asset->uuid)->assertOk();

    expect((string) $response->headers->get('Cache-Control'))->toContain('public');
});
