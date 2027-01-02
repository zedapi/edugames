<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

dataset('question image games', [
    GameContentService::GAME_TUG_OF_WAR,
    GameContentService::GAME_BARABAN,
    GameContentService::GAME_MATCH_PAIRS,
    GameContentService::GAME_GROUPING,
    GameContentService::GAME_JEOPARDY,
    GameContentService::GAME_TICKETS,
    GameContentService::GAME_TRUE_FALSE,
    GameContentService::GAME_ODD_ONE_OUT,
]);

function questionImageAsset(User $owner): MediaAsset
{
    $uuid = (string) Str::uuid();
    $path = 'content/questions/'.$uuid.'.webp';
    Storage::disk('local')->put($path, 'question-image-bytes');

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => $path,
        'original_name' => 'kasb.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 20,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
    ]);
}

/**
 * @return array{0: ContentSet, 1: MediaAsset}
 */
function setWithQuestionImage(User $owner, string $gameKey): array
{
    $set = GameSetFactory::create($owner, $gameKey);
    $asset = questionImageAsset($owner);

    $itemType = match ($gameKey) {
        GameContentService::GAME_MATCH_PAIRS => GameContentService::ITEM_MATCH_PAIR,
        GameContentService::GAME_GROUPING => GameContentService::ITEM_GROUPING_ELEMENT,
        GameContentService::GAME_JEOPARDY => GameContentService::ITEM_JEOPARDY,
        GameContentService::GAME_TICKETS => GameContentService::ITEM_TICKETS,
        GameContentService::GAME_TRUE_FALSE => GameContentService::ITEM_TRUE_FALSE,
        default => null,
    };

    /** @var ContentItem $item */
    $item = $set->items()
        ->when($itemType !== null, fn ($query) => $query->where('type', $itemType))
        ->orderBy('sort_order')
        ->firstOrFail();

    $payload = is_array($item->answer_payload) ? $item->answer_payload : [];

    match ($gameKey) {
        GameContentService::GAME_MATCH_PAIRS => data_set($payload, 'left.type', 'image'),
        GameContentService::GAME_GROUPING,
        GameContentService::GAME_JEOPARDY => $payload = array_replace($payload, [
            'content_type' => 'image',
            'caption' => 'Rasmda qaysi kasb egasi berilgan?',
        ]),
        GameContentService::GAME_TRUE_FALSE => $payload['content_type'] = 'image',
        default => null,
    };

    $item->forceFill(['media_id' => $asset->getKey(), 'answer_payload' => $payload])->save();

    return [$set->fresh(), $asset];
}

function playPayloadResponse(string $gameKey, ContentSet $set): TestResponse
{
    $uuid = $set->uuid;

    $path = match ($gameKey) {
        GameContentService::GAME_TUG_OF_WAR => "/uz/games/tug-of-war/{$uuid}/questions",
        GameContentService::GAME_BARABAN => "/uz/games/baraban/{$uuid}/questions",
        GameContentService::GAME_MATCH_PAIRS => "/uz/games/match-pairs/{$uuid}",
        GameContentService::GAME_GROUPING => "/uz/games/grouping/{$uuid}",
        GameContentService::GAME_JEOPARDY => "/uz/games/jeopardy/{$uuid}/board",
        GameContentService::GAME_TICKETS => "/uz/games/tickets/{$uuid}",
        GameContentService::GAME_TRUE_FALSE => "/uz/games/true-false/{$uuid}",
        GameContentService::GAME_ODD_ONE_OUT => "/uz/games/odd-one-out/{$uuid}",
    };

    return test()->get($path);
}

it('ships the question image in the native play payload', function (string $gameKey): void {
    $owner = User::factory()->create();
    [$set, $asset] = setWithQuestionImage($owner, $gameKey);

    $response = playPayloadResponse($gameKey, $set);

    $response->assertOk();
    expect($response->getContent())->toContain($asset->uuid);
})->with('question image games');

it('never plays a set with a question image as another game without that image', function (string $source): void {
    $owner = User::factory()->create();
    [$set, $asset] = setWithQuestionImage($owner, $source);
    $projection = app(GameProjectionService::class);

    foreach (array_keys((array) config('games.supported_games')) as $target) {
        if ($target === $source) {
            continue;
        }

        $this->actingAs($owner);
        $response = playPayloadResponse($target, $set);

        if (! $projection->canPlayAs($set, $target, $owner)) {
            $response->assertNotFound();

            continue;
        }

        $response->assertOk();
        $this->assertStringContainsString(
            $asset->uuid,
            (string) $response->getContent(),
            "{$source} played as {$target} dropped the question image",
        );
    }
})->with('question image games');

