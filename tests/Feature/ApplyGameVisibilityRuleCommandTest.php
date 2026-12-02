<?php

use App\Jobs\RefreshSearchDocumentJob;
use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function visibilityRuleSet(
    User $owner,
    string $title,
    string $visibility,
    int $questionCount,
    string $gameKey = GameContentService::GAME_TUG_OF_WAR,
    string $itemType = GameContentService::ITEM_TEST,
): ContentSet {
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => $gameKey],
    ]);

    for ($index = 0; $index < $questionCount; $index++) {
        ContentItem::query()->create([
            'set_id' => $set->getKey(),
            'type' => $itemType,
            'prompt' => 'Savol '.($index + 1),
            'sort_order' => $index,
        ]);
    }

    return $set;
}

// The command mirrors visibilityForItemCount(): a public set needs at least
// PUBLIC_MIN_ITEMS questions, grouping counts its elements only, and a private
// set is never published — publishing stays the owner's save-time action.
it('demotes under-threshold public sets and never publishes private ones', function (): void {
    $owner = User::factory()->create();

    $demoted = visibilityRuleSet($owner, 'Too small to stay public', GameContentService::VISIBILITY_PUBLIC, 2);
    $boundary = visibilityRuleSet($owner, 'Exactly at the gate', GameContentService::VISIBILITY_PUBLIC, GameContentService::PUBLIC_MIN_ITEMS);
    $private = visibilityRuleSet($owner, 'Big but deliberately private', GameContentService::VISIBILITY_PRIVATE, 15);

    $grouping = visibilityRuleSet($owner, 'Grouping counts elements only', GameContentService::VISIBILITY_PUBLIC, 8, GameContentService::GAME_GROUPING, GameContentService::ITEM_GROUPING_ELEMENT);

    for ($index = 0; $index < 4; $index++) {
        ContentItem::query()->create([
            'set_id' => $grouping->getKey(),
            'type' => GameContentService::ITEM_GROUPING_GROUP,
            'prompt' => 'Guruh '.($index + 1),
            'sort_order' => 100 + $index,
        ]);
    }

    Queue::fake();

    $this->artisan('games:apply-visibility-rule --apply')->assertExitCode(0);

    expect($demoted->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE)
        ->and($boundary->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC)
        ->and($private->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE)
        ->and($grouping->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);
});

it('refreshes the search index for every set the visibility rule changed', function (): void {
    $owner = User::factory()->create();

    // 2 questions (< 10) but public → demoted, so its search document is stale.
    $demoted = visibilityRuleSet($owner, 'Too small to stay public', GameContentService::VISIBILITY_PUBLIC, 2);
    // Already correct → must not be touched and must not queue a refresh.
    $unchanged = visibilityRuleSet($owner, 'Already private', GameContentService::VISIBILITY_PRIVATE, 1);
    $kept = visibilityRuleSet($owner, 'Public and big enough', GameContentService::VISIBILITY_PUBLIC, 11);

    // Faked after the fixtures so only the command's own dispatches are recorded
    // (saving a ContentSet already queues a refresh through the model observer).
    Queue::fake();

    $this->artisan('games:apply-visibility-rule --apply')->assertExitCode(0);

    expect($demoted->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE)
        ->and($unchanged->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE)
        ->and($kept->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC);

    // The bulk DB::table()->update() fires no Eloquent events, so the command must
    // queue the index refresh itself for the changed ids — and only for those.
    Queue::assertPushed(
        RefreshSearchDocumentJob::class,
        fn (RefreshSearchDocumentJob $job): bool => $job->modelClass === ContentSet::class
            && $job->modelId === $demoted->getKey(),
    );

    Queue::assertNotPushed(
        RefreshSearchDocumentJob::class,
        fn (RefreshSearchDocumentJob $job): bool => $job->modelId === $unchanged->getKey(),
    );

    Queue::assertNotPushed(
        RefreshSearchDocumentJob::class,
        fn (RefreshSearchDocumentJob $job): bool => $job->modelId === $kept->getKey(),
    );

    Queue::assertPushed(RefreshSearchDocumentJob::class, 1);
});

it('bumps the hub cache versions for demoted sets', function (): void {
    $owner = User::factory()->create();
    $demoted = visibilityRuleSet($owner, 'Cache must move on', GameContentService::VISIBILITY_PUBLIC, 2);

    $cache = app(\App\Services\Games\GameHubCacheService::class);
    $cache->rememberPublicPage(GameContentService::GAME_TUG_OF_WAR, [], 1, 12, fn (): array => ['stale' => true]);

    Queue::fake();

    $this->artisan('games:apply-visibility-rule --apply')->assertExitCode(0);

    $after = $cache->rememberPublicPage(GameContentService::GAME_TUG_OF_WAR, [], 1, 12, fn (): array => ['fresh' => true]);

    expect($demoted->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE)
        ->and($after)->toBe(['fresh' => true]);
});
