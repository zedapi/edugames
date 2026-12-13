<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    // Media ownership, not billing: several cases build two sets for one owner,
    // which the per-surface game_set quota refuses. GameSetQuotaTest owns that
    // boundary, and a refusal here carries no validation error to assert on.
    config()->set('plans.game_set_enforced', false);
});

const MEDIA_CLAIM_ONLINE_QUIZ_IMAGE_KIND = 'online-quiz-question-image';

/**
 * Every media identifier is exercised twice: once on the uuid contract the clients
 * now post, and once on the deprecated integer key still accepted from builder
 * drafts saved before the switch.
 */
dataset('mediaClaimIdentifierStyles', [
    'uuid' => ['uuid'],
    'legacy id' => ['legacy'],
]);

function mediaClaimField(string $style, string $base): string
{
    return $base.($style === 'uuid' ? '_uuid' : '_id');
}

function mediaClaimValue(string $style, MediaAsset $asset): int|string
{
    return $style === 'uuid' ? (string) $asset->uuid : (int) $asset->getKey();
}

function mediaClaimGradeId(): int
{
    return (int) EducationGrade::query()->value('id');
}

/**
 * @return array<int, array<string, mixed>>
 */
function mediaClaimQuestions(int $count = 5): array
{
    return array_map(fn (int $index): array => [
        'type' => GameContentService::ITEM_TEST,
        'prompt' => 'Savol '.($index + 1),
        'correct_option' => 0,
        'options' => [
            ['text' => 'A'.$index],
            ['text' => 'B'.$index],
        ],
    ], range(0, $count - 1));
}

/**
 * Baraban shares the default question branch of the game form request with
 * tug-of-war, but carries no per-plan set allowance, so one owner may create
 * several sets in a single test (needed by the positive controls).
 *
 * @return array<string, mixed>
 */
function mediaClaimGamePayload(array $overrides = []): array
{
    return array_replace_recursive([
        'game_key' => GameContentService::GAME_BARABAN,
        'title' => 'Media claim set',
        'description' => 'Ownership fixture for the media claim suite.',
        'language' => 'uz',
        'grade_ids' => [mediaClaimGradeId()],
        'subject_id' => 'other',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => mediaClaimQuestions(),
    ], $overrides);
}

/**
 * @return array<string, mixed>
 */
function mediaClaimMatchPairsPayload(): array
{
    return [
        'game_key' => GameContentService::GAME_MATCH_PAIRS,
        'title' => 'Media claim pairs',
        'description' => 'Media claim fixture for the match pairs suite.',
        'language' => 'uz',
        'grade_ids' => [mediaClaimGradeId()],
        'subject_id' => 'other',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => array_map(fn (int $index): array => [
            'left_type' => 'text',
            'left_text' => 'Chap '.$index,
            'right_type' => 'text',
            'right_text' => "O'ng ".$index,
        ], range(0, 4)),
    ];
}

/**
 * @return array<string, mixed>
 */
function mediaClaimGroupingPayload(): array
{
    return [
        'game_key' => GameContentService::GAME_GROUPING,
        'title' => 'Media claim grouping',
        'description' => 'Media claim fixture for the grouping suite.',
        'language' => 'uz',
        'grade_ids' => [mediaClaimGradeId()],
        'subject_id' => 'other',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'groups' => [
            ['key' => 'alpha', 'name' => 'Guruh A', 'color' => 'emerald'],
            ['key' => 'beta', 'name' => 'Guruh B', 'color' => 'blue'],
        ],
        'questions' => [
            ['group_key' => 'alpha', 'type' => 'text', 'text' => 'Element 1'],
            ['group_key' => 'beta', 'type' => 'text', 'text' => 'Element 2'],
        ],
    ];
}

function mediaClaimUploadTempQuestionImage(TestCase $test, User $user): MediaAsset
{
    $data = $test->actingAs($user)
        ->post('/uz/games/questions/image/upload', [
            'image' => UploadedFile::fake()->image('question-'.Str::random(6).'.png', 640, 640),
        ])
        ->assertOk()
        ->json('data');

    return MediaAsset::query()->where('uuid', (string) $data['media_uuid'])->firstOrFail();
}

