<?php

use App\Models\ContentSet;
use App\Models\DailyGameStat;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GameContentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    config(['games.hub_per_page' => 24]);
    Redis::shouldReceive('hMget')->andThrow(new RuntimeException('pending counters unavailable'))->byDefault();
    $this->owner = User::factory()->create();
});

function rankedSet(User $owner, string $title, int $plays, string $updatedAt, string $visibility = 'public'): ContentSet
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
        'items_count' => 1,
        'plays_count' => $plays,
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $set->forceFill(['updated_at' => $updatedAt, 'created_at' => $updatedAt])->saveQuietly();

    return $set;
}

/**
 * @return list<string>
 */
function hubTitles(mixed $paginator): array
{
    return collect($paginator->items())->pluck('title')->all();
}

it('ranks the public panel by plays, then the latest edit, then the newest id', function (): void {
    rankedSet($this->owner, 'Five', 5, '2026-10-10 10:00:00');
    rankedSet($this->owner, 'Fifty', 50, '2026-10-01 10:00:00');
    rankedSet($this->owner, 'Zero', 0, '2026-10-13 10:00:00');
    rankedSet($this->owner, 'Five newer', 5, '2026-10-12 10:00:00');
    rankedSet($this->owner, 'Five same time older id', 5, '2026-10-11 10:00:00');
    rankedSet($this->owner, 'Five same time newer id', 5, '2026-10-11 10:00:00');

    $sets = $this->get('/uz/games/tug-of-war?tab=public')->assertOk()->viewData('publicSets');

    expect(hubTitles($sets))->toBe([
        'Fifty',
        'Five newer',
        'Five same time newer id',
        'Five same time older id',
        'Five',
        'Zero',
    ]);
});

it('splits the ranking into pages of the configured size without repeating a set', function (): void {
    foreach (range(1, 30) as $index) {
        rankedSet($this->owner, 'Set '.$index, $index, '2026-10-10 10:00:00');
    }

    $first = $this->get('/uz/games/tug-of-war?tab=public')->assertOk()->viewData('publicSets');
    $second = $this->get('/uz/games/tug-of-war?tab=public&public_page=2')->assertOk()->viewData('publicSets');

    expect($first->count())->toBe(24)
        ->and($second->count())->toBe(6)
        ->and(array_intersect(hubTitles($first), hubTitles($second)))->toBe([])
        ->and(hubTitles($first)[0])->toBe('Set 30')
        ->and(hubTitles($second))->toBe(['Set 6', 'Set 5', 'Set 4', 'Set 3', 'Set 2', 'Set 1']);
});

it('no longer pins a signed-in owner\'s own unplayed set to the top of the public panel', function (): void {
    $other = User::factory()->create();
    rankedSet($other, 'Popular foreign', 40, '2026-10-01 10:00:00');
    rankedSet($this->owner, 'Own unplayed', 0, '2026-10-13 10:00:00');

    $sets = $this->actingAs($this->owner)->get('/uz/games/tug-of-war?tab=public')->assertOk()->viewData('publicSets');

    expect(hubTitles($sets))->toBe(['Popular foreign', 'Own unplayed']);
});

it('keeps the mine panel on the most recently edited set first, whatever its plays', function (): void {
    rankedSet($this->owner, 'Old popular', 90, '2026-10-01 10:00:00', 'private');
    rankedSet($this->owner, 'Just edited', 0, '2026-10-13 10:00:00', 'private');

    $sets = $this->actingAs($this->owner)->get('/uz/games/tug-of-war?tab=me')->assertOk()->viewData('mineSets');

    expect(hubTitles($sets))->toBe(['Just edited', 'Old popular']);
});

it('serves guests and signed-in users the same cached public page', function (): void {
    rankedSet($this->owner, 'Cached set', 3, '2026-10-10 10:00:00');

    $this->get('/uz/games/tug-of-war?tab=public')->assertOk();

    ContentSet::query()->toBase()->insert([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $this->owner->getKey(),
        'title' => 'Inserted behind the cache',
        'type' => GameContentService::SET_TYPE,
        'visibility' => 'public',
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 1,
        'plays_count' => 99,
        'config' => json_encode(['game_key' => GameContentService::GAME_TUG_OF_WAR]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $viewer = User::factory()->create();
    $sets = $this->actingAs($viewer)->get('/uz/games/tug-of-war?tab=public')->assertOk()->viewData('publicSets');

    expect(hubTitles($sets))->toBe(['Cached set']);
});

it('serves the new ranking right after the daily fold moves a set across a page boundary', function (): void {
    config(['games.hub_per_page' => 2]);
    $yesterday = CarbonImmutable::yesterday();

    rankedSet($this->owner, 'Leader', 30, '2026-10-10 10:00:00');
    rankedSet($this->owner, 'Runner-up', 20, '2026-10-10 10:00:00');
    $climber = rankedSet($this->owner, 'Climber', 10, '2026-10-10 10:00:00');

    $before = $this->get('/uz/games/tug-of-war?tab=public')->assertOk()->viewData('publicSets');
    expect(hubTitles($before))->toBe(['Leader', 'Runner-up']);

    $field = implode('|', [DailyAnalyticsService::CONTEXT_CONTENT_SET, GameContentService::GAME_TUG_OF_WAR, '', $climber->getKey()]);
    Redis::shouldReceive('hGetAll')->with('analytics:daily-game:'.$yesterday->format('Ymd'))->andReturn([$field => '25']);
    Redis::shouldReceive('hGetAll')->andReturn([]);
    Redis::shouldReceive('pipeline')->andReturnNull();

    app(DailyAnalyticsService::class)->flush($yesterday);

    expect((int) $climber->fresh()->plays_count)->toBe(35)
        ->and(DailyGameStat::query()->where('content_set_id', $climber->getKey())->exists())->toBeTrue();

    $after = $this->get('/uz/games/tug-of-war?tab=public')->assertOk()->viewData('publicSets');

    expect(hubTitles($after))->toBe(['Climber', 'Leader']);
});

it('links every hub page to its own panel and tab', function (): void {
    config(['games.hub_per_page' => 1]);
    rankedSet($this->owner, 'Public one', 2, '2026-10-10 10:00:00');
    rankedSet($this->owner, 'Public two', 1, '2026-10-10 10:00:00');
    rankedSet($this->owner, 'Mine one', 0, '2026-10-10 10:00:00', 'private');
    rankedSet($this->owner, 'Mine two', 0, '2026-10-11 10:00:00', 'private');

    $response = $this->actingAs($this->owner)->get('/uz/games/tug-of-war')->assertOk();

    expect($response->viewData('publicSets')->url(2))->toContain('tab=public')->toEndWith('#hub-panel-public')
        ->and($response->viewData('mineSets')->url(2))->toContain('tab=me')->toContain('me_page=2')->toEndWith('#hub-panel-me');

    expect($response->getContent())
        ->toContain('id="hub-panel-public" class="scroll-mt-24"')
        ->toContain('id="hub-panel-me" class="scroll-mt-24"');
});

it('gives the shared and grouping hub panels the same sticky-header offset', function (string $path): void {
    expect($this->get($path)->assertOk()->getContent())->toContain('id="hub-panel-public" class="scroll-mt-24"');
})->with([
    'shared hub partial' => ['/uz/games/tickets'],
    'grouping hub' => ['/uz/games/grouping'],
]);
