<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\OnlineGameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('lists a set of the host with its number of questions and still refuses to open a short one', function (int $count, bool $opens): void {
    $owner = User::factory()->create();
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Short set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    for ($index = 0; $index < $count; $index++) {
        $item = ContentItem::query()->create([
            'set_id' => $set->getKey(),
            'type' => GameContentService::ITEM_TEST,
            'prompt' => 'Savol '.$index,
            'language' => 'uz',
            'sort_order' => $index,
        ]);

        foreach (['A', 'B'] as $order => $text) {
            ContentItemOption::query()->create([
                'item_id' => $item->getKey(),
                'text' => $text,
                'is_correct' => $order === 0,
                'sort_order' => $order,
            ]);
        }
    }

    $service = app(OnlineGameService::class);
    $listed = $service->catalogForUser($owner);
    $bundle = $service->questionBundleForUser($owner, (int) $set->getKey());

    expect(array_column($listed, 'questionCount', 'id'))->toBe([(int) $set->getKey() => $count])
        ->and($bundle['ok'])->toBe($opens)
        ->and($bundle['error_code'] ?? null)->toBe($opens ? null : 'set_too_small');
})->with([
    'no question' => [0, false],
    'one question' => [1, false],
    'two questions' => [2, true],
]);
