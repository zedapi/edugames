<?php

require_once __DIR__.'/Support.php';

use App\Models\ChessBlock;
use App\Models\ChessGame;
use App\Models\ChessLessonProgress;
use App\Models\ChessRating;
use App\Models\ChessReport;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    chessEnable();
});

function chessDecodeToken(string $token): array
{
    [$payloadPart, $signature] = explode('.', $token, 2);

    expect(hash_equals(hash_hmac('sha256', $payloadPart, (string) config('chess.token_secret')), $signature))->toBeTrue();

    return json_decode((string) base64_decode(strtr($payloadPart, '-_', '+/'), true), true);
}

it('mints a chess token whose claims match the contract and carry only outgoing blocks', function (): void {
    $malika = chessUser(11, 'malika.sh');
    chessUser(44, 'blocked-by-malika');
    chessUser(50, 'blocks-malika');
    ChessRating::query()->create(['user_id' => 11, 'rating_class' => 'rapid', 'rating' => 1121.3, 'deviation' => 80, 'volatility' => 0.06, 'games' => 14]);
    ChessBlock::query()->create(['user_id' => 11, 'blocked_user_id' => 44, 'created_at' => now()]);
    ChessBlock::query()->create(['user_id' => 50, 'blocked_user_id' => 11, 'created_at' => now()]);

    $response = $this->actingAs($malika)->postJson('/api/chess/token')->assertOk();
    $claims = chessDecodeToken($response->json('token'));
    $contract = chessContract()['token_claims'];

    expect($response->json('ok'))->toBeTrue()
        ->and($response->json('expires_in'))->toBe(300)
        ->and($claims['pid'])->toBe($contract['pid'])
        ->and($claims['handle'])->toBe($contract['handle'])
        ->and($claims['ratings'])->toBe($contract['ratings'])
        ->and($claims['blocked'])->toBe($contract['blocked'])
        ->and($claims['aud'])->toBe('chess')
        ->and($claims['uid'])->toBe(11)
        ->and($claims['exp'] - $claims['iat'])->toBe(300)
        ->and(json_encode($claims))->not->toContain('100050');
});

it('signs the chess token with the chess secret and not the game secret', function (): void {
    config()->set('edugames.game_online.token_secret', 'game-secret-that-is-not-the-chess-one');
    $token = $this->actingAs(chessUser(11, 'malika.sh'))->postJson('/api/chess/token')->json('token');
    [$payloadPart, $signature] = explode('.', $token, 2);

    expect(hash_equals(hash_hmac('sha256', $payloadPart, 'game-secret-that-is-not-the-chess-one'), $signature))->toBeFalse();
});

it('gives a banned account no token', function (): void {
    $banned = chessUser(11, 'bad', ['is_ban' => true]);

    $this->actingAs($banned)->postJson('/api/chess/token')->assertForbidden()->assertJsonMissingPath('token');
});

it('answers 503 when the token secret is missing', function (): void {
    config()->set('chess.token_secret', '');

    $this->actingAs(chessUser(11, 'malika.sh'))->postJson('/api/chess/token')->assertStatus(503)->assertJsonPath('ok', false);
});

it('records one play for a bot game and refuses a malformed one', function (): void {
    $analytics = Mockery::mock(DailyAnalyticsService::class);
    $analytics->shouldReceive('recordGamePlay')->with(DailyAnalyticsService::CONTEXT_FREE_GAME, 'chess')->once();
    app()->instance(DailyAnalyticsService::class, $analytics);
    $user = chessUser(11, 'malika.sh');

    $this->actingAs($user)->postJson('/api/chess/bot-games', ['level' => 3, 'color' => 'random'])->assertNoContent();
    $this->actingAs($user)->postJson('/api/chess/bot-games', ['level' => 7, 'color' => 'white'])->assertUnprocessable();
    $this->actingAs($user)->postJson('/api/chess/bot-games', ['level' => 3, 'color' => 'green'])->assertUnprocessable();
});

it('completes a lesson once, answers a repeat the same way and refuses an unknown slug', function (): void {
    $user = chessUser(11, 'malika.sh');

    $this->actingAs($user)->postJson('/api/chess/lessons/rook')->assertOk()->assertExactJson(['ok' => true, 'completed' => true]);
    $this->actingAs($user)->postJson('/api/chess/lessons/rook')->assertOk()->assertExactJson(['ok' => true, 'completed' => true]);
    $this->actingAs($user)->postJson('/api/chess/lessons/not-a-lesson')->assertNotFound();

    expect(ChessLessonProgress::query()->where('user_id', 11)->count())->toBe(1);
});

