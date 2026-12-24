<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use App\Support\MediaAssetUrl;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['edugames.media.cdn.base_url' => 'https://cdn.edugames.uz']);
    $this->owner = User::factory()->create();
});

function variantAsset(User $owner, string $kind = GameContentService::QUESTION_IMAGE_KIND): MediaAsset
{
    $uuid = (string) Str::uuid();

    return MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => $uuid,
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'photo.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 1000,
        'kind' => $kind,
        'metadata' => ['width' => 1600, 'height' => 1200, 'cdn' => [
            'uuid' => $uuid,
            'width' => 1600,
            'height' => 1200,
            'status' => 'ready',
            'scan_status' => 'clean',
            'preview_url' => "https://cdn.edugames.uz/f/{$uuid}.webp",
            'variants' => [
                'thumb' => "https://cdn.edugames.uz/f/{$uuid}_thumb.webp",
                'small' => "https://cdn.edugames.uz/f/{$uuid}_small.webp",
                'medium' => "https://cdn.edugames.uz/f/{$uuid}_medium.webp",
            ],
        ]],
    ]);
}

function variantSet(User $owner, string $gameKey, array $config = []): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Variant Set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => $gameKey, ...$config],
    ]);
}

function variantItem(ContentSet $set, string $type, ?MediaAsset $media, array $payload = [], string $prompt = 'Savol'): ContentItem
{
    return ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'media_id' => $media?->getKey(),
        'type' => $type,
        'prompt' => $prompt,
        'language' => 'uz',
        'answer_payload' => $payload,
        'sort_order' => 1,
    ]);
}

function variantUrls(MediaAsset $asset): array
{
    return [
        'full' => (string) data_get($asset->metadata, 'cdn.preview_url'),
        'thumb' => (string) data_get($asset->metadata, 'cdn.variants.thumb'),
        'small' => (string) data_get($asset->metadata, 'cdn.variants.small'),
    ];
}

