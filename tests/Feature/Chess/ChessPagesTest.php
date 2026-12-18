<?php

require_once __DIR__.'/Support.php';

use App\Models\ChessArena;
use App\Models\ChessGame;
use App\Models\ChessLessonProgress;
use App\Models\ChessRating;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    chessEnable();
    $analytics = Mockery::mock(DailyAnalyticsService::class);
    $analytics->shouldReceive('recordGamePlay')->byDefault();
    app()->instance(DailyAnalyticsService::class, $analytics);
    Carbon::setTestNow(Carbon::createFromTimestampMs(1797434000000, config('app.timezone')));

    $this->malika = chessUser(11, 'malika.sh', ['name' => 'Malika Karimova Privatovna', 'email' => 'malika.private@mailbox.test']);
    $this->jasur = chessUser(12, 'jasur_07', ['name' => 'Jasur Tursunov Realov', 'email' => 'jasur.private@mailbox.test']);

    ChessArena::query()->create([
        'public_id' => '5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f',
        'title' => 'Juma arenasi',
        'time_control' => '5+3',
        'starts_at' => Carbon::createFromTimestampMs(1797433200000, config('app.timezone')),
        'ends_at' => Carbon::createFromTimestampMs(1797436800000, config('app.timezone')),
    ]);
    ChessRating::query()->create(['user_id' => 11, 'rating_class' => 'rapid', 'rating' => 1121.4, 'deviation' => 80, 'volatility' => 0.06, 'games' => 14]);
    ChessLessonProgress::query()->create(['user_id' => 11, 'lesson' => 'rook', 'completed_at' => now()]);
    ChessLessonProgress::query()->create(['user_id' => 11, 'lesson' => 'bishop', 'completed_at' => now()]);

    chessStore(chessContract()['result_request']);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function chessBootOf(string $html): array
{
    preg_match('#<script type="application/json" id="chess-boot">(.*?)</script>#s', $html, $match);

    return json_decode($match[1] ?? 'null', true, 512, JSON_THROW_ON_ERROR);
}

function chessRawBootOf(string $html): string
{
    preg_match('#<script type="application/json" id="chess-boot">(.*?)</script>#s', $html, $match);

    return $match[1] ?? '';
}

it('prints the contract data of every page', function (string $path, string $key): void {
    $contract = chessContract()['boot_data'][$key];
    $html = $this->actingAs($this->malika)->get($path)->assertOk()->getContent();

    $boot = chessBootOf($html);

    if ($key === 'game') {
        $contract['stored']['moves'] = chessContract()['result_request']['moves'];
    }

    expect($boot['data'])->toBe($contract)
        ->and($boot['locale'])->toBe('uz');
})->with([
    'hub' => ['/uz/games/chess', 'hub'],
    'bot' => ['/uz/games/chess/bot?level=2', 'bot'],
    'learn' => ['/uz/games/chess/learn', 'learn'],
    'lesson' => ['/uz/games/chess/learn/queen', 'lesson'],
    'arenas' => ['/uz/games/chess/arena', 'arenas'],
    'arena' => ['/uz/games/chess/arena/5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f', 'arena'],
    'game' => ['/uz/games/chess/game/0b0f9a52-6c1e-4b52-9d4e-1f2a3b4c5d6e', 'game'],
    'ratings' => ['/uz/games/chess/ratings', 'ratings'],
    'history' => ['/uz/games/chess/history', 'history'],
]);

it('prints empty page data as an object', function (): void {
    $raw = chessRawBootOf($this->actingAs($this->malika)->get('/uz/games/chess/bot?level=2')->getContent());

    expect($raw)->toContain('"data":{}');
});

it('sends the computer setup to the hub dialog instead of its own page', function (): void {
    $this->actingAs($this->malika)->get('/uz/games/chess/bot')
        ->assertRedirect('/uz/games/chess?setup=computer');

    $this->actingAs($this->malika)->get('/uz/games/chess/bot?level=2')->assertOk();
});

it('prints the viewer, leagues, controls, socket and url templates of the boot', function (): void {
    $boot = chessBootOf($this->actingAs($this->malika)->get('/uz/games/chess')->getContent());
    $contract = chessContract();

    expect($boot['user'])->toBe(['pid' => '100011', 'handle' => 'malika.sh', 'ratings' => ['blitz' => [1162, 1], 'rapid' => [1121, 14]]])
        ->and($boot['leagues'])->toBe($contract['leagues'])
        ->and($boot['controls'])->toBe($contract['controls'])
        ->and($boot['socket'])->toBe(['url' => 'https://chess.example.test', 'path' => '/socket.io-chess'])
        ->and(array_keys($boot['urls']))->toBe([
            'hub', 'play', 'bot', 'learn', 'lesson', 'arenas', 'arena', 'ratings', 'history', 'game',
            'token', 'botGames', 'lessons', 'report', 'blocks', 'login',
        ])
        ->and($boot['urls']['hub'])->toBe('/uz/games/chess')
        ->and($boot['urls']['lesson'])->toBe('/uz/games/chess/learn/__ID__')
        ->and($boot['urls']['arena'])->toBe('/uz/games/chess/arena/__ID__')
        ->and($boot['urls']['game'])->toBe('/uz/games/chess/game/__ID__')
        ->and($boot['urls']['token'])->toBe('/api/chess/token')
        ->and($boot['urls']['botGames'])->toBe('/api/chess/bot-games')
        ->and($boot['urls']['lessons'])->toBe('/api/chess/lessons/__ID__')
        ->and($boot['urls']['report'])->toBe('/api/chess/games/__ID__/report')
        ->and($boot['urls']['blocks'])->toBe('/api/chess/blocks')
        ->and($boot['urls']['login'])->toBe('/uz/login');
});

