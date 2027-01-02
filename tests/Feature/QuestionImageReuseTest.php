<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;
use Tests\Support\OnlineQuizEdit;
use Tests\TestCase;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

const IMAGE_REUSE_CDN_UPLOAD_URL = 'https://cdn.test/api/v1/media/upload';

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config()->set('plans.game_set_enforced', false);
    config()->set('edugames.online_quiz.token_secret', 'test-online-quiz-token-secret');
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 0);

    Http::fake(function (Request $request) {
        if ($request->method() === 'POST' && $request->url() === IMAGE_REUSE_CDN_UPLOAD_URL) {
            $uuid = (string) Str::uuid();

            return Http::response(['data' => [
                'uuid' => $uuid,
                'status' => 'ready',
                'scan_status' => 'clean',
                'size' => 1024,
                // The delivery shape the CDN contract documents (`docs/ai/cdn-client-integration.md`);
                // a url outside it is not one the application can render.
                'preview_url' => 'https://cdn.test/f/'.$uuid.'.webp',
            ]], 201);
        }

        return Http::response(['data' => ['deleted' => true]], 200);
    });
});

function imageReuseCdnUploads(): int
{
    return collect(Http::recorded())
        ->filter(fn (array $pair): bool => $pair[0]->method() === 'POST' && $pair[0]->url() === IMAGE_REUSE_CDN_UPLOAD_URL)
        ->count();
}

function imageReuseCdnDeletes(): int
{
    return collect(Http::recorded())
        ->filter(fn (array $pair): bool => $pair[0]->method() === 'DELETE')
        ->count();
}

function imageReuseUploadTempImage(TestCase $test, User $user): string
{
    return (string) $test->actingAs($user)
        ->post('/uz/games/questions/image/upload', [
            'image' => UploadedFile::fake()->image('img-5383.png', 736, 1267),
        ])
        ->assertOk()
        ->json('data.media_uuid');
}

/**
 * @return array<string, mixed>
 */
function imageReuseSetPayload(array $questions): array
{
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
    $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');

    return [
        'game_key' => GameContentService::GAME_TUG_OF_WAR,
        'title' => 'Bitta rasmli to\'plam',
        'description' => 'Image reuse fixture set for the builder suite.',
        'language' => 'uz',
        'grade_id' => $gradeId,
        'grade_ids' => [$gradeId],
        'subject_id' => (string) ($subject?->getKey() ?? 'other'),
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => $questions,
    ];
}

/**
 * @return array<string, mixed>
 */
function imageReuseQuestion(int $index, array $media = []): array
{
    return [
        'type' => 'test',
        'prompt' => 'Savol '.($index + 1),
        'correct_option' => 1,
        'options' => [
            ['text' => 'A'.$index],
            ['text' => 'B'.$index],
        ],
        ...$media,
    ];
}

it('saves one uploaded picture on ten questions as one asset and one CDN object', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $owner = User::factory()->create();
    $mediaUuid = imageReuseUploadTempImage($this, $owner);

    $this->actingAs($owner)
        ->post('/uz/games', imageReuseSetPayload(array_map(
            fn (int $index): array => imageReuseQuestion($index, ['temp_image_uuid' => $mediaUuid]),
            range(0, 9),
        )))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->with('items')->latest('id')->firstOrFail();
    $asset = MediaAsset::query()->where('uuid', $mediaUuid)->firstOrFail();

    expect($set->items)->toHaveCount(10)
        ->and($set->items->pluck('media_id')->unique()->values()->all())->toBe([$asset->getKey()])
        ->and(MediaAsset::query()->count())->toBe(1)
        ->and($asset->kind)->toBe('content-question-image')
        ->and($asset->disk)->toBe('cdn')
        ->and(imageReuseCdnUploads())->toBe(1)
        ->and(imageReuseCdnDeletes())->toBe(0);
});