it('lists question images on the set page from the thumb variant and previews the full image', function (): void {
    $asset = variantAsset($this->owner);
    $set = variantSet($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $item = variantItem($set, GameContentService::ITEM_TEST, $asset);
    ContentItemOption::query()->create(['item_id' => $item->getKey(), 'text' => 'A', 'is_correct' => true, 'sort_order' => 1]);
    $urls = variantUrls($asset);

    $this->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('src="'.$urls['thumb'].'"', false)
        ->assertSee(str_replace('/', '\\/', $urls['full']), false)
        ->assertDontSee('src="'.$urls['full'].'"', false);
});

it('lists grouping element images from the thumb variant', function (): void {
    $asset = variantAsset($this->owner);
    $set = variantSet($this->owner, GameContentService::GAME_GROUPING);
    variantItem($set, GameContentService::ITEM_GROUPING_GROUP, null, ['key' => 'alpha', 'color' => 'emerald'], 'Guruh');
    variantItem($set, GameContentService::ITEM_GROUPING_ELEMENT, $asset, ['group_key' => 'alpha', 'content_type' => 'image']);
    $urls = variantUrls($asset);

    $this->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('src="'.$urls['thumb'].'"', false)
        ->assertDontSee('src="'.$urls['full'].'"', false);
});

it('lists match-pair images from the thumb variant', function (): void {
    $left = variantAsset($this->owner);
    $right = variantAsset($this->owner);
    $set = variantSet($this->owner, GameContentService::GAME_MATCH_PAIRS);
    $item = variantItem($set, GameContentService::ITEM_MATCH_PAIR, $left, ['left' => ['type' => 'image'], 'right' => ['type' => 'image']]);
    ContentItemOption::query()->create(['item_id' => $item->getKey(), 'media_id' => $right->getKey(), 'text' => '', 'is_correct' => true, 'sort_order' => 1]);

    $html = $this->get('/uz/games/'.$set->uuid)->assertOk()->getContent();

    foreach ([$left, $right] as $asset) {
        $urls = variantUrls($asset);
        expect($html)->toContain('src="'.$urls['thumb'].'"')
            ->not->toContain('src="'.$urls['full'].'"');
    }
});

it('shows jeopardy board images from the small variant and previews the full image', function (): void {
    $asset = variantAsset($this->owner);
    $set = variantSet($this->owner, GameContentService::GAME_JEOPARDY);
    variantItem($set, GameContentService::ITEM_JEOPARDY, $asset, [
        'category' => 'Xarita', 'points' => 100, 'answer' => 'Toshkent', 'content_type' => 'image',
    ], '');
    $urls = variantUrls($asset);

    $this->actingAs($this->owner)->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('src="'.$urls['small'].'"', false)
        ->assertSee(str_replace('/', '\\/', $urls['full']), false)
        ->assertDontSee('src="'.$urls['full'].'"', false);
});

it('falls back to the full image when an asset has no cdn variant', function (): void {
    $asset = MediaAsset::query()->create([
        'user_id' => $this->owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'content/questions/local.webp',
        'original_name' => 'local.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
    ]);

    expect(MediaAssetUrl::imageVariant($asset, 'thumb', 'uz'))->toBe(MediaAssetUrl::image($asset, 'uz'))
        ->and(MediaAssetUrl::imageVariant($asset, 'thumb', 'uz'))->not->toBeNull();
});

it('serves a hub card cover from the medium variant and keeps the full cover elsewhere', function (): void {
    $cover = variantAsset($this->owner, GameContentService::COVER_IMAGE_KIND);
    $set = variantSet($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['cover_media_id' => $cover->getKey()])->save();
    $full = (string) data_get($cover->metadata, 'cdn.preview_url');

    expect($set->fresh()->game_card_image_url)->toEndWith('?size=card');

    $this->get('/uz/games/'.$set->uuid.'/cover-image?size=card')->assertRedirect((string) data_get($cover->metadata, 'cdn.variants.medium'));
    $this->get('/uz/games/'.$set->uuid.'/cover-image')->assertRedirect($full);
    $this->get('/uz/games/'.$set->uuid.'/cover-image?size=other')->assertRedirect($full);
});

it('falls back to the full cover when the card variant is missing', function (): void {
    $cover = variantAsset($this->owner, GameContentService::COVER_IMAGE_KIND);
    $metadata = $cover->metadata;
    unset($metadata['cdn']['variants']['medium']);
    $cover->forceFill(['metadata' => $metadata])->save();
    $set = variantSet($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['cover_media_id' => $cover->getKey()])->save();

    $this->get('/uz/games/'.$set->uuid.'/cover-image?size=card')->assertRedirect((string) data_get($cover->metadata, 'cdn.preview_url'));
});

it('renders an online quiz subject card from the medium cover variant', function (): void {
    $cover = variantAsset($this->owner, 'online-quiz-subject-cover');
    OnlineQuizSubject::query()->create([
        'user_id' => $this->owner->getKey(),
        'name' => 'Variant subject',
        'slug' => 'variant-subject',
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'is_active' => true,
    ])->forceFill(['cover_media_id' => $cover->getKey()])->save();

    $this->actingAs($this->owner)->get('/uz/games/online-quiz/subjects')
        ->assertOk()
        ->assertSee('src="'.data_get($cover->metadata, 'cdn.variants.medium').'"', false)
        ->assertDontSee('src="'.data_get($cover->metadata, 'cdn.preview_url').'"', false);
});

it('builds a width-described srcset from the cdn variants', function (): void {
    $asset = variantAsset($this->owner);
    $uuid = $asset->uuid;

    expect(MediaAssetUrl::srcset($asset))->toBe(
        "https://cdn.edugames.uz/f/{$uuid}_thumb.webp 256w, "
        ."https://cdn.edugames.uz/f/{$uuid}_small.webp 640w, "
        ."https://cdn.edugames.uz/f/{$uuid}_medium.webp 1280w, "
        ."https://cdn.edugames.uz/f/{$uuid}.webp 1600w"
    );
});

it('describes a portrait image by its scaled width and skips variants not smaller than the image', function (): void {
    $asset = variantAsset($this->owner);
    $metadata = $asset->metadata;
    $metadata['width'] = $metadata['cdn']['width'] = 450;
    $metadata['height'] = $metadata['cdn']['height'] = 900;
    $asset->forceFill(['metadata' => $metadata])->save();
    $uuid = $asset->uuid;

    expect(MediaAssetUrl::srcset($asset))->toBe(
        "https://cdn.edugames.uz/f/{$uuid}_thumb.webp 128w, "
        ."https://cdn.edugames.uz/f/{$uuid}_small.webp 320w, "
        ."https://cdn.edugames.uz/f/{$uuid}.webp 450w"
    );
});

it('gives no srcset without known dimensions or a servable cdn asset', function (): void {
    $asset = variantAsset($this->owner);
    $metadata = $asset->metadata;
    unset($metadata['width'], $metadata['height'], $metadata['cdn']['width'], $metadata['cdn']['height']);
    $asset->forceFill(['metadata' => $metadata])->save();

    expect(MediaAssetUrl::srcset($asset))->toBeNull();

    $blocked = variantAsset($this->owner);
    $metadata = $blocked->metadata;
    $metadata['cdn']['scan_status'] = 'infected';
    $blocked->forceFill(['metadata' => $metadata])->save();

    expect(MediaAssetUrl::srcset($blocked))->toBeNull();
});

it('sends grouping players a srcset for element cards and the medium group background', function (): void {
    $background = variantAsset($this->owner);
    $element = variantAsset($this->owner);
    $set = variantSet($this->owner, GameContentService::GAME_GROUPING);
    variantItem($set, GameContentService::ITEM_GROUPING_GROUP, $background, ['key' => 'alpha', 'color' => 'emerald'], 'Guruh');
    variantItem($set, GameContentService::ITEM_GROUPING_ELEMENT, $element, ['group_key' => 'alpha', 'content_type' => 'image']);

    $data = app(GameContentService::class)->groupingData($set, 'uz');

    expect($data['groups'][0]['background_url'])->toBe(data_get($background->metadata, 'cdn.variants.medium'))
        ->and($data['groups'][0]['background_srcset'])->toBe(MediaAssetUrl::srcset($background))
        ->and($data['elements'][0]['image_url'])->toBe(data_get($element->metadata, 'cdn.preview_url'))
        ->and($data['elements'][0]['image_srcset'])->toBe(MediaAssetUrl::srcset($element))
        ->and($data['elements'][0]['image_srcset'])->toContain('_thumb.webp 256w');

    $this->get('/uz/games/grouping/'.$set->uuid)
        ->assertOk()
        ->assertSee(str_replace('/', '\\/', data_get($element->metadata, 'cdn.variants.thumb')).' 256w', false);
});

it('carries an empty background srcset on a projected grouping board', function (): void {
    $this->seed(EducationSeeder::class);
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_MATCH_PAIRS);

    $payload = app(GameProjectionService::class)->payloadFor($set, GameContentService::GAME_GROUPING, 'uz');

    expect($payload['groups'])->not->toBeEmpty()
        ->and(array_column($payload['groups'], 'background_srcset'))->toBe(array_fill(0, count($payload['groups']), ''));
});

