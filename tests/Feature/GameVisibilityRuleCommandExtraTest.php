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

function qaRuleSet(User $owner, string $title, string $visibility, int $questionCount): ContentSet
{
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    for ($index = 0; $index < $questionCount; $index++) {
        ContentItem::query()->create([
            'set_id' => $set->getKey(),
            'type' => GameContentService::ITEM_TEST,
            'prompt' => 'Savol '.($index + 1),
            'sort_order' => $index,
        ]);
    }

    return $set;
}

it('does not persist any visibility change in preview mode', function (): void {
    $owner = User::factory()->create();

    $promote = qaRuleSet($owner, 'Should stay private in preview', GameContentService::VISIBILITY_PRIVATE, 11);
    $demote = qaRuleSet($owner, 'Should stay public in preview', GameContentService::VISIBILITY_PUBLIC, 2);

    $this->artisan('games:apply-visibility-rule')->assertExitCode(0);

    expect($promote->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE)
        ->and($demote->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC);
});

it('is idempotent: a second apply run changes nothing and queues no refresh', function (): void {
    $owner = User::factory()->create();

    // O-36: the command never publishes a private set, so the big private set
    // stays private on every run; only the under-threshold public set moves.
    $private = qaRuleSet($owner, 'Big but private set', GameContentService::VISIBILITY_PRIVATE, 11);
    $demoted = qaRuleSet($owner, 'Demoted set', GameContentService::VISIBILITY_PUBLIC, 2);

    $this->artisan('games:apply-visibility-rule --apply')->assertExitCode(0);

    expect($private->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE)
        ->and($demoted->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);

    Queue::fake();

    $this->artisan('games:apply-visibility-rule --apply')->assertExitCode(0);

    expect($private->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE)
        ->and($demoted->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);

    Queue::assertNotPushed(RefreshSearchDocumentJob::class);
});

it('honours a custom threshold when deciding which public sets to demote', function (): void {
    $owner = User::factory()->create();

    // Five items sits under the default gate (10) but at a custom threshold of
    // 5, so only the default run demotes it; the lowered threshold keeps it.
    $five = qaRuleSet($owner, 'Five item public set', GameContentService::VISIBILITY_PUBLIC, 5);
    $three = qaRuleSet($owner, 'Three item public set', GameContentService::VISIBILITY_PUBLIC, 3);

    $this->artisan('games:apply-visibility-rule --threshold=5 --apply')->assertExitCode(0);
    expect($five->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC)
        ->and($three->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);

    $this->artisan('games:apply-visibility-rule --apply')->assertExitCode(0);
    expect($five->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);
});