it('attaches an owner\'s own saved picture on update but never another teacher\'s', function (): void {
    $victim = User::factory()->create();
    $teacher = User::factory()->create();
    $foreignUuid = imageReuseUploadTempImage($this, $victim);
    $this->actingAs($victim)
        ->post('/uz/games', imageReuseSetPayload(array_map(
            fn (int $index): array => imageReuseQuestion($index, $index === 0 ? ['temp_image_uuid' => $foreignUuid] : []),
            range(0, 4),
        )))
        ->assertSessionHasNoErrors();
    $foreign = MediaAsset::query()->where('uuid', $foreignUuid)->firstOrFail();
    expect($foreign->kind)->toBe('content-question-image');

    $ownUuid = imageReuseUploadTempImage($this, $teacher);
    $this->actingAs($teacher)
        ->post('/uz/games', imageReuseSetPayload(array_map(
            fn (int $index): array => imageReuseQuestion($index, $index === 0 ? ['temp_image_uuid' => $ownUuid] : []),
            range(0, 4),
        )))
        ->assertSessionHasNoErrors();
    $set = ContentSet::query()->where('owner_id', $teacher->getKey())->with(['items' => fn ($query) => $query->orderBy('sort_order')])->latest('id')->firstOrFail();
    $items = $set->items->values();
    $own = MediaAsset::query()->where('uuid', $ownUuid)->firstOrFail();

    $this->actingAs($teacher)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, imageReuseSetPayload([
            imageReuseQuestion(0, ['id' => $items[0]->getKey(), 'existing_media_uuid' => $ownUuid]),
            imageReuseQuestion(1, ['id' => $items[1]->getKey(), 'temp_image_uuid' => $ownUuid]),
            imageReuseQuestion(2, ['id' => $items[2]->getKey(), 'temp_image_uuid' => $foreignUuid]),
            imageReuseQuestion(3, ['id' => $items[3]->getKey()]),
            imageReuseQuestion(4, ['id' => $items[4]->getKey()]),
        ])))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $mediaIds = ContentItem::query()->where('set_id', $set->getKey())->orderBy('sort_order')->pluck('media_id')->all();
    $foreign->refresh();

    expect($mediaIds)->toBe([$own->getKey(), $own->getKey(), null, null, null])
        ->and((int) $foreign->user_id)->toBe((int) $victim->getKey())
        ->and($foreign->kind)->toBe('content-question-image');
});

it('keeps the shared picture on the other nine questions when one question clears it', function (): void {
    $owner = User::factory()->create();
    $mediaUuid = imageReuseUploadTempImage($this, $owner);

    $this->actingAs($owner)
        ->post('/uz/games', imageReuseSetPayload(array_map(
            fn (int $index): array => imageReuseQuestion($index, ['temp_image_uuid' => $mediaUuid]),
            range(0, 9),
        )))
        ->assertRedirect();

    $set = ContentSet::query()->with(['items' => fn ($query) => $query->orderBy('sort_order')])->latest('id')->firstOrFail();
    $items = $set->items->values();
    $asset = MediaAsset::query()->where('uuid', $mediaUuid)->firstOrFail();

    $this->actingAs($owner)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, imageReuseSetPayload($items->map(
            fn (ContentItem $item, int $index): array => imageReuseQuestion($index, [
                'id' => $item->getKey(),
                'existing_media_uuid' => $mediaUuid,
                'remove_image' => $index === 0 ? 1 : 0,
            ]),
        )->all())))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $mediaIds = ContentItem::query()->where('set_id', $set->getKey())->orderBy('sort_order')->pluck('media_id')->all();

    expect($mediaIds[0])->toBeNull()
        ->and(array_slice($mediaIds, 1))->toBe(array_fill(0, 9, $asset->getKey()))
        ->and(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue()
        ->and(imageReuseCdnDeletes())->toBe(0);
});

