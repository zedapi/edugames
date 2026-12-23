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
    config(['edugames.games.play_cooldown_seconds' => 0]);
});

dataset('play count pages', [
    'jeopardy' => [GameContentService::GAME_JEOPARDY, 'jeopardy'],
    'tickets' => [GameContentService::GAME_TICKETS, 'tickets'],
    'true-false' => [GameContentService::GAME_TRUE_FALSE, 'true-false'],
    'match-pairs' => [GameContentService::GAME_MATCH_PAIRS, 'match-pairs'],
    'grouping' => [GameContentService::GAME_GROUPING, 'grouping'],
]);

function gpcdSet(string $gameKey): ContentSet
{
    $set = GameSetFactory::create(User::factory()->create(), $gameKey, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);

    Auth::logout();

    return $set;
}

function gpcdBoot(TestResponse $response): array
{
    preg_match('/<script type="application\/json" data-game-play-record>(.*?)<\/script>/s', (string) $response->getContent(), $matches);

    return (array) json_decode((string) ($matches[1] ?? '[]'), true);
}

function gpcdHeaders(string $userAgent = 'Mozilla/5.0 Feature Test'): array
{
    return [
        'X-Requested-With' => 'XMLHttpRequest',
        'User-Agent' => $userAgent,
        'Origin' => 'http://localhost',
        'Sec-Fetch-Site' => 'same-origin',
    ];
}

function gpcdPost(object $test, array $boot, string $token): TestResponse
{
    return $test->withHeaders(gpcdHeaders())->postJson((string) $boot['url'], ['game' => $boot['game'], 'play_token' => $token]);
}

it('counts both page loads of one set in one session after a mismatched post', function (string $gameKey, string $path): void {
    $set = gpcdSet($gameKey);
    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturnTrue();

    $first = gpcdBoot($this->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk());
    $second = gpcdBoot($this->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk());

    gpcdPost($this, $first, str_repeat('a', 40))->assertForbidden();
    gpcdPost($this, $first, (string) $first['token'])->assertOk();
    gpcdPost($this, $second, (string) $second['token'])->assertOk();
    gpcdPost($this, $first, (string) $first['token'])->assertForbidden();

    $spy->shouldHaveReceived('tryRecordGamePlay')->twice();
})->with('play count pages');

it('mints a replacement play token for a page restored from history and counts it once', function (string $gameKey, string $path): void {
    $set = gpcdSet($gameKey);
    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturnTrue();

    $boot = gpcdBoot($this->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk());

    gpcdPost($this, $boot, (string) $boot['token'])->assertOk();
    gpcdPost($this, $boot, (string) $boot['token'])->assertForbidden()->assertJsonPath('code', 'invalid_play_token');

    $fresh = $this->withHeaders(gpcdHeaders())->getJson((string) $boot['token_url'])
        ->assertOk()
        ->assertJsonPath('data.csrf_token', session()->token());
    $token = (string) $fresh->json('data.play_token');

    expect($token)->toMatch('/^[a-f0-9]{40}$/')->not->toBe((string) $boot['token']);

    gpcdPost($this, $boot, $token)->assertOk();
    gpcdPost($this, $boot, $token)->assertForbidden();

    $spy->shouldHaveReceived('tryRecordGamePlay')->twice();
})->with('play count pages');

it('refuses a replacement play token to a crawler and to a non-browser caller', function (string $gameKey, string $path): void {
    $set = gpcdSet($gameKey);
    $boot = gpcdBoot($this->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk());

    $this->withHeaders(gpcdHeaders('Mozilla/5.0 (compatible; YandexRenderResourcesBot/1.0; +http://yandex.com/bots)'))
        ->getJson((string) $boot['token_url'])
        ->assertForbidden()
        ->assertJsonPath('code', 'invalid_play_token');

    $this->getJson((string) $boot['token_url'])->assertForbidden();
})->with('play count pages');

it('refuses a page token once four newer pages of the set have loaded', function (string $gameKey, string $path): void {
    $set = gpcdSet($gameKey);
    $oldest = gpcdBoot($this->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk());

    foreach (range(1, 4) as $ignored) {
        $this->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk();
    }

    gpcdPost($this, $oldest, (string) $oldest['token'])->assertForbidden();
})->with('play count pages');

it('keeps a page token countable when recording its play fails', function (string $gameKey, string $path): void {
    $set = gpcdSet($gameKey);
    $redis = fakeAnalyticsRedis();

    $boot = gpcdBoot($this->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk());
    $redis->failures = 1;

    gpcdPost($this, $boot, (string) $boot['token'])->assertStatus(503)->assertJsonPath('code', 'play_not_recorded');
    expect($redis->plays())->toBe(0);

    gpcdPost($this, $boot, (string) $boot['token'])->assertOk()->assertJsonPath('data.counted', true);
    gpcdPost($this, $boot, (string) $boot['token'])->assertForbidden();

    expect($redis->plays())->toBe(1);
})->with('play count pages');