function mediaClaimUploadTempCoverImage(TestCase $test, User $user): MediaAsset
{
    $data = $test->actingAs($user)
        ->post('/uz/games/cover-image/upload', [
            'image' => UploadedFile::fake()->image('cover-'.Str::random(6).'.png', 640, 640),
        ])
        ->assertOk()
        ->json('data');

    return MediaAsset::query()->where('uuid', (string) $data['media_uuid'])->firstOrFail();
}

function mediaClaimStoredAsset(User $owner, string $kind): MediaAsset
{
    $path = 'content/questions/'.Str::uuid().'.webp';
    Storage::disk('local')->put($path, 'binary');

    return MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => $path,
        'original_name' => 'stored.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 6,
        'kind' => $kind,
    ]);
}

function mediaClaimAssertUntouched(MediaAsset $asset): void
{
    $fresh = MediaAsset::query()->find($asset->getKey());

    expect($fresh)->not->toBeNull()
        ->and((int) $fresh->user_id)->toBe((int) $asset->user_id)
        ->and((string) $fresh->kind)->toBe((string) $asset->kind)
        ->and((string) $fresh->path)->toBe((string) $asset->path);

    Storage::disk('local')->assertExists((string) $asset->path);
}

function mediaClaimOnlineQuizSubject(User $owner): OnlineQuizSubject
{
    return OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Ownership subject',
        'slug' => 'ownership-subject-'.Str::random(6),
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'is_active' => true,
    ]);
}

/**
 * @return array<string, mixed>
 */
function mediaClaimOnlineQuizQuestionPayload(array $overrides = []): array
{
    return array_replace([
        'question_text' => 'Bu nima?',
        'option_a' => 'A',
        'option_b' => 'B',
        'correct_option' => 0,
        'time_limit_sec' => 30,
        'points' => 1000,
    ], $overrides);
}

// ── upload response contract ─────────────────────────────────────────────────

it('returns the media uuid and never the internal id from the image upload endpoints', function (): void {
    $user = User::factory()->create();

    foreach (['/uz/games/questions/image/upload', '/uz/games/cover-image/upload'] as $endpoint) {
        $data = $this->actingAs($user)
            ->post($endpoint, [
                'image' => UploadedFile::fake()->image('upload.png', 640, 640),
            ])
            ->assertOk()
            ->json('data');

        expect($data)->not->toHaveKey('media_id')
            ->and($data)->toHaveKeys(['media_uuid', 'original_name', 'preview_url'])
            ->and(Str::isUuid((string) $data['media_uuid']))->toBeTrue();

        $asset = MediaAsset::query()->where('uuid', (string) $data['media_uuid'])->first();

        // Compare whole path segments, not a substring: the URL carries a uuid and
        // `str_contains('/1')` matched any uuid that merely started with "1",
        // failing roughly one run in sixteen for reasons unrelated to id leakage.
        $segments = explode('/', (string) parse_url((string) $data['preview_url'], PHP_URL_PATH));

        expect($asset)->not->toBeNull()
            ->and((int) $asset->user_id)->toBe((int) $user->getKey())
            // Proves the parse produced real segments, so the check below is not vacuous.
            ->and($segments)->toContain((string) $asset->uuid)
            ->and($segments)->not->toContain((string) $asset->getKey());
    }
});

// ── questions.*.temp_image_uuid / temp_image_id ──────────────────────────────

it('does not attach a foreign temporary question image to a new game set', function (string $style): void {
    $victim = User::factory()->create();
    $attacker = User::factory()->create();

    $victimAsset = mediaClaimUploadTempQuestionImage($this, $victim);

    $payload = mediaClaimGamePayload();
    $payload['questions'][0][mediaClaimField($style, 'temp_image')] = mediaClaimValue($style, $victimAsset);

    $this->actingAs($attacker)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->where('owner_id', $attacker->getKey())->latest('id')->firstOrFail();
    $item = $set->items()->orderBy('sort_order')->firstOrFail();

    expect($item->media_id)->toBeNull();

    mediaClaimAssertUntouched($victimAsset);
})->with('mediaClaimIdentifierStyles');