it('shows a ticket question image when the set is played as tug-of-war', function (): void {
    $owner = User::factory()->create();
    [$set, $asset] = setWithQuestionImage($owner, GameContentService::GAME_TICKETS);

    $questions = $this->actingAs($owner)
        ->getJson("/uz/games/tug-of-war/{$set->uuid}/questions")
        ->assertOk()
        ->json();

    $withImage = array_values(array_filter($questions, fn (array $q): bool => isset($q['imageUrl'])));

    expect($withImage)->toHaveCount(1)
        ->and($withImage[0]['question'])->toBe('QA-QUESTION-01')
        ->and($withImage[0]['imageUrl'])->toContain($asset->uuid);
});

it('plays a tickets set that carries a question image as match pairs and jeopardy with the image', function (string $target): void {
    $owner = User::factory()->create();
    [$set, $asset] = setWithQuestionImage($owner, GameContentService::GAME_TICKETS);

    expect(app(GameProjectionService::class)->eligibility($set, $target, $owner)->allowed)->toBeTrue();

    $this->actingAs($owner);
    $response = playPayloadResponse($target, $set);

    $response->assertOk();
    $this->assertStringContainsString($asset->uuid, (string) $response->getContent());
})->with([
    GameContentService::GAME_MATCH_PAIRS,
    GameContentService::GAME_JEOPARDY,
]);

function oddOneOutImageQuestions(User $owner, int $imageItems = 2): array
{
    $questions = GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT)['questions'];

    for ($slot = 0; $slot < $imageItems; $slot++) {
        $questions[0]['options'][$slot] = ['text' => '', 'temp_image_uuid' => questionImageAsset($owner)->uuid];
    }

    return $questions;
}

function oddOneOutImageSet(User $owner, ?array $questions = null): ContentSet
{
    return GameSetFactory::create($owner, GameContentService::GAME_ODD_ONE_OUT, [
        'questions' => $questions ?? oddOneOutImageQuestions($owner),
    ]);
}

it('saves label-less image items of an odd one out question and keeps the question playable', function (): void {
    $owner = User::factory()->create();
    $set = oddOneOutImageSet($owner);

    $item = $set->items->sortBy('sort_order')->first();
    $options = $item->options()->orderBy('sort_order')->get();

    expect($options)->toHaveCount(4)
        ->and($options->whereNotNull('media_id'))->toHaveCount(2)
        ->and($options->pluck('media_id')->take(2)->filter()->count())->toBe(2)
        ->and($options->where('is_correct', true))->toHaveCount(1);

    $ids = collect(app(GameContentService::class)->oddOneOutQuestions($set->fresh(), 'uz'))->pluck('id');

    expect($ids)->toContain($item->getKey());
});

it('ships imageUrl for exactly the option items that hold an image', function (): void {
    $owner = User::factory()->create();
    $set = oddOneOutImageSet($owner);
    $itemId = $set->items->sortBy('sort_order')->first()->getKey();

    $question = collect(app(GameContentService::class)->oddOneOutQuestions($set->fresh(), 'uz'))
        ->firstWhere('id', $itemId);

    $withImage = array_filter($question['options'], fn (array $option): bool => isset($option['imageUrl']));
    $withoutImage = array_filter($question['options'], fn (array $option): bool => ! isset($option['imageUrl']));

    expect($withImage)->toHaveCount(2)
        ->and($withoutImage)->toHaveCount(2)
        ->and(collect($withoutImage)->every(fn (array $option): bool => ! array_key_exists('imageUnavailable', $option) && $option['text'] !== ''))->toBeTrue()
        ->and(collect($withImage)->every(fn (array $option): bool => $option['text'] === ''))->toBeTrue();
});

it('queries option media once per round and not once per option', function (): void {
    $owner = User::factory()->create();
    $set = oddOneOutImageSet($owner)->fresh();

    DB::enableQueryLog();
    app(GameContentService::class)->oddOneOutQuestions($set, 'uz');
    $queries = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'media_assets'))->count();
    DB::disableQueryLog();

    expect($queries)->toBeLessThanOrEqual(2);
});

it('refuses an odd one out question with an item that has neither text nor image', function (): void {
    $owner = User::factory()->create();
    $payload = GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT);
    $payload['questions'][0]['options'][2] = ['text' => ''];

    $this->actingAs($owner)->post('/uz/games', $payload)->assertSessionHasErrors('questions.0.options');

    expect(ContentSet::query()->count())->toBe(0);
});