it('shows a guest the public hub with no user and no socket', function (): void {
    $boot = chessBootOf($this->get('/uz/games/chess')->assertOk()->getContent());

    expect($boot['user'])->toBeNull()
        ->and($boot['socket'])->toBeNull()
        ->and($boot['data']['nextLesson'])->toBeNull()
        ->and($boot['data']['top'])->toBe(chessContract()['boot_data']['hub']['top']);
});

it('puts no internal id, e-mail or account name in any page or json body', function (): void {
    $bodies = [];

    foreach (['/uz/games/chess', '/uz/games/chess/ratings', '/uz/games/chess/history', '/uz/games/chess/arena/5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f', '/uz/games/chess/game/0b0f9a52-6c1e-4b52-9d4e-1f2a3b4c5d6e'] as $path) {
        $bodies[$path] = $this->actingAs($this->jasur)->get($path)->assertOk()->getContent();
    }

    $bodies['blocks'] = $this->actingAs($this->jasur)->getJson('/api/chess/blocks')->getContent();
    $bodies['block'] = $this->actingAs($this->jasur)->postJson('/api/chess/blocks/100011')->getContent();
    $bodies['lesson'] = $this->actingAs($this->jasur)->postJson('/api/chess/lessons/rook')->getContent();

    foreach ($bodies as $path => $body) {
        foreach (['malika.private@mailbox.test', 'jasur.private@mailbox.test', 'Malika Karimova', 'Jasur Tursunov', '"uid"', '"user_id"'] as $forbidden) {
            expect($body)->not->toContain($forbidden, $path.' leaks '.$forbidden);
        }
    }
});

it('shows a stored game only to its two players', function (): void {
    $stranger = chessUser(13, 'stranger');

    $this->actingAs($this->jasur)->get('/uz/games/chess/game/0b0f9a52-6c1e-4b52-9d4e-1f2a3b4c5d6e')->assertOk();
    $this->actingAs($stranger)->get('/uz/games/chess/game/0b0f9a52-6c1e-4b52-9d4e-1f2a3b4c5d6e')->assertNotFound();
    $this->actingAs($stranger)->get('/uz/games/chess/game/11111111-2222-4333-8444-555555555555')->assertOk();
});

it('shows a deleted opponent as an empty player', function (): void {
    $this->jasur->delete();
    ChessGame::query()->where('black_user_id', 12)->update(['black_user_id' => null]);

    $boot = chessBootOf($this->actingAs($this->malika)->get('/uz/games/chess/game/0b0f9a52-6c1e-4b52-9d4e-1f2a3b4c5d6e')->getContent());

    expect($boot['data']['stored']['black'])->toBe(['pid' => null, 'handle' => null, 'before' => 1000, 'after' => 838]);
});

it('answers 404 for an unknown arena and an unknown lesson', function (): void {
    $this->actingAs($this->malika)->get('/uz/games/chess/arena/11111111-2222-4333-8444-555555555555')->assertNotFound();
    $this->actingAs($this->malika)->get('/uz/games/chess/learn/not-a-lesson')->assertNotFound();
});

it('pages the history twenty at a time with the result seen by the viewer', function (): void {
    foreach (range(1, 25) as $i) {
        chessStore(['mode' => 'friend', 'rated' => false, 'rating_class' => null, 'ended_at' => 1797434300000 + $i * 1000]);
    }

    $response = $this->actingAs($this->jasur)->get('/uz/games/chess/history')->assertOk();
    $games = $response->viewData('games');

    expect($games->perPage())->toBe(20)
        ->and($games->total())->toBe(26)
        ->and($games->items()[0]['outcome'])->toBe('loss')
        ->and($games->items()[0]['opponent'])->toBe(['pid' => '100011', 'handle' => 'malika.sh']);
});

it('keeps banned and deleted accounts off the leaderboard and out of the position count', function (): void {
    foreach ([21 => 1500.0, 22 => 1450.0, 23 => 1400.0, 24 => 1300.0] as $id => $rating) {
        chessUser($id, 'player'.$id);
        ChessRating::query()->create(['user_id' => $id, 'rating_class' => 'rapid', 'rating' => $rating, 'deviation' => 60, 'volatility' => 0.06, 'games' => 12]);
    }
    User::query()->find(21)->forceFill(['is_ban' => true])->save();
    User::query()->find(22)->delete();

    $boards = $this->actingAs($this->malika)->get('/uz/games/chess/ratings')->assertOk()->viewData('boards');

    expect(array_column($boards['rapid']['rows'], 'handle'))->toBe(['player23', 'player24', 'malika.sh'])
        ->and($boards['rapid']['you'])->toBe(['rank' => 3, 'rating' => 1121, 'games' => 14, 'league' => 'bishop']);
});

it('leaves provisional players off the leaderboard', function (): void {
    $boards = $this->actingAs($this->jasur)->get('/uz/games/chess/ratings')->viewData('boards');

    expect($boards['blitz']['rows'])->toBe([])
        ->and($boards['blitz']['you'])->toBeNull();
});

it('lists a hundred players at most, ordered by rating then games then id', function (): void {
    foreach (range(100, 220) as $id) {
        chessUser($id, 'p'.$id);
        ChessRating::query()->create(['user_id' => $id, 'rating_class' => 'blitz', 'rating' => 1000 + $id, 'deviation' => 60, 'volatility' => 0.06, 'games' => 10]);
    }

    $rows = $this->actingAs($this->malika)->get('/uz/games/chess/ratings')->viewData('boards')['blitz']['rows'];

    expect($rows)->toHaveCount(100)
        ->and($rows[0]['handle'])->toBe('p220')
        ->and($rows[99]['handle'])->toBe('p121');
});
