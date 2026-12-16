<?php

use App\Models\FreeGameRanking;
use App\Models\User;
use App\Services\Games\FreeGameLeaderboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

function seedRatingRows(string $slug, int $count, int $topScore = 1000): void
{
    for ($i = 1; $i <= $count; $i++) {
        FreeGameRanking::query()->create([
            'game_slug' => $slug,
            'identity_key' => 'g:'.$slug.'-'.$i,
            'username' => 'Player'.$slug.$i,
            'level' => 3,
            'score' => $topScore - $i,
            'duration_seconds' => 20,
        ]);
    }
}

function ratingsPanel(string $html, string $slug): string
{
    preg_match('/<div[^>]*data-rankings-game="'.preg_quote($slug, '/').'".*?(?=<div[^>]*data-rankings-game=|<\/section>)/s', $html, $match);

    return $match[0] ?? '';
}

beforeEach(function (): void {
    Cache::flush();
});

it('answers 200 with the localized title in every locale', function (string $locale, string $title): void {
    $this->get('/'.$locale.'/games/ratings')
        ->assertOk()
        ->assertSee($title, false);
})->with([
    ['en', 'Game leaderboards'],
    ['uz', 'O&#039;yin reytinglari'],
    ['ru', 'Рейтинги игр'],
    ['de', 'Spiel-Bestenlisten'],
    ['es', 'Clasificaciones de juegos'],
]);

it('renders every free game heading and its row count in the response body', function (): void {
    seedRatingRows('colors', 4);
    seedRatingRows('flags', 2);

    $html = $this->get('/en/games/ratings')->assertOk()->getContent();

    foreach (['colors' => 'Find the Odd Color', 'flags' => 'Find the Flags', 'memory' => 'Memory Exercise', 'mental-arithmetic' => 'Mental Arithmetic'] as $slug => $heading) {
        $panel = ratingsPanel($html, $slug);
        expect($panel)->toContain($heading);
    }

    expect(ratingsPanel($html, 'colors'))->toContain('data-rankings-rows="4"')
        ->and(ratingsPanel($html, 'flags'))->toContain('data-rankings-rows="2"')
        ->and(ratingsPanel($html, 'memory'))->toContain('data-rankings-rows="0"');
});

it('renders 50 of 60 stored rows, 3 of 3 and the empty state for none', function (): void {
    seedRatingRows('colors', 60);
    seedRatingRows('flags', 3);

    $html = $this->get('/en/games/ratings')->assertOk()->getContent();

    expect(substr_count(ratingsPanel($html, 'colors'), '<tr class'))->toBe(50)
        ->and(ratingsPanel($html, 'colors'))->toContain('Playercolors50')->not->toContain('Playercolors51')
        ->and(substr_count(ratingsPanel($html, 'flags'), '<tr class'))->toBe(3)
        ->and(ratingsPanel($html, 'memory'))->not->toContain('<table')->toContain('No rankings yet.');
});

it('highlights the visitor in place when the best falls inside the list', function (): void {
    $user = User::factory()->create(['username' => 'insider']);
    seedRatingRows('colors', 5);
    FreeGameRanking::query()->create([
        'game_slug' => 'colors',
        'user_id' => $user->getKey(),
        'identity_key' => 'u:'.$user->getKey(),
        'username' => 'insider',
        'level' => 3,
        'score' => 5000,
        'duration_seconds' => 10,
    ]);

    $html = $this->actingAs($user)->get('/en/games/ratings')->assertOk()->getContent();
    $panel = ratingsPanel($html, 'colors');

    expect(substr_count($panel, 'data-rankings-own'))->toBe(1)
        ->and($panel)->not->toContain('data-rankings-pinned');
});

it('pins the visitor below the table when the best falls outside the list', function (): void {
    $user = User::factory()->create(['username' => 'outsider']);
    seedRatingRows('colors', 60);
    FreeGameRanking::query()->create([
        'game_slug' => 'colors',
        'user_id' => $user->getKey(),
        'identity_key' => 'u:'.$user->getKey(),
        'username' => 'outsider',
        'level' => 1,
        'score' => 1,
        'duration_seconds' => 99,
    ]);

    $html = $this->actingAs($user)->get('/en/games/ratings')->assertOk()->getContent();
    $panel = ratingsPanel($html, 'colors');

    expect($panel)->toContain('data-rankings-pinned')->toContain('outsider')
        ->and(substr_count($panel, 'data-rankings-own'))->toBe(0)
        ->and(strpos($panel, 'data-rankings-pinned'))->toBeGreaterThan(strrpos($panel, 'Playercolors50'));
});