it('refuses an odd one out question whose two items name the same image', function (): void {
    $owner = User::factory()->create();
    $payload = GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT);
    $uuid = questionImageAsset($owner)->uuid;
    $payload['questions'][0]['options'][2] = ['text' => '', 'temp_image_uuid' => $uuid];
    $payload['questions'][0]['options'][3] = ['text' => '', 'temp_image_uuid' => $uuid];

    $this->actingAs($owner)->post('/uz/games', $payload)->assertSessionHasErrors('questions.0.options');

    expect(ContentSet::query()->count())->toBe(0);
});

it('refuses an odd one out question whose correct option names a missing item', function (): void {
    $owner = User::factory()->create();
    $payload = GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT);
    $payload['questions'][0]['correct_option'] = 3;
    $payload['questions'][0]['options'][3] = ['text' => ''];
    $payload['questions'][0]['options'][2]['remove_image'] = '1';

    $response = $this->actingAs($owner)->post('/uz/games', $payload);

    $response->assertSessionHasErrors('questions.0.correct_option');
    expect(ContentSet::query()->count())->toBe(0);
});

it('accepts an odd one out question whose correct option is an image-only item', function (): void {
    $owner = User::factory()->create();
    $questions = oddOneOutImageQuestions($owner, 1);
    $questions[0]['correct_option'] = 0;

    $set = oddOneOutImageSet($owner, $questions);
    $item = $set->items->sortBy('sort_order')->first();
    $correct = $item->options()->where('is_correct', true)->first();

    expect($correct->media_id)->not->toBeNull()
        ->and($correct->text)->toBe('')
        ->and($item->answer_payload['correct_option'])->toBe(0)
        ->and($item->options()->orderBy('sort_order')->first()->is_correct)->toBeTrue();
});

it('frees option media of an odd one out question dropped by an update', function (): void {
    $owner = User::factory()->create();
    $set = oddOneOutImageSet($owner);
    $dropped = $set->items->sortBy('sort_order')->first();
    $mediaIds = $dropped->options()->whereNotNull('media_id')->pluck('media_id')->all();

    expect($mediaIds)->toHaveCount(2);

    $payload = GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT);
    $payload['questions'] = $set->items->sortBy('sort_order')->skip(1)->values()->map(fn (ContentItem $item): array => [
        'id' => $item->getKey(),
        'type' => 'test',
        'prompt' => $item->prompt,
        'correct_option' => 0,
        'options' => $item->options->sortBy('sort_order')->map(fn ($option): array => ['text' => $option->text])->values()->all(),
    ])->all();

    $this->actingAs($owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))->assertRedirect()->assertSessionMissing('error');

    expect(MediaAsset::query()->whereIn('id', $mediaIds)->count())->toBe(0);
});

it('never writes option media for a game other than odd one out', function (): void {
    $owner = User::factory()->create();
    $payload = GameSetFactory::payload(GameContentService::GAME_BARABAN);
    $payload['questions'][0]['options'][0]['temp_image_uuid'] = questionImageAsset($owner)->uuid;

    $set = GameSetFactory::create($owner, GameContentService::GAME_BARABAN, ['questions' => $payload['questions']]);

    expect($set->items->sortBy('sort_order')->first()->options()->whereNotNull('media_id')->count())->toBe(0);
});

it('forgets the viewer authorization cache of an option image dropped by an edit', function (): void {
    $owner = User::factory()->create();
    $set = oddOneOutImageSet($owner);
    $item = $set->items->sortBy('sort_order')->first();
    $mediaId = (int) $item->options()->whereNotNull('media_id')->orderBy('sort_order')->value('media_id');
    $key = MediaAsset::questionImageReferenceCacheKey($mediaId);

    Cache::put($key, [$set->getKey()], 300);

    $payload = GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT);
    $payload['questions'] = $set->items()->with('options.media')->get()->sortBy('sort_order')->values()->map(fn (ContentItem $row): array => [
        'id' => $row->getKey(),
        'type' => 'test',
        'prompt' => $row->prompt,
        'correct_option' => 2,
        'options' => $row->options->sortBy('sort_order')->map(fn ($option): array => $option->media_id === $mediaId
            ? ['text' => 'Matn', 'remove_image' => '1']
            : ['text' => $option->text, 'existing_media_uuid' => $option->media?->uuid ?? ''])->values()->all(),
    ])->all();

    $this->actingAs($owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))->assertRedirect()->assertSessionMissing('error');

    expect(Cache::has($key))->toBeFalse();
});