it('attaches an owned temporary question image to a new game set', function (string $style): void {
    $owner = User::factory()->create();

    $asset = mediaClaimUploadTempQuestionImage($this, $owner);

    $payload = mediaClaimGamePayload();
    $payload['questions'][0][mediaClaimField($style, 'temp_image')] = mediaClaimValue($style, $asset);

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->where('owner_id', $owner->getKey())->latest('id')->firstOrFail();
    $item = $set->items()->orderBy('sort_order')->firstOrFail();

    expect((int) $item->media_id)->toBe((int) $asset->getKey())
        ->and((string) $asset->fresh()->kind)->toBe(GameContentService::QUESTION_IMAGE_KIND);
})->with('mediaClaimIdentifierStyles');

// ── questions.*.existing_media_uuid / existing_media_id ──────────────────────

it('does not attach a foreign existing question image to a new game set', function (string $style): void {
    $victim = User::factory()->create();
    $attacker = User::factory()->create();

    $victimAsset = mediaClaimStoredAsset($victim, GameContentService::QUESTION_IMAGE_KIND);

    $payload = mediaClaimGamePayload();
    $payload['questions'][0][mediaClaimField($style, 'existing_media')] = mediaClaimValue($style, $victimAsset);

    $this->actingAs($attacker)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->where('owner_id', $attacker->getKey())->latest('id')->firstOrFail();
    $item = $set->items()->orderBy('sort_order')->firstOrFail();

    expect($item->media_id)->toBeNull();

    mediaClaimAssertUntouched($victimAsset);
})->with('mediaClaimIdentifierStyles');

it('attaches an owned existing question image to a new game set', function (string $style): void {
    $owner = User::factory()->create();

    $asset = mediaClaimStoredAsset($owner, GameContentService::QUESTION_IMAGE_KIND);

    $payload = mediaClaimGamePayload();
    $payload['questions'][0][mediaClaimField($style, 'existing_media')] = mediaClaimValue($style, $asset);

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->where('owner_id', $owner->getKey())->latest('id')->firstOrFail();
    $item = $set->items()->orderBy('sort_order')->firstOrFail();

    expect((int) $item->media_id)->toBe((int) $asset->getKey());
})->with('mediaClaimIdentifierStyles');

// ── cover_media_* / existing_cover_media_* ──────────────────────────────────

