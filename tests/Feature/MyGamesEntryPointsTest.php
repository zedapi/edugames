<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    Redis::shouldReceive('hMget')->andThrow(new RuntimeException('pending counters unavailable'))->byDefault();
    $this->user = User::factory()->create();
    $this->myGamesUrl = route('games.mine', ['locale' => 'uz']);
});

function entryPointSet(User $owner, string $gameKey = GameContentService::GAME_TUG_OF_WAR, string $visibility = 'public'): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Entry point set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 5,
        'config' => ['game_key' => $gameKey],
    ]);
}

it('puts My games in the sidebar and the user dropdown for signed-in users only', function (): void {
    $this->get('/uz/games')->assertOk()->assertDontSee('href="/uz/my-games"', false);

    $html = $this->actingAs($this->user)->get('/uz/games')->assertOk()->getContent();

    expect(preg_match_all('/href="\/uz\/my-games"/', $html))->toBeGreaterThanOrEqual(2);
});

it('links the dashboard games tile to My games', function (): void {
    $html = $this->actingAs($this->user)->get('/uz/dashboard')->assertOk()->getContent();

    expect($html)->toMatch('/<a\s+href="'.preg_quote($this->myGamesUrl, '/').'"/');
});

it('shows the My games strip on the game picker only when the user owns a game', function (): void {
    $strip = trans_choice('games.my_games.owned_count', 1, ['count' => 1], 'uz');

    $this->actingAs($this->user)->get('/uz/games')->assertOk()->assertDontSee($strip);

    entryPointSet($this->user);

    $this->actingAs($this->user)->get('/uz/games')->assertOk()->assertSee($strip);
});

it('links the profile page to My games', function (): void {
    $this->actingAs($this->user)->get('/uz/profile')->assertOk()->assertSee('href="'.$this->myGamesUrl.'"', false);
});

it('opens tug-of-war on the public tab for the owner too, and on their own sets only when asked (O-189)', function (): void {
    entryPointSet($this->user);
    $stranger = User::factory()->create();

    expect($this->actingAs($this->user)->get('/uz/games/tug-of-war')->assertOk()->viewData('currentTab'))->toBe('public')
        ->and($this->actingAs($this->user)->get('/uz/games/tug-of-war?tab=me')->assertOk()->viewData('currentTab'))->toBe('me')
        ->and($this->actingAs($stranger)->get('/uz/games/tug-of-war')->assertOk()->viewData('currentTab'))->toBe('public');
});

it('sends the owner back to My games from a set page and everyone else back to the hub', function (): void {
    $set = entryPointSet($this->user);

    $this->actingAs($this->user)->get('/uz/games/'.$set->uuid)->assertOk()->assertSee('href="'.$this->myGamesUrl.'"', false);

    $this->actingAs(User::factory()->create())->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('href="'.route('games.tug-of-war.hub', ['locale' => 'uz']).'"', false);
});

it('links the dashboard online quiz tile to the My games quiz tab', function (): void {
    $html = $this->actingAs($this->user)->get('/uz/dashboard')->assertOk()->getContent();

    expect($html)->toContain('href="'.route('games.mine', ['locale' => 'uz', 'tab' => 'quiz']).'"');
});

it('sends the owner back to My games from every game\'s set page', function (string $gameKey): void {
    $set = entryPointSet($this->user, $gameKey);

    $this->actingAs($this->user)->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('href="'.$this->myGamesUrl.'"', false)
        ->assertSee(__('games.my_games.back'));
})->with(['tug_of_war', 'jeopardy', 'grouping', 'match_pairs', 'tickets']);

it('sends the create link of the games FAQ to the page where the game type is chosen', function (bool $ownsASet): void {
    if ($ownsASet) {
        entryPointSet($this->user);
    }

    $hub = (string) $this->actingAs($this->user)->get('/uz/games')->assertOk()->getContent();
    $page = (string) $this->actingAs($this->user)->get($this->myGamesUrl)->assertOk()->getContent();

    expect($hub)->toMatch('#<a\s+href="'.preg_quote($this->myGamesUrl, '#').'"[^>]*>\s*'.preg_quote(e(__('games.hub_faq.create_link')), '#').'#');

    foreach (['tug-of-war', 'jeopardy', 'grouping', 'match-pairs', 'tickets', 'baraban', 'true-false', 'odd-one-out'] as $game) {
        expect($page)->toContain('href="'.route('games.create', ['locale' => 'uz', 'game' => $game]).'"');
    }

    expect($page)->toContain('href="'.route('games.online-quiz.subjects.create', ['locale' => 'uz']).'"');
})->with(['with a set' => true, 'without a set' => false]);