it('forgets the viewer authorization cache of option images of a question removed by an edit', function (): void {
    $owner = User::factory()->create();
    $set = oddOneOutImageSet($owner);
    $dropped = $set->items->sortBy('sort_order')->first();
    $keys = $dropped->options()->whereNotNull('media_id')->pluck('media_id')
        ->map(fn ($id): string => MediaAsset::questionImageReferenceCacheKey($id))->all();

    foreach ($keys as $key) {
        Cache::put($key, [$set->getKey()], 300);
    }

    $payload = GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT);
    $payload['questions'] = $set->items->sortBy('sort_order')->skip(1)->values()->map(fn (ContentItem $item): array => [
        'id' => $item->getKey(),
        'type' => 'test',
        'prompt' => $item->prompt,
        'correct_option' => 0,
        'options' => $item->options->sortBy('sort_order')->map(fn ($option): array => ['text' => $option->text])->values()->all(),
    ])->all();

    $this->actingAs($owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))->assertRedirect()->assertSessionMissing('error');

    expect($keys)->toHaveCount(2)
        ->and(collect($keys)->contains(fn (string $key): bool => Cache::has($key)))->toBeFalse();
});

it('refuses an option whose identifier resolves to another account asset', function (): void {
    $owner = User::factory()->create();
    $foreign = questionImageAsset(User::factory()->create());
    $payload = GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT);
    $payload['questions'][0]['options'][2] = ['text' => '', 'existing_media_uuid' => $foreign->uuid];

    $this->actingAs($owner)->post('/uz/games', $payload)->assertSessionHasErrors('questions.0.options');

    expect(ContentSet::query()->count())->toBe(0);
});

it('refuses one asset named by two identifier forms on two options', function (): void {
    $owner = User::factory()->create();
    $asset = questionImageAsset($owner);
    $payload = GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT);
    $payload['questions'][0]['options'][2] = ['text' => '', 'temp_image_uuid' => $asset->uuid];
    $payload['questions'][0]['options'][3] = ['text' => '', 'existing_media_id' => $asset->getKey()];

    $this->actingAs($owner)->post('/uz/games', $payload)->assertSessionHasErrors([
        'questions.0.options' => __('games.validation.odd_one_out_distinct_images'),
    ]);

    expect(ContentSet::query()->count())->toBe(0);
});

it('flags an option whose media row cannot be rendered as unavailable', function (): void {
    $owner = User::factory()->create();
    $set = oddOneOutImageSet($owner);
    $item = $set->items->sortBy('sort_order')->first();
    $option = $item->options()->whereNotNull('media_id')->orderBy('sort_order')->first();
    MediaAsset::query()->whereKey($option->media_id)->update(['kind' => 'avatar']);

    $question = collect(app(GameContentService::class)->oddOneOutQuestions($set->fresh(), 'uz'))->firstWhere('id', $item->getKey());
    $presented = collect($question['options'])->firstWhere('id', $option->getKey());

    expect($presented)->not->toHaveKey('imageUrl')
        ->and($presented['imageUnavailable'])->toBeTrue();
});

it('presents the small variant of an option image', function (): void {
    $owner = User::factory()->create();
    $set = oddOneOutImageSet($owner);
    $item = $set->items->sortBy('sort_order')->first();
    $option = $item->options()->whereNotNull('media_id')->orderBy('sort_order')->first();
    $base = rtrim((string) config('edugames.media.cdn.base_url'), '/');
    MediaAsset::query()->whereKey($option->media_id)->update([
        'disk' => 'cdn',
        'metadata' => ['cdn' => [
            'uuid' => (string) Str::uuid(),
            'status' => 'ready',
            'scan_status' => 'clean',
            'preview_url' => $base.'/f/full-preview',
            'variants' => ['small' => $base.'/f/small-variant'],
        ]],
    ]);

    $question = collect(app(GameContentService::class)->oddOneOutQuestions($set->fresh(), 'uz'))->firstWhere('id', $item->getKey());
    $presented = collect($question['options'])->firstWhere('id', $option->getKey());

    expect($presented['imageUrl'])->toBe($base.'/f/small-variant');
});

it('replays option pictures with their preview and name after a refused save', function (): void {
    $owner = User::factory()->create();
    $asset = questionImageAsset($owner);
    $set = oddOneOutImageSet($owner);
    $old = GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT);
    $old['questions'][0]['options'][1] = ['text' => '', 'temp_image_uuid' => $asset->uuid];

    $html = $this->actingAs($owner)
        ->withSession(['errors' => new Illuminate\Support\ViewErrorBag, '_old_input' => $old])
        ->get('/uz/games/'.$set->uuid.'/edit')
        ->assertOk()
        ->getContent();

    $fragment = fn (array $pair): string => Str::between(Illuminate\Support\Js::from($pair)->toHtml(), "JSON.parse('{", "}')");

    expect($html)->toContain($fragment(['imagePreviewUrl' => app(GameContentService::class)->questionImageUrl($asset, $set, 'uz')]))
        ->and($html)->toContain($fragment(['imageName' => 'kasb.webp']));
});