it('takes its depth from the database even when the redis sorted set is short', function (): void {
    seedRatingRows('colors', 60);

    rescue(function (): void {
        Redis::del('free-games:colors:leaders');
        foreach (range(1, 10) as $i) {
            Redis::zAdd('free-games:colors:leaders', $i, 'g:colors-'.$i);
        }
    }, null, false);

    $html = $this->get('/en/games/ratings')->assertOk()->getContent();

    expect(substr_count(ratingsPanel($html, 'colors'), '<tr class'))->toBe(50);

    rescue(fn () => Redis::del('free-games:colors:leaders'), null, false);
    Cache::flush();

    $html = $this->get('/en/games/ratings')->assertOk()->getContent();

    expect(substr_count(ratingsPanel($html, 'colors'), '<tr class'))->toBe(50);
});

it('caches the assembled list for sixty seconds', function (): void {
    seedRatingRows('colors', 3);
    $service = app(FreeGameLeaderboardService::class);

    expect($service->topRankings('colors', 50)['rows'])->toHaveCount(3);

    FreeGameRanking::query()->create([
        'game_slug' => 'colors',
        'identity_key' => 'g:late',
        'username' => 'Late',
        'level' => 1,
        'score' => 5000,
        'duration_seconds' => 5,
    ]);

    expect($service->topRankings('colors', 50)['rows'])->toHaveCount(3);

    Cache::flush();

    expect($service->topRankings('colors', 50)['rows'])->toHaveCount(4);
});

it('keeps leaderboard and snapshot at ten rows', function (): void {
    if (! rescue(fn (): bool => (bool) Redis::ping(), false, false)) {
        $this->markTestSkipped('Redis is not reachable; the accelerator path cannot be exercised.');
    }

    rescue(fn () => Redis::del('free-games:colors:leaders'), null, false);
    seedRatingRows('colors', 15);
    $service = app(FreeGameLeaderboardService::class);

    $board = $service->leaderboard('colors');
    $snapshot = $service->snapshot('colors', null);

    expect($board)->toHaveCount(10)
        ->and($board[0])->toMatchArray(['username' => 'Playercolors1', 'score' => 999, 'rank' => 1])
        ->and($snapshot['rankings'])->toHaveCount(10)
        ->and($snapshot['personal_best'])->toBeNull();
});

it('lists the ratings path in the sitemap for every locale', function (): void {
    $xml = $this->get('/sitemap.xml')->assertOk()->getContent();

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        expect($xml)->toContain('/'.$locale.'/games/ratings');
    }
});

it('links to the ratings page from every free game dialog and the hub', function (string $path): void {
    $this->get('/uz'.$path)->assertOk()->assertSee('href="/uz/games/ratings', false);
})->with(['/games', '/games/colors', '/games/flags', '/games/memory', '/games/mental-arithmetic']);

it('serves the page as indexable with its own canonical', function (): void {
    config(['edugames.seo.index' => true]);

    $html = $this->get('/de/games/ratings')->assertOk()->getContent();

    expect($html)->toMatch('#<link rel="canonical" href="[^"]*/de/games/ratings">#')
        ->and($html)->toMatch('#<meta name="robots" content="index, follow[^"]*">#')
        ->and($html)->toContain('hreflang="uz"');
});

it('shows the failure message and never the empty state when the read throws', function (): void {
    seedRatingRows('colors', 3);
    Log::spy();

    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'free_game_rankings')) {
            throw new RuntimeException('forced failure');
        }
    });

    $html = $this->get('/en/games/ratings')->assertOk()->getContent();
    $panel = ratingsPanel($html, 'colors');

    expect($panel)->toContain('Could not load the leaderboard.')
        ->not->toContain('No rankings yet.')
        ->not->toContain('<table')
        ->and(Cache::has('free-games:colors:top:50'))->toBeFalse();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ($context['slug'] ?? null) === 'colors')->atLeast()->once();
});

it('shows the empty state and caches the empty list for a game with no rows', function (): void {
    $html = $this->get('/en/games/ratings')->assertOk()->getContent();

    expect(ratingsPanel($html, 'memory'))->toContain('No rankings yet.')->not->toContain('Could not load the leaderboard.')
        ->and(Cache::get('free-games:memory:top:50'))->toBe([]);
});

it('drops a forgotten entry from the page without waiting for the cache window', function (): void {
    seedRatingRows('colors', 3);

    expect($this->get('/en/games/ratings')->assertOk()->getContent())->toContain('Playercolors1');

    FreeGameRanking::query()->where('identity_key', 'g:colors-1')->delete();
    app(FreeGameLeaderboardService::class)->forgetLeaderboardEntry('colors', 'g:colors-1');

    expect($this->get('/en/games/ratings')->assertOk()->getContent())->not->toContain('Playercolors1');
});

