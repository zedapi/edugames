<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    keepBrowserSession($this);
});

dataset('counted play pages', [
    'jeopardy' => [GameContentService::GAME_JEOPARDY, 'jeopardy'],
    'tickets' => [GameContentService::GAME_TICKETS, 'tickets'],
    'true-false' => [GameContentService::GAME_TRUE_FALSE, 'true-false'],
    'match-pairs' => [GameContentService::GAME_MATCH_PAIRS, 'match-pairs'],
    'grouping' => [GameContentService::GAME_GROUPING, 'grouping'],
]);

function publicPlaySetForGuest(string $gameKey): ContentSet
{
    $set = GameSetFactory::create(User::factory()->create(), $gameKey, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);

    Auth::logout();

    return $set;
}

function playRecordBoot(TestResponse $response): array
{
    preg_match('/<script type="application\/json" data-game-play-record>(.*?)<\/script>/s', (string) $response->getContent(), $matches);

    return (array) json_decode((string) ($matches[1] ?? '[]'), true);
}

function trustedPlayHeaders(): array
{
    return [
        'X-Requested-With' => 'XMLHttpRequest',
        'User-Agent' => 'Mozilla/5.0 Feature Test',
        'Origin' => 'http://localhost',
        'Sec-Fetch-Site' => 'same-origin',
    ];
}

it('does not count a play for a bare GET of a public set', function (string $gameKey, string $path): void {
    $set = publicPlaySetForGuest($gameKey);
    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturnTrue();

    $this->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk();
    $this->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk();

    $spy->shouldNotHaveReceived('tryRecordGamePlay');
})->with('counted play pages');

it('counts one play per page load through the trusted browser POST', function (string $gameKey, string $path): void {
    $set = publicPlaySetForGuest($gameKey);
    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturnTrue();

    $boot = playRecordBoot($this->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk());

    expect($boot['url'] ?? null)->toBe(route('api.games.plays.store', ['contentSet' => $set->uuid]))
        ->and($boot['game'] ?? null)->toBe($gameKey)
        ->and((string) ($boot['token'] ?? ''))->toMatch('/^[a-f0-9]{40}$/');

    $body = ['game' => $boot['game'], 'play_token' => $boot['token']];

    $this->withHeaders(trustedPlayHeaders())->postJson($boot['url'], $body)->assertOk();
    $this->withHeaders(trustedPlayHeaders())->postJson($boot['url'], $body)->assertForbidden();

    $spy->shouldHaveReceived('tryRecordGamePlay')
        ->once()
        ->with(DailyAnalyticsService::CONTEXT_CONTENT_SET, $gameKey, (string) $set->getKey(), (int) $set->getKey());
})->with('counted play pages');

it('refuses a play POST that lacks the trusted browser context or a page-issued token', function (string $gameKey, string $path): void {
    $set = publicPlaySetForGuest($gameKey);
    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturnTrue();

    $boot = playRecordBoot($this->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk());
    $url = route('api.games.plays.store', ['contentSet' => $set->uuid]);

    $this->postJson($url, ['game' => $gameKey, 'play_token' => (string) ($boot['token'] ?? '')])->assertForbidden();
    $this->withHeaders(trustedPlayHeaders())->postJson($url, ['game' => $gameKey, 'play_token' => str_repeat('a', 40)])->assertForbidden();

    $spy->shouldNotHaveReceived('tryRecordGamePlay');
})->with('counted play pages');
