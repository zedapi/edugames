<?php

use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    config(['edugames.games.play_cooldown_seconds' => 60]);
    keepBrowserSession($this);
    $this->plays = [];
    $this->events = [];

    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('recordGamePlay')->andReturnUsing(function (string $context, string $game): void {
        $this->plays[] = $context.':'.$game;
    });
    $spy->allows('recordUserEvent')->andReturnUsing(function (string $event, ?User $user, string $context): void {
        $this->events[] = $event.':'.($user?->getKey() ?? 'guest').':'.$context;
    });
});

function freePlayRequest(object $test, string $game, string $endpoint): void
{
    $headers = trustedBrowserContextHeaders();
    $token = (string) $test->withHeaders($headers)->get('/uz/games/'.$game)->assertOk()->viewData('playToken');

    $test->withHeaders($headers)
        ->postJson('/uz/api/free-games/'.$game.'/'.$endpoint, ['username' => 'Repeat Player', 'play_token' => $token])
        ->assertOk();
}

it('counts a free game started again within the minute once for a signed-in player', function (array $endpoints): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    foreach ($endpoints as $endpoint) {
        freePlayRequest($this, 'colors', $endpoint);
    }

    expect($this->plays)->toBe(['free_game:colors'])
        ->and($this->events)->toBe(['gameplay_start:'.$user->getKey().':colors']);

    $this->travel(61)->seconds();
    freePlayRequest($this, 'colors', $endpoints[0]);

    expect($this->plays)->toHaveCount(2)
        ->and($this->events)->toHaveCount(2);
})->with([
    'two rounds' => [['rounds', 'rounds']],
    'two recorded opens' => [['analytics', 'analytics']],
    'a round and a recorded open' => [['rounds', 'analytics']],
]);

it('counts a free game started again within the minute once for a guest', function (): void {
    freePlayRequest($this, 'colors', 'rounds');
    freePlayRequest($this, 'colors', 'rounds');

    expect($this->plays)->toBe(['free_game:colors'])
        ->and($this->events)->toBe(['gameplay_start:guest:colors']);
});

it('counts another free game and another player on their own', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();

    $this->actingAs($first);
    freePlayRequest($this, 'colors', 'rounds');
    freePlayRequest($this, 'memory', 'rounds');
    $this->actingAs($second);
    freePlayRequest($this, 'colors', 'rounds');

    expect($this->plays)->toBe(['free_game:colors', 'free_game:memory', 'free_game:colors'])
        ->and($this->events)->toBe([
            'gameplay_start:'.$first->getKey().':colors',
            'gameplay_start:'.$first->getKey().':memory',
            'gameplay_start:'.$second->getKey().':colors',
        ]);
});