function chessStoredGame(): ChessGame
{
    chessStore();

    return ChessGame::query()->firstOrFail();
}

it('lets a player of a stored game report the opponent once and answers a repeat with 200', function (): void {
    chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
    $game = chessStoredGame();

    $this->actingAs(User::query()->find(11))->postJson('/api/chess/games/'.$game->public_id.'/report', ['reason' => 'cheating'])
        ->assertCreated();
    $this->actingAs(User::query()->find(11))->postJson('/api/chess/games/'.$game->public_id.'/report', ['reason' => 'stalling'])
        ->assertOk();

    $report = ChessReport::query()->sole();

    expect($report->reported_user_id)->toBe(12)
        ->and($report->reporter_user_id)->toBe(11)
        ->and($report->reason)->toBe('cheating');
});

it('refuses a report from a stranger, for an unknown game or with an unknown reason', function (): void {
    chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
    $stranger = chessUser(13, 'stranger');
    $game = chessStoredGame();

    $this->actingAs($stranger)->postJson('/api/chess/games/'.$game->public_id.'/report', ['reason' => 'other'])->assertNotFound();
    $this->actingAs(User::query()->find(11))->postJson('/api/chess/games/5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f/report', ['reason' => 'other'])->assertNotFound();
    $this->actingAs(User::query()->find(11))->postJson('/api/chess/games/'.$game->public_id.'/report', ['reason' => 'rude'])->assertUnprocessable();

    expect(ChessReport::query()->count())->toBe(0);
});