it('serves the stale list while another request holds the rebuild lock', function (): void {
    seedRatingRows('colors', 3);
    $service = app(FreeGameLeaderboardService::class);

    expect($service->topRankings('colors', 50)['rows'])->toHaveCount(3);

    Cache::forget('free-games:colors:top:50');
    FreeGameRanking::query()->create(['game_slug' => 'colors', 'identity_key' => 'g:late', 'username' => 'Late', 'level' => 1, 'score' => 5000, 'duration_seconds' => 5]);

    $lock = Cache::lock('free-games:colors:top:50:lock', 10);
    expect($lock->get())->toBeTrue();

    expect($service->topRankings('colors', 50)['rows'])->toHaveCount(3);

    $lock->release();
    Cache::forget('free-games:colors:top:50');

    expect($service->topRankings('colors', 50)['rows'])->toHaveCount(4);
});

it('clamps the limit to the canonical depth and a floor of one', function (): void {
    seedRatingRows('colors', 60);
    $service = app(FreeGameLeaderboardService::class);

    expect($service->topRankings('colors', 500)['rows'])->toHaveCount(FreeGameLeaderboardService::RATINGS_DEPTH)
        ->and($service->topRankings('colors', 0)['rows'])->toHaveCount(1);
});

it('throttles the page like the sibling api read', function (): void {
    expect(Route::getRoutes()->getByName('games.free.rankings.page')->gatherMiddleware())->toContain('throttle:free-games.rankings');
});

it('marks the own row by identity when two players tie on every shown value', function (): void {
    $user = User::factory()->create(['username' => 'twin']);
    $tied = ['game_slug' => 'colors', 'username' => 'twin', 'level' => 3, 'score' => 900, 'duration_seconds' => 20];
    FreeGameRanking::query()->create([...$tied, 'identity_key' => 'g:other-twin']);
    FreeGameRanking::query()->create([...$tied, 'user_id' => $user->getKey(), 'identity_key' => 'u:'.$user->getKey()]);
    FreeGameRanking::query()->where('identity_key', 'g:other-twin')->update(['updated_at' => now()->subDay()]);
    FreeGameRanking::query()->where('identity_key', 'u:'.$user->getKey())->update(['updated_at' => now()]);

    $panel = ratingsPanel($this->actingAs($user)->get('/en/games/ratings')->assertOk()->getContent(), 'colors');
    $rows = explode('<tr class', $panel);

    expect(substr_count($panel, 'data-rankings-own'))->toBe(1)
        ->and($rows[1])->not->toContain('data-rankings-own')
        ->and($rows[2])->toContain('data-rankings-own')
        ->and($panel)->not->toContain('g:other-twin')->not->toContain('u:'.$user->getKey());
});

it('shows a guest no own row and no pinned row', function (): void {
    seedRatingRows('colors', 3);

    $panel = ratingsPanel($this->get('/en/games/ratings')->assertOk()->getContent(), 'colors');

    expect($panel)->not->toContain('data-rankings-own')->not->toContain('data-rankings-pinned');
});

it('replaces a stored internal-id name with the anonymous label', function (): void {
    FreeGameRanking::query()->create(['game_slug' => 'colors', 'identity_key' => 'u:5', 'username' => 'user-100005', 'level' => 1, 'score' => 10, 'duration_seconds' => 5]);

    $panel = ratingsPanel($this->get('/en/games/ratings')->assertOk()->getContent(), 'colors');

    expect($panel)->toContain('Anonymous')->not->toContain('user-100005');
});

it('renders four distinct per-game sentences and the seconds unit from the locale file', function (): void {
    seedRatingRows('colors', 1);

    $html = $this->get('/ru/games/ratings')->assertOk()->getContent();
    $sentences = [
        'За каждую найденную клетку начисляется 10 баллов.',
        'За каждую карточку, нажатую в правильном порядке, начисляется 5 баллов.',
        'Балл — это число флагов, угаданных правильно за одну игру.',
        'Балл считается по числу верных ответов с учётом того, насколько сложным настроено упражнение.',
    ];

    foreach ($sentences as $sentence) {
        expect(substr_count($html, $sentence))->toBe(1);
    }

    expect($html)->toContain('20 с')->not->toMatch('/>\s*20s\s*</');
});

it('links each game to its own tab without touching the canonical', function (string $game): void {
    config(['edugames.seo.index' => true]);

    $this->get('/en/games/'.$game)->assertOk()->assertSee('href="/en/games/ratings?tab='.$game.'"', false);

    expect($this->get('/en/games/ratings?tab='.$game)->assertOk()->getContent())
        ->toMatch('#<link rel="canonical" href="[^"?]*/en/games/ratings">#');
})->with(['colors', 'memory', 'flags', 'mental-arithmetic']);