it('sends true-false players a srcset for an image question', function (): void {
    $asset = variantAsset($this->owner);
    $set = variantSet($this->owner, GameContentService::GAME_TRUE_FALSE);
    variantItem($set, GameContentService::ITEM_TRUE_FALSE, $asset, ['kind' => 'boolean', 'correct' => true, 'content_type' => 'image'], '');

    $this->get('/uz/games/true-false/'.$set->uuid)
        ->assertOk()
        ->assertSee('"content_srcset":"'.MediaAssetUrl::srcset($asset).'"', false);
});

it('leaves out a variant url that would break the srcset list', function (): void {
    $asset = variantAsset($this->owner);
    $metadata = $asset->metadata;
    $metadata['cdn']['variants']['small'] = 'https://cdn.edugames.uz/f/'.$asset->uuid.'_small.webp?v=1,2';
    $asset->forceFill(['metadata' => $metadata])->save();

    expect(MediaAssetUrl::srcset($asset))->not->toContain('?v=1,2')
        ->and(MediaAssetUrl::srcset($asset))->toContain('_thumb.webp 256w');
});

it('gives no srcset when only one dimension is known', function (): void {
    $asset = variantAsset($this->owner);
    $metadata = $asset->metadata;
    unset($metadata['width'], $metadata['cdn']['width']);
    $asset->forceFill(['metadata' => $metadata])->save();

    expect(MediaAssetUrl::srcset($asset))->toBeNull();
});