it('attaches a quiz owner\'s own saved picture on subject update but never another teacher\'s', function (): void {
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
    $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');
    $payload = fn (array $questions): array => [
        'name' => 'Bitta rasmli viktorina',
        'description' => 'Image reuse fixture set for the builder suite.',
        'language' => 'uz',
        'grade_id' => $gradeId,
        'grade_ids' => [$gradeId],
        'subject_id' => (string) $subject?->getKey(),
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'theme' => ['preset' => 'yellow'],
        'questions' => array_map(fn (int $index): array => [
            'question_text' => 'Savol '.($index + 1),
            'option_a' => 'A',
            'option_b' => 'B',
            'correct_option' => 0,
            'time_limit_sec' => 20,
            'points' => 1000,
            ...($questions[$index] ?? []),
        ], range(0, 4)),
    ];
    $victim = User::factory()->create();
    $teacher = User::factory()->create();

    $foreignUuid = imageReuseUploadTempImage($this, $victim);
    $this->actingAs($victim)
        ->post('/uz/games/online-quiz/subjects', $payload([0 => ['temp_image_uuid' => $foreignUuid]]))
        ->assertSessionHasNoErrors();
    $foreign = MediaAsset::query()->where('uuid', $foreignUuid)->firstOrFail();
    expect($foreign->kind)->toBe('online-quiz-question-image');

    $ownUuid = imageReuseUploadTempImage($this, $teacher);
    $this->actingAs($teacher)
        ->post('/uz/games/online-quiz/subjects', $payload([0 => ['temp_image_uuid' => $ownUuid]]))
        ->assertSessionHasNoErrors();
    $quiz = OnlineQuizSubject::query()->where('user_id', $teacher->getKey())->latest('id')->firstOrFail();
    $questions = OnlineQuizQuestion::query()->where('subject_id', $quiz->getKey())->orderBy('sort_order')->get()->values();
    $own = MediaAsset::query()->where('uuid', $ownUuid)->firstOrFail();

    $this->actingAs($teacher)
        ->put('/uz/games/online-quiz/subjects/'.$quiz->getKey(), OnlineQuizEdit::opened($quiz, $payload($questions->map(
            fn (OnlineQuizQuestion $question, int $index): array => ['question_id' => $question->getKey()] + match ($index) {
                0 => ['existing_media_uuid' => $ownUuid],
                1 => ['temp_image_uuid' => $ownUuid],
                2 => ['temp_image_uuid' => $foreignUuid],
                default => [],
            },
        )->all())))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $foreign->refresh();

    expect(OnlineQuizQuestion::query()->where('subject_id', $quiz->getKey())->orderBy('sort_order')->pluck('image_media_id')->all())
        ->toBe([$own->getKey(), $own->getKey(), null, null, null])
        ->and((int) $foreign->user_id)->toBe((int) $victim->getKey())
        ->and($foreign->kind)->toBe('online-quiz-question-image');
});

it('keeps a picture shared by five quiz questions when one question is deleted', function (): void {
    $owner = User::factory()->create();
    $mediaUuid = imageReuseUploadTempImage($this, $owner);
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
    $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');

    $this->actingAs($owner)
        ->post('/uz/games/online-quiz/subjects', [
            'name' => 'Bitta rasmli viktorina',
            'description' => 'Image reuse fixture set for the builder suite.',
            'language' => 'uz',
            'grade_id' => $gradeId,
            'grade_ids' => [$gradeId],
            'subject_id' => (string) $subject?->getKey(),
            'visibility' => GameContentService::VISIBILITY_PRIVATE,
            'theme' => ['preset' => 'yellow'],
            'questions' => array_map(fn (int $index): array => [
                'question_text' => 'Savol '.($index + 1),
                'option_a' => 'A',
                'option_b' => 'B',
                'correct_option' => 0,
                'time_limit_sec' => 20,
                'points' => 1000,
                'temp_image_uuid' => $mediaUuid,
            ], range(0, 4)),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $quiz = OnlineQuizSubject::query()->latest('id')->firstOrFail();
    $asset = MediaAsset::query()->where('uuid', $mediaUuid)->firstOrFail();
    $questions = OnlineQuizQuestion::query()->where('subject_id', $quiz->getKey())->orderBy('sort_order')->get();

    expect($questions->pluck('image_media_id')->unique()->values()->all())->toBe([$asset->getKey()])
        ->and(MediaAsset::query()->count())->toBe(1)
        ->and(imageReuseCdnUploads())->toBe(1);

    $this->actingAs($owner)
        ->delete('/uz/games/online-quiz/subjects/'.$quiz->getKey().'/questions/'.$questions->first()->getKey())
        ->assertRedirect();

    expect(OnlineQuizQuestion::query()->where('subject_id', $quiz->getKey())->pluck('image_media_id')->all())
        ->toBe(array_fill(0, 4, $asset->getKey()))
        ->and(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue()
        ->and(imageReuseCdnDeletes())->toBe(0);
});

it('renders the reuse button and picker only while the flag is on', function (bool $enabled): void {
    config()->set('games.builder.image_reuse_enabled', $enabled);
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);

    foreach ([
        '/uz/games/create?game=tug-of-war',
        '/uz/games/'.$set->uuid.'/edit',
        '/uz/games/create?game=true-false',
        '/uz/games/create?game=baraban',
        '/uz/games/online-quiz/create',
    ] as $page) {
        $html = $this->actingAs($owner)->get($page)->assertOk()->getContent();

        expect(str_contains($html, 'openImageReuse(question)'))->toBe($enabled, $page)
            ->and(str_contains($html, 'data-image-reuse-dialog'))->toBe($enabled, $page)
            ->and(str_contains($html, 'imageReuse: {'))->toBe($enabled, $page)
            ->and(str_contains($html, e(__('games.builder.reuse_image_title'))))->toBe($enabled, $page);
    }
})->with([
    'flag on' => [true],
    'flag off' => [false],
]);
