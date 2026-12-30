<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Cache::flush();
});

/**
 * @return array{element_id: int, group_key: string}
 */
function groupingCheckCard(ContentSet $set): array
{
    $card = $set->items()->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->orderBy('id')->firstOrFail();

    return ['element_id' => (int) $card->getKey(), 'group_key' => (string) $card->answer_payload['group_key']];
}

/**
 * @return array{string, list<Limit>}
 */
function groupingCheckLimits(string $uri, string $method, ?User $user, bool $browser = true): array
{
    $request = Request::create((string) config('app.url').$uri, $method);
    $request->headers->replace($browser ? trustedBrowserApiHeaders() : ['User-Agent' => 'curl/8']);
    $route = Route::getRoutes()->match($request);
    $request->setRouteResolver(fn () => $route)->setUserResolver(fn (): ?User => $user);
    $name = Str::after(collect($route->gatherMiddleware())->first(fn (string $middleware): bool => str_starts_with($middleware, 'throttle:')), ':');

    return [$name, array_values((array) (RateLimiter::limiter($name))($request))];
}

function groupingCheckSpend(string $name, Limit $limit, int $times): void
{
    RateLimiter::clear(md5($name.$limit->key));
    RateLimiter::increment(md5($name.$limit->key), $limit->decaySeconds, $times);
}

it('lets one address and one player check as often as a class with a check for every card', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);
    $card = groupingCheckCard($set);
    $uri = '/uz/games/grouping/'.$set->uuid.'/check';
    [$name, [$address, $player]] = groupingCheckLimits($uri, 'POST', $owner);
    $check = fn (): TestResponse => $this->actingAs($owner)->withHeaders(trustedBrowserApiHeaders())->postJson($uri, $card);

    $check()->assertOk();
    expect([RateLimiter::attempts(md5($name.$address->key)), RateLimiter::attempts(md5($name.$player->key))])->toBe([1, 1]);

    groupingCheckSpend($name, $address, 600);
    $check()->assertOk();
    groupingCheckSpend($name, $address, 1199);
    $check()->assertOk();
    $refused = $check()->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertJsonPath('retry_after', 60);
    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
        ->and($refused->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    groupingCheckSpend($name, $address, 0);
    groupingCheckSpend($name, $player, 239);
    $check()->assertOk();
    $check()->assertStatus(429)->assertHeader('Retry-After');
});

it('keeps the strict limit of a check without a browser and the limits of every other play route', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);
    $uri = '/uz/games/grouping/'.$set->uuid.'/check';
    $sizes = fn (array $limits): array => array_map(fn (Limit $limit): array => [$limit->maxAttempts, $limit->decaySeconds], $limits);

    [$name, $strict] = groupingCheckLimits($uri, 'POST', $owner, false);
    expect($sizes($strict))->toBe([[60, 60]]);

    groupingCheckSpend($name, $strict[0], 59);
    $check = fn (): TestResponse => $this->actingAs($owner)->postJson($uri, groupingCheckCard($set));
    $check()->assertOk();
    $check()->assertStatus(429);

    [, $guest] = groupingCheckLimits($uri, 'POST', null);
    expect($sizes($guest))->toBe([[1200, 60]]);

    $others = collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => in_array('throttle:games.play', $route->gatherMiddleware(), true));
    expect($others)->not->toBeEmpty()
        ->and($others->map->getName())->not->toContain('games.grouping.check')
        ->and(collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => in_array('throttle:games.grouping.check', $route->gatherMiddleware(), true))->map->getName()->values()->all())->toBe(['games.grouping.check']);

    foreach (['/uz/games/true-false/'.$set->uuid.'/check', '/uz/games/baraban/answer'] as $other) {
        [$otherName, $limits] = groupingCheckLimits($other, 'POST', $owner);
        expect($otherName)->toBe('games.play')->and($sizes($limits))->toBe([[600, 60], [120, 60]]);
    }
});

it('counts the checks of another set apart', function (): void {
    $owner = User::factory()->create();
    [$one, $two] = [GameSetFactory::create($owner, GameContentService::GAME_GROUPING), GameSetFactory::create($owner, GameContentService::GAME_GROUPING)];
    $keys = fn (ContentSet $set): array => array_map(fn (Limit $limit): string => (string) $limit->key, groupingCheckLimits('/uz/games/grouping/'.$set->uuid.'/check', 'POST', $owner)[1]);

    expect(array_intersect($keys($one), $keys($two)))->toBeEmpty();
});
