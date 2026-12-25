<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

function expectOneServiceWorkerRegistration(TestResponse $response): void
{
    $html = $response->assertOk()->getContent();

    expect(preg_match("/script-src [^;]*'nonce-([^']+)'/", (string) $response->headers->get('Content-Security-Policy'), $policy))->toBe(1);

    preg_match_all('#<script([^>]*)>((?:(?!</script>).)*serviceWorker\.register\((?:(?!</script>).)*)</script>#s', $html, $scripts);

    expect(substr_count($html, 'serviceWorker.register('))->toBe(1)
        ->and($scripts[1])->toBe([' nonce="'.$policy[1].'"'])
        ->and($scripts[2][0])->toContain("window.addEventListener('load', () => {")
        ->toContain("navigator.serviceWorker.register('/sw.js').catch(() => {});");
}

it('registers the service worker once on a standalone game page', function (string $path, string $gameKey): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');

    $set = GameSetFactory::create(User::factory()->create(), $gameKey);

    expectOneServiceWorkerRegistration($this->get('/uz/games/'.$path.'/'.$set->uuid));
})->with([
    ['tug-of-war', GameContentService::GAME_TUG_OF_WAR],
    ['match-pairs', GameContentService::GAME_MATCH_PAIRS],
    ['true-false', GameContentService::GAME_TRUE_FALSE],
    ['jeopardy', GameContentService::GAME_JEOPARDY],
    ['odd-one-out', GameContentService::GAME_ODD_ONE_OUT],
    ['baraban', GameContentService::GAME_BARABAN],
]);

it('registers the service worker once in each layout and on a demo', function (string $path): void {
    expectOneServiceWorkerRegistration($this->get($path));
})->with([
    'layouts.app' => '/uz',
    'layouts.fullscreen-layout' => '/uz/login',
    'tug of war demo' => '/uz/games/tug-of-war/math',
]);