it('refuses to report a deleted opponent', function (): void {
    chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
    $game = chessStoredGame();
    User::query()->find(12)->delete();

    expect($game->fresh()->black_user_id)->toBe(12);

    $this->actingAs(User::query()->find(11))->postJson('/api/chess/games/'.$game->public_id.'/report', ['reason' => 'other'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'opponent_unavailable');
    expect(ChessReport::query()->count())->toBe(0);
});

it('refuses to report an opponent whose game column was already cleared', function (): void {
    chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
    $game = chessStoredGame();
    $game->forceFill(['black_user_id' => null])->save();

    $this->actingAs(User::query()->find(11))->postJson('/api/chess/games/'.$game->public_id.'/report', ['reason' => 'other'])->assertUnprocessable();
});

it('blocks, lists and unblocks by public id, and answers an unknown id like a known one', function (): void {
    $user = chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');

    $this->actingAs($user)->postJson('/api/chess/blocks/100012')->assertOk()->assertExactJson(['ok' => true]);
    $this->actingAs($user)->postJson('/api/chess/blocks/100012')->assertOk();
    $this->actingAs($user)->postJson('/api/chess/blocks/100999')->assertOk()->assertExactJson(['ok' => true]);

    $this->actingAs($user)->getJson('/api/chess/blocks')->assertOk()->assertExactJson([
        'ok' => true,
        'blocked' => [['pid' => '100012', 'handle' => 'user-100012']],
    ]);

    $this->actingAs($user)->deleteJson('/api/chess/blocks/100012')->assertOk()->assertExactJson(['ok' => true]);
    $this->actingAs($user)->getJson('/api/chess/blocks')->assertExactJson(['ok' => true, 'blocked' => []]);
    expect(ChessBlock::query()->count())->toBe(0);
});

it('lists the real handle only for a past opponent however many games the pair stored', function (): void {
    $user = chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
    chessUser(13, 'olim_13');
    chessUser(14, 'sardor_14');

    foreach (range(1, 6) as $i) {
        chessStore(['white_user_id' => 11, 'black_user_id' => 12]);
        chessStore(['white_user_id' => 14, 'black_user_id' => 11]);
    }

    foreach ([12, 13, 14] as $id) {
        ChessBlock::query()->create(['user_id' => 11, 'blocked_user_id' => $id, 'created_at' => now()]);
    }

    $this->actingAs($user)->getJson('/api/chess/blocks')->assertOk()->assertExactJson([
        'ok' => true,
        'blocked' => [
            ['pid' => '100012', 'handle' => 'jasur_07'],
            ['pid' => '100013', 'handle' => 'user-100013'],
            ['pid' => '100014', 'handle' => 'sardor_14'],
        ],
    ]);
});

it('refuses to block oneself', function (): void {
    $user = chessUser(11, 'malika.sh');

    $this->actingAs($user)->postJson('/api/chess/blocks/100011')->assertUnprocessable();
    expect(ChessBlock::query()->count())->toBe(0);
});

it('refuses a block beyond the limit of 200 but still accepts a repeat of an existing one', function (): void {
    $user = chessUser(11, 'malika.sh');

    foreach (range(1000, 1199) as $id) {
        User::factory()->create(['id' => $id]);
        ChessBlock::query()->create(['user_id' => 11, 'blocked_user_id' => $id, 'created_at' => now()]);
    }
    User::factory()->create(['id' => 2000]);

    $this->actingAs($user)->postJson('/api/chess/blocks/102000')->assertUnprocessable();
    $this->actingAs($user)->postJson('/api/chess/blocks/101000')->assertOk();
    expect(ChessBlock::query()->where('user_id', 11)->count())->toBe(200);
});

it('does not let a malformed public id reach the controller', function (): void {
    $user = chessUser(11, 'malika.sh');

    $status = $this->actingAs($user)->postJson('/api/chess/blocks/abc')->getStatusCode();

    expect($status)->toBeIn([404, 405]);
});

it('limits the chess endpoints to 30 requests a minute per account', function (): void {
    $user = chessUser(11, 'malika.sh');

    foreach (range(1, 30) as $i) {
        $this->actingAs($user)->getJson('/api/chess/blocks')->assertOk();
    }

    $this->actingAs($user)->getJson('/api/chess/blocks')->assertStatus(429);
    $this->actingAs(chessUser(12, 'other'))->getJson('/api/chess/blocks')->assertOk();
});

it('answers the internal arena list with only open arenas starting within ten minutes', function (): void {
    $soon = chessArena(['title' => 'running', 'starts_at' => now()->subMinutes(5), 'ends_at' => now()->addMinutes(30)]);
    chessArena(['title' => 'cancelled', 'cancelled_at' => now()]);
    chessArena(['title' => 'ended', 'starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
    chessArena(['title' => 'far', 'starts_at' => now()->addMinutes(11), 'ends_at' => now()->addHour()]);
    $near = chessArena(['title' => 'near', 'starts_at' => now()->addMinutes(9), 'ends_at' => now()->addHour()]);

    $response = $this->getJson('/api/chess/internal/arenas', chessInternalHeaders())->assertOk();

    expect(array_column($response->json('arenas'), 'id'))->toBe([$soon->public_id, $near->public_id])
        ->and(array_keys($response->json('arenas.0')))->toBe(['id', 'title', 'time_control', 'starts_at', 'ends_at']);
});

it('answers the internal standings like the contract and 404 for an unknown arena', function (): void {
    chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
    $arena = chessArena(['public_id' => '5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f']);
    $contract = chessContract()['result_request'];

    chessStore([...$contract, 'ended_at' => now()->getTimestampMs(), 'started_at' => now()->subMinutes(5)->getTimestampMs()]);

    $this->getJson('/api/chess/internal/arenas/'.$arena->public_id.'/standings', chessInternalHeaders())
        ->assertOk()
        ->assertExactJson(chessContract()['standings_response']);
    $this->getJson('/api/chess/internal/arenas/'.\Illuminate\Support\Str::uuid().'/standings', chessInternalHeaders())->assertNotFound();
});

it('stores a result over the internal route and answers the contract shape, then a duplicate', function (): void {
    chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
    $payload = chessResultPayload();

    $first = $this->postJson('/api/chess/internal/results', $payload, chessInternalHeaders())->assertOk();
    $second = $this->postJson('/api/chess/internal/results', $payload, chessInternalHeaders())->assertOk();

    expect(array_keys($first->json()))->toBe(['ok', 'duplicate', 'note', 'ratings', 'arena'])
        ->and($first->json('duplicate'))->toBeFalse()
        ->and($second->json('duplicate'))->toBeTrue()
        ->and($first->json('ratings.white'))->toBe(['before' => 1000, 'after' => 1162, 'delta' => 162, 'games' => 1]);
});

it('refuses a malformed result with 422 json and writes nothing', function (string $field, mixed $value): void {
    chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');

    $response = $this->postJson('/api/chess/internal/results', chessResultPayload([$field => $value]), chessInternalHeaders());

    $response->assertUnprocessable()->assertJsonPath('ok', false);
    expect(ChessGame::query()->count())->toBe(0);
})->with([
    'bad move token' => ['moves', ['e2e4', 'zz99']],
    'ply count mismatch' => ['moves', ['e2e4', 'e7e5']],
    'unknown reason' => ['reason', 'because'],
    'unknown mode' => ['mode', 'tournament'],
    'friend game marked rated' => ['mode', 'friend'],
    'class mismatch' => ['rating_class', 'rapid'],
    'same account twice' => ['black_user_id', 11],
    'arena id on a quick game' => ['arena_id', '5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f'],
    'unknown arena on an arena game' => ['mode', 'arena'],
    'bad id' => ['id', 'not-a-uuid'],
]);