it('does not attach a foreign cover image to a new game set', function (string $style): void {
    $victim = User::factory()->create();
    $attacker = User::factory()->create();

    $victimTempCover = mediaClaimUploadTempCoverImage($this, $victim);
    $victimCover = mediaClaimStoredAsset($victim, GameContentService::COVER_IMAGE_KIND);

    $this->actingAs($attacker)
        ->post('/uz/games', mediaClaimGamePayload([
            'title' => 'Foreign temp cover',
            mediaClaimField($style, 'cover_media') => mediaClaimValue($style, $victimTempCover),
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->actingAs($attacker)
        ->post('/uz/games', mediaClaimGamePayload([
            'title' => 'Foreign existing cover',
            mediaClaimField($style, 'existing_cover_media') => mediaClaimValue($style, $victimCover),
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $sets = ContentSet::query()->where('owner_id', $attacker->getKey())->get();

    expect($sets)->toHaveCount(2)
        ->and($sets->pluck('cover_media_id')->filter()->all())->toBe([]);

    mediaClaimAssertUntouched($victimTempCover);
    mediaClaimAssertUntouched($victimCover);
})->with('mediaClaimIdentifierStyles');

it('attaches an owned cover image to a new game set', function (string $style): void {
    $owner = User::factory()->create();

    $tempCover = mediaClaimUploadTempCoverImage($this, $owner);
    $existingCover = mediaClaimStoredAsset($owner, GameContentService::COVER_IMAGE_KIND);

    $this->actingAs($owner)
        ->post('/uz/games', mediaClaimGamePayload([
            'title' => 'Owned temp cover',
            mediaClaimField($style, 'cover_media') => mediaClaimValue($style, $tempCover),
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->actingAs($owner)
        ->post('/uz/games', mediaClaimGamePayload([
            'title' => 'Owned existing cover',
            mediaClaimField($style, 'existing_cover_media') => mediaClaimValue($style, $existingCover),
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $sets = ContentSet::query()
        ->where('owner_id', $owner->getKey())
        ->get()
        ->keyBy('title');

    expect((int) $sets['Owned temp cover']->cover_media_id)->toBe((int) $tempCover->getKey())
        ->and((int) $sets['Owned existing cover']->cover_media_id)->toBe((int) $existingCover->getKey())
        ->and((string) $tempCover->fresh()->kind)->toBe(GameContentService::COVER_IMAGE_KIND);
})->with('mediaClaimIdentifierStyles');

// ── match pairs left/right media ─────────────────────────────────────────────

it('does not attach foreign match pair images to either side', function (string $style): void {
    $victim = User::factory()->create();
    $attacker = User::factory()->create();

    $victimTemp = mediaClaimUploadTempQuestionImage($this, $victim);
    $victimExisting = mediaClaimStoredAsset($victim, GameContentService::QUESTION_IMAGE_KIND);

    $payload = mediaClaimMatchPairsPayload();
    $payload['questions'][0]['left_type'] = 'image';
    $payload['questions'][0][mediaClaimField($style, 'left_temp_image')] = mediaClaimValue($style, $victimTemp);
    $payload['questions'][0]['right_type'] = 'image';
    $payload['questions'][0][mediaClaimField($style, 'right_existing_media')] = mediaClaimValue($style, $victimExisting);

    $this->actingAs($attacker)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->where('owner_id', $attacker->getKey())->latest('id')->firstOrFail();
    $item = $set->items()->with('options')->orderBy('sort_order')->firstOrFail();

    expect($item->media_id)->toBeNull()
        ->and($item->options->first()?->media_id)->toBeNull();

    mediaClaimAssertUntouched($victimTemp);
    mediaClaimAssertUntouched($victimExisting);
})->with('mediaClaimIdentifierStyles');

it('attaches owned match pair images to both sides', function (string $style): void {
    $owner = User::factory()->create();

    $temp = mediaClaimUploadTempQuestionImage($this, $owner);
    $existing = mediaClaimStoredAsset($owner, GameContentService::QUESTION_IMAGE_KIND);

    $payload = mediaClaimMatchPairsPayload();
    $payload['questions'][0]['left_type'] = 'image';
    $payload['questions'][0][mediaClaimField($style, 'left_temp_image')] = mediaClaimValue($style, $temp);
    $payload['questions'][0]['right_type'] = 'image';
    $payload['questions'][0][mediaClaimField($style, 'right_existing_media')] = mediaClaimValue($style, $existing);

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->where('owner_id', $owner->getKey())->latest('id')->firstOrFail();
    $item = $set->items()->with('options')->orderBy('sort_order')->firstOrFail();

    expect((int) $item->media_id)->toBe((int) $temp->getKey())
        ->and((int) $item->options->first()?->media_id)->toBe((int) $existing->getKey());
})->with('mediaClaimIdentifierStyles');

// ── grouping groups.*.temp_background_* ──────────────────────────────────────

it('rejects a foreign grouping background image and creates nothing', function (string $style): void {
    $victim = User::factory()->create();
    $attacker = User::factory()->create();

    $victimTemp = mediaClaimUploadTempQuestionImage($this, $victim);

    $payload = mediaClaimGroupingPayload();
    $payload['groups'][0][mediaClaimField($style, 'temp_background')] = mediaClaimValue($style, $victimTemp);

    $this->actingAs($attacker)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('questions');

    expect(ContentSet::query()->where('owner_id', $attacker->getKey())->count())->toBe(0);

    mediaClaimAssertUntouched($victimTemp);
})->with('mediaClaimIdentifierStyles');

it('attaches an owned grouping background image to the group item', function (string $style): void {
    $owner = User::factory()->create();

    $temp = mediaClaimUploadTempQuestionImage($this, $owner);

    $payload = mediaClaimGroupingPayload();
    $payload['groups'][0][mediaClaimField($style, 'temp_background')] = mediaClaimValue($style, $temp);

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->where('owner_id', $owner->getKey())->latest('id')->firstOrFail();
    $group = ContentItem::query()
        ->where('set_id', $set->getKey())
        ->where('type', GameContentService::ITEM_GROUPING_GROUP)
        ->orderBy('sort_order')
        ->firstOrFail();

    expect((int) $group->media_id)->toBe((int) $temp->getKey());
})->with('mediaClaimIdentifierStyles');

// ── upload endpoints: replace_media_uuid / replace_media_id ──────────────────

it('does not delete a foreign asset through the upload replace fields', function (string $style): void {
    $victim = User::factory()->create();
    $attacker = User::factory()->create();

    $victimQuestion = mediaClaimUploadTempQuestionImage($this, $victim);
    $victimCover = mediaClaimUploadTempCoverImage($this, $victim);

    $questionUpload = $this->actingAs($attacker)
        ->post('/uz/games/questions/image/upload', [
            'image' => UploadedFile::fake()->image('attacker-question.png', 640, 640),
            mediaClaimField($style, 'replace_media') => mediaClaimValue($style, $victimQuestion),
        ])
        ->assertOk()
        ->json('data');

    $coverUpload = $this->actingAs($attacker)
        ->post('/uz/games/cover-image/upload', [
            'image' => UploadedFile::fake()->image('attacker-cover.png', 640, 640),
            mediaClaimField($style, 'replace_media') => mediaClaimValue($style, $victimCover),
        ])
        ->assertOk()
        ->json('data');

    mediaClaimAssertUntouched($victimQuestion);
    mediaClaimAssertUntouched($victimCover);

    $attackerQuestion = MediaAsset::query()->where('uuid', (string) $questionUpload['media_uuid'])->firstOrFail();
    $attackerCover = MediaAsset::query()->where('uuid', (string) $coverUpload['media_uuid'])->firstOrFail();

    expect((int) $attackerQuestion->user_id)->toBe((int) $attacker->getKey())
        ->and((int) $attackerQuestion->getKey())->not->toBe((int) $victimQuestion->getKey())
        ->and((int) $attackerCover->user_id)->toBe((int) $attacker->getKey())
        ->and((int) $attackerCover->getKey())->not->toBe((int) $victimCover->getKey());
})->with('mediaClaimIdentifierStyles');

it('deletes an owned asset through the upload replace fields', function (string $style): void {
    $owner = User::factory()->create();

    $question = mediaClaimUploadTempQuestionImage($this, $owner);
    $cover = mediaClaimUploadTempCoverImage($this, $owner);

    $this->actingAs($owner)
        ->post('/uz/games/questions/image/upload', [
            'image' => UploadedFile::fake()->image('replacement-question.png', 640, 640),
            mediaClaimField($style, 'replace_media') => mediaClaimValue($style, $question),
        ])
        ->assertOk();

    $this->actingAs($owner)
        ->post('/uz/games/cover-image/upload', [
            'image' => UploadedFile::fake()->image('replacement-cover.png', 640, 640),
            mediaClaimField($style, 'replace_media') => mediaClaimValue($style, $cover),
        ])
        ->assertOk();

    expect(MediaAsset::query()->find($question->getKey()))->toBeNull()
        ->and(MediaAsset::query()->find($cover->getKey()))->toBeNull();

    Storage::disk('local')->assertMissing((string) $question->path);
    Storage::disk('local')->assertMissing((string) $cover->path);
})->with('mediaClaimIdentifierStyles');

// ── temporary media deletion endpoint ────────────────────────────────────────

it('does not delete a foreign temporary asset through the temp-media endpoint', function (string $style): void {
    $victim = User::factory()->create();
    $attacker = User::factory()->create();

    $victimAsset = mediaClaimUploadTempQuestionImage($this, $victim);

    $this->actingAs($attacker)
        ->delete('/uz/games/temp-media/'.mediaClaimValue($style, $victimAsset))
        ->assertNotFound();

    mediaClaimAssertUntouched($victimAsset);
})->with('mediaClaimIdentifierStyles');

it('deletes an owned temporary asset through the temp-media endpoint', function (string $style): void {
    $owner = User::factory()->create();

    $asset = mediaClaimUploadTempQuestionImage($this, $owner);

    $this->actingAs($owner)
        ->delete('/uz/games/temp-media/'.mediaClaimValue($style, $asset))
        ->assertOk();

    expect(MediaAsset::query()->find($asset->getKey()))->toBeNull();
    Storage::disk('local')->assertMissing((string) $asset->path);
})->with('mediaClaimIdentifierStyles');

// ── online quiz question images ──────────────────────────────────────────────

it('does not attach a foreign image to an online quiz question', function (string $style): void {
    $victim = User::factory()->create();
    $attacker = User::factory()->create();

    $victimTemp = mediaClaimUploadTempQuestionImage($this, $victim);
    $victimExisting = mediaClaimStoredAsset($victim, MEDIA_CLAIM_ONLINE_QUIZ_IMAGE_KIND);
    $subject = mediaClaimOnlineQuizSubject($attacker);

    $this->actingAs($attacker)
        ->post('/uz/games/online-quiz/subjects/'.$subject->getKey().'/questions', mediaClaimOnlineQuizQuestionPayload([
            'question_text' => 'Foreign temp image',
            mediaClaimField($style, 'temp_image') => mediaClaimValue($style, $victimTemp),
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->actingAs($attacker)
        ->post('/uz/games/online-quiz/subjects/'.$subject->getKey().'/questions', mediaClaimOnlineQuizQuestionPayload([
            'question_text' => 'Foreign existing image',
            mediaClaimField($style, 'existing_media') => mediaClaimValue($style, $victimExisting),
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $questions = OnlineQuizQuestion::query()
        ->where('subject_id', $subject->getKey())
        ->get();

    expect($questions)->toHaveCount(2)
        ->and($questions->pluck('image_media_id')->filter()->all())->toBe([]);

    mediaClaimAssertUntouched($victimTemp);
    mediaClaimAssertUntouched($victimExisting);
})->with('mediaClaimIdentifierStyles');

it('attaches an owned image to an online quiz question', function (string $style): void {
    $owner = User::factory()->create();

    $temp = mediaClaimUploadTempQuestionImage($this, $owner);
    $existing = mediaClaimStoredAsset($owner, MEDIA_CLAIM_ONLINE_QUIZ_IMAGE_KIND);
    $subject = mediaClaimOnlineQuizSubject($owner);

    $this->actingAs($owner)
        ->post('/uz/games/online-quiz/subjects/'.$subject->getKey().'/questions', mediaClaimOnlineQuizQuestionPayload([
            'question_text' => 'Owned temp image',
            mediaClaimField($style, 'temp_image') => mediaClaimValue($style, $temp),
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->actingAs($owner)
        ->post('/uz/games/online-quiz/subjects/'.$subject->getKey().'/questions', mediaClaimOnlineQuizQuestionPayload([
            'question_text' => 'Owned existing image',
            mediaClaimField($style, 'existing_media') => mediaClaimValue($style, $existing),
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $questions = OnlineQuizQuestion::query()
        ->where('subject_id', $subject->getKey())
        ->get()
        ->keyBy('question_text');

    expect((int) $questions['Owned temp image']->image_media_id)->toBe((int) $temp->getKey())
        ->and((int) $questions['Owned existing image']->image_media_id)->toBe((int) $existing->getKey())
        ->and((string) $temp->fresh()->kind)->toBe(MEDIA_CLAIM_ONLINE_QUIZ_IMAGE_KIND);
})->with('mediaClaimIdentifierStyles');