it('gives no srcset when the full image url is not a safe cdn url', function (string $preview): void {
    $asset = variantAsset($this->owner);
    $metadata = $asset->metadata;
    $metadata['cdn']['preview_url'] = $preview;
    $asset->forceFill(['metadata' => $metadata])->save();

    expect(MediaAssetUrl::srcset($asset))->toBeNull();
})->with([
    'foreign host' => ['https://evil.example/f/x.webp'],
    'comma in url' => ['https://cdn.edugames.uz/f/x.webp?v=1,2'],
]);

it('gives no srcset for an animated gif, whose thumb is a still poster', function (array $override): void {
    $asset = variantAsset($this->owner);
    $metadata = $asset->metadata;

    if (isset($override['preview_url'])) {
        $metadata['cdn']['preview_url'] = 'https://cdn.edugames.uz/f/'.$asset->uuid.'.gif';
    }

    $asset->forceFill(['metadata' => $metadata, 'mime_type' => $override['mime_type'] ?? 'image/webp'])->save();

    expect(MediaAssetUrl::srcset($asset))->toBeNull();
})->with([
    'gif mime type' => [['mime_type' => 'image/gif']],
    'gif delivery url' => [['preview_url' => true]],
]);

it('takes the dimensions the cdn serves before the uploaded ones', function (): void {
    $asset = variantAsset($this->owner);
    $metadata = $asset->metadata;
    $metadata['width'] = 800;
    $metadata['height'] = 600;
    $asset->forceFill(['metadata' => $metadata])->save();

    expect(MediaAssetUrl::dimensions($asset))->toBe([1600, 1200])
        ->and(MediaAssetUrl::srcset($asset))->toEndWith('.webp 1600w');
});

it('skips a variant whose edge equals the image long edge', function (): void {
    $asset = variantAsset($this->owner);
    $metadata = $asset->metadata;
    $metadata['width'] = $metadata['cdn']['width'] = 640;
    $metadata['height'] = $metadata['cdn']['height'] = 480;
    $asset->forceFill(['metadata' => $metadata])->save();

    expect(MediaAssetUrl::srcset($asset))->toBe(
        "https://cdn.edugames.uz/f/{$asset->uuid}_thumb.webp 256w, https://cdn.edugames.uz/f/{$asset->uuid}.webp 640w"
    );
});

it('sends true-false players the image dimensions the sizes are derived from', function (): void {
    $asset = variantAsset($this->owner);
    $set = variantSet($this->owner, GameContentService::GAME_TRUE_FALSE);
    variantItem($set, GameContentService::ITEM_TRUE_FALSE, $asset, ['kind' => 'boolean', 'correct' => true, 'content_type' => 'image'], '');

    $question = app(GameContentService::class)->trueFalseQuestions($set, 'uz')[0];

    expect($question['content_width'])->toBe(1600)
        ->and($question['content_height'])->toBe(1200);
});
