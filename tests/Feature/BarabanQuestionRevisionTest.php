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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config(['edugames.media.cdn.public_url' => 'https://cdn.example.test', 'edugames.media.cdn.base_url' => 'https://cdn.example.test']);
});

function revisionPicture(User $owner, string $signature = 'one'): MediaAsset
{
    $uuid = (string) Str::uuid();

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'picture.png',
        'mime_type' => 'image/png',
        'size_bytes' => 256,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'preview_url' => 'https://cdn.example.test/s/'.$uuid.'?sig='.$signature,
        ]],
    ]);
}

function revisionQuestion(ContentSet $set, ContentItem $item): array
{
    $set->unsetRelation('items');
    $games = app(GameContentService::class);
    $bundle = data_get($set->config, 'game_key') === GameContentService::GAME_BARABAN
        ? $games->barabanQuestionBundle($set)
        : app(GameProjectionService::class)->payloadFor($set, GameContentService::GAME_BARABAN, 'uz');

    return collect($bundle['questions'])->firstWhere('prompt', trim((string) $item->prompt));
}

it('keeps a native question revision while addresses and order rotate and changes it with the picture or the grading', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_BARABAN);
    $item = $set->items()->orderBy('sort_order')->firstOrFail();
    $picture = revisionPicture($owner);
    $option = $item->options()->where('is_correct', false)->firstOrFail();
    $item->update(['media_id' => $picture->getKey()]);
    $option->update(['media_id' => revisionPicture($owner)->getKey()]);

    $first = revisionQuestion($set, $item);

    expect($first['revision'])->toMatch('/^[a-f0-9]{64}$/')
        ->and(collect($first['options'])->pluck('media')->filter()->values()->all())->toHaveCount(1);

    $metadata = $picture->metadata;
    $metadata['cdn']['preview_url'] = 'https://cdn.example.test/s/'.$picture->uuid.'?sig=two';
    $picture->update(['metadata' => $metadata]);
    $item->options()->get()->each(fn ($row) => $row->update(['sort_order' => 100 - $row->sort_order]));
    $rotated = revisionQuestion($set, $item);

    expect($rotated['imageUrl'])->not->toBe($first['imageUrl'])
        ->and($rotated['revision'])->toBe($first['revision']);

    $item->update(['media_id' => revisionPicture($owner)->getKey()]);
    $repictured = revisionQuestion($set, $item);

    expect($repictured['revision'])->not->toBe($first['revision']);

    $option->update(['media_id' => revisionPicture($owner)->getKey()]);
    $reoptioned = revisionQuestion($set, $item);

    expect($reoptioned['revision'])->not->toBe($repictured['revision']);

    $item->options()->update(['is_correct' => false]);
    $option->update(['is_correct' => true]);

    expect(revisionQuestion($set, $item)['revision'])->not->toBe($reoptioned['revision']);
});

it('covers the picture and the answer of a caption-less projected card', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);
    $item = $set->items()->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->orderBy('sort_order')->firstOrFail();
    $picture = revisionPicture($owner);
    $item->update([
        'prompt' => '',
        'media_id' => $picture->getKey(),
        'answer_payload' => array_merge($item->answer_payload, ['content_type' => 'image', 'caption' => '']),
    ]);

    $first = revisionQuestion($set, $item);

    expect($first['revision'])->toMatch('/^[a-f0-9]{64}$/')
        ->and(revisionQuestion($set, $item)['revision'])->toBe($first['revision']);

    $item->update(['media_id' => revisionPicture($owner)->getKey()]);
    $repictured = revisionQuestion($set, $item);

    expect($repictured['revision'])->not->toBe($first['revision']);

    $otherGroup = $set->items()->where('type', GameContentService::ITEM_GROUPING_GROUP)->get()
        ->map(fn (ContentItem $group): string => (string) data_get($group->answer_payload, 'key'))
        ->first(fn (string $key): bool => $key !== data_get($item->answer_payload, 'group_key'));
    $item->update(['answer_payload' => array_merge($item->answer_payload, ['group_key' => $otherGroup])]);

    expect(revisionQuestion($set, $item)['revision'])->not->toBe($repictured['revision']);
});
