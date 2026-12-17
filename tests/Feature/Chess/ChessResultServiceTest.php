<?php

require_once __DIR__.'/Support.php';

use App\Models\ChessArena;
use App\Models\ChessArenaPlayer;
use App\Models\ChessGame;
use App\Models\ChessRating;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Chess\ChessArenaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    chessEnable();
    $this->analytics = Mockery::mock(DailyAnalyticsService::class);
    $this->analytics->shouldReceive('recordGamePlay')->byDefault();
    app()->instance(DailyAnalyticsService::class, $this->analytics);
    chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
});

it('moves a fresh rated pair by plus and minus 162 and answers like the contract', function (): void {
    $arena = ChessArena::query()->create([
        'public_id' => '5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f',
        'title' => 'Juma arenasi',
        'time_control' => '5+3',
        'starts_at' => Carbon::createFromTimestampMs(1797433200000, config('app.timezone')),
        'ends_at' => Carbon::createFromTimestampMs(1797436800000, config('app.timezone')),
    ]);

    $contract = chessContract();
    $answer = app(App\Services\Chess\ChessResultService::class)->store($contract['result_request']);

    expect($answer)->toBe($contract['result_response']);
    expect(ChessGame::query()->count())->toBe(1);
    expect(ChessGame::query()->first()->moveList())->toBe($contract['result_request']['moves']);
    expect($arena->fresh()->players()->count())->toBe(2);
});

it('applies the same ratings whichever player is stored as white', function (): void {
    $sequence = [['white', 14], ['draw', 20], ['black', 16]];

    foreach ($sequence as $index => [$result, $plies]) {
        chessStore(['id' => (string) Str::uuid(), 'result' => $result, 'ply_count' => $plies, 'ended_at' => 1797434300000 + $index * 1000]);
    }

    $direct = ChessRating::query()->orderBy('user_id')->pluck('rating', 'user_id')->map(fn ($r) => round($r, 6))->all();

    ChessRating::query()->delete();
    ChessGame::query()->delete();

    $mirror = ['white' => 'black', 'black' => 'white', 'draw' => 'draw'];

    foreach ($sequence as $index => [$result, $plies]) {
        chessStore([
            'id' => (string) Str::uuid(),
            'white_user_id' => 12,
            'black_user_id' => 11,
            'result' => $mirror[$result],
            'ply_count' => $plies,
            'ended_at' => 1797434300000 + $index * 1000,
        ]);
    }

    $swapped = ChessRating::query()->orderBy('user_id')->pluck('rating', 'user_id')->map(fn ($r) => round($r, 6))->all();

    expect($swapped)->toBe($direct);
});

it('stores the same result posted twice once and answers the second as a duplicate', function (): void {
    $payload = chessResultPayload();

    $first = app(App\Services\Chess\ChessResultService::class)->store($payload);
    $second = app(App\Services\Chess\ChessResultService::class)->store($payload);

    expect($first['duplicate'])->toBeFalse()
        ->and($second['duplicate'])->toBeTrue()
        ->and($second['ratings'])->toBe($first['ratings'])
        ->and(ChessGame::query()->count())->toBe(1)
        ->and(ChessRating::query()->where('user_id', 11)->value('games'))->toBe(1);
    $this->analytics->shouldHaveReceived('recordGamePlay')->once();
});

it('answers a unique violation on the public id as a duplicate and changes nothing twice', function (): void {
    $payload = chessResultPayload();
    $first = app(App\Services\Chess\ChessResultService::class)->store($payload);
    $ratingBefore = ChessRating::query()->where('user_id', 11)->value('rating');

    $hidden = 0;
    ChessGame::addGlobalScope('hide-first-lookup', function ($query) use (&$hidden): void {
        if ($hidden++ === 0) {
            $query->whereRaw('1 = 0');
        }
    });

    $second = app(App\Services\Chess\ChessResultService::class)->store($payload);

    expect($second['duplicate'])->toBeTrue()
        ->and($second['ratings'])->toBe($first['ratings'])
        ->and(ChessGame::query()->count())->toBe(1)
        ->and(ChessRating::query()->where('user_id', 11)->value('rating'))->toBe($ratingBefore);
});

it('moves nothing and says too_short for a nine ply game', function (): void {
    $answer = chessStore(['ply_count' => 9]);

    expect($answer['note'])->toBe('too_short')
        ->and($answer['ratings']['white'])->toBe(['before' => 1000, 'after' => 1000, 'delta' => 0, 'games' => 0])
        ->and(ChessRating::query()->where('user_id', 11)->value('games'))->toBe(0)
        ->and(ChessGame::query()->first()->rating_note)->toBe('too_short');
});

it('rates the tenth ply and refuses the sixth rated game of a pair inside 24 hours', function (): void {
    foreach (range(1, 5) as $i) {
        $answer = chessStore(['ply_count' => $i === 1 ? 10 : 12, 'ended_at' => 1797434300000 + $i * 60000]);
        expect($answer['note'])->toBeNull();
    }

    $sixth = chessStore(['ended_at' => 1797434300000 + 6 * 60000]);

    expect($sixth['note'])->toBe('pair_limit')
        ->and($sixth['ratings']['black']['delta'])->toBe(0)
        ->and(ChessRating::query()->where('user_id', 11)->value('games'))->toBe(5)
        ->and(ChessGame::query()->count())->toBe(6);
});

it('counts a pair_limit game and a too_short game toward the pair limit', function (): void {
    foreach (range(1, 3) as $i) {
        chessStore(['ended_at' => 1797434300000 + $i * 60000]);
    }
    chessStore(['ply_count' => 4, 'ended_at' => 1797434300000 + 4 * 60000]);
    chessStore(['ply_count' => 4, 'ended_at' => 1797434300000 + 5 * 60000]);

    expect(chessStore(['ended_at' => 1797434300000 + 6 * 60000])['note'])->toBe('pair_limit');
});

it('does not count the pair games older than 24 hours', function (): void {
    foreach (range(1, 5) as $i) {
        chessStore(['ended_at' => 1797434300000 + $i * 60000]);
    }

    $later = chessStore(['ended_at' => 1797434300000 + 25 * 3600 * 1000]);

    expect($later['note'])->toBeNull();
});

it('stores an aborted game without touching ratings or recording a play', function (): void {
    $answer = chessStore(['result' => 'aborted', 'reason' => 'aborted', 'ply_count' => 1, 'moves' => ['e2e4']]);

    expect($answer['ratings'])->toBe(['white' => null, 'black' => null])
        ->and(ChessRating::query()->count())->toBe(0)
        ->and(ChessGame::query()->count())->toBe(1);
    $this->analytics->shouldNotHaveReceived('recordGamePlay');
});

it('never rates an unrated friend game', function (): void {
    $answer = chessStore(['mode' => 'friend', 'rated' => false, 'rating_class' => null]);

    expect($answer['ratings'])->toBe(['white' => null, 'black' => null])
        ->and(ChessRating::query()->count())->toBe(0);
});

it('stores a deleted opponent as null, keeps the win and recreates no erased row', function (): void {
    User::query()->findOrFail(12)->delete();
    $arena = chessArena();

    $answer = chessStore(['mode' => 'arena', 'arena_id' => $arena->public_id, 'ended_at' => now()->getTimestampMs()]);

    $game = ChessGame::query()->first();

    expect($answer['note'])->toBe('opponent_deleted')
        ->and($answer['ratings'])->toBe(['white' => null, 'black' => null])
        ->and($game->white_user_id)->toBe(11)
        ->and($game->black_user_id)->toBeNull()
        ->and($game->result)->toBe('white')
        ->and(ChessRating::query()->where('user_id', 12)->exists())->toBeFalse()
        ->and(ChessRating::query()->where('user_id', 11)->exists())->toBeFalse()
        ->and(ChessArenaPlayer::query()->where('user_id', 12)->exists())->toBeFalse()
        ->and(ChessArenaPlayer::query()->where('user_id', 11)->value('points'))->toBe(2)
        ->and($answer['arena']['black'])->toBeNull();
});

it('scores win, win, win, draw, loss, win as twelve arena points', function (): void {
    $arena = chessArena(['ends_at' => now()->addHours(2)]);
    $results = ['white', 'white', 'white', 'draw', 'black', 'white'];

    foreach ($results as $index => $result) {
        chessStore([
            'mode' => 'arena',
            'arena_id' => $arena->public_id,
            'result' => $result,
            'ply_count' => 30,
            'ended_at' => now()->addMinutes($index + 1)->getTimestampMs(),
        ]);
    }

    $row = ChessArenaPlayer::query()->where('user_id', 11)->first();

    expect($row->points)->toBe(12)
        ->and($row->games)->toBe(6)
        ->and($row->wins)->toBe(4)
        ->and($row->draws)->toBe(1)
        ->and($row->losses)->toBe(1)
        ->and($row->streak)->toBe(1);
});

it('gives nothing for a draw under twenty plies and ends the streak', function (): void {
    $arena = chessArena();

    foreach ([['white', 30], ['white', 30], ['draw', 19], ['white', 30]] as $index => [$result, $plies]) {
        chessStore([
            'mode' => 'arena',
            'arena_id' => $arena->public_id,
            'result' => $result,
            'ply_count' => $plies,
            'ended_at' => now()->addMinutes($index + 1)->getTimestampMs(),
        ]);
    }

    expect(ChessArenaPlayer::query()->where('user_id', 11)->value('points'))->toBe(2 + 2 + 0 + 2)
        ->and(ChessArenaPlayer::query()->where('user_id', 12)->value('points'))->toBe(0);
});

it('does not count a game that ended after the arena but still rates it', function (): void {
    $arena = chessArena(['ends_at' => now()->addMinutes(5)]);

    chessStore(['mode' => 'arena', 'arena_id' => $arena->public_id, 'ended_at' => now()->addMinutes(6)->getTimestampMs()]);

    expect(ChessArenaPlayer::query()->where('user_id', 11)->value('points'))->toBe(0)
        ->and(ChessArenaPlayer::query()->where('user_id', 11)->value('games'))->toBe(0)
        ->and(ChessRating::query()->where('user_id', 11)->value('games'))->toBe(1);
});

it('does not count a game that ended after the arena was cancelled', function (): void {
    $arena = chessArena(['cancelled_at' => now()->addMinutes(2)]);

    chessStore(['mode' => 'arena', 'arena_id' => $arena->public_id, 'ended_at' => now()->addMinutes(3)->getTimestampMs()]);

    expect(ChessArenaPlayer::query()->where('user_id', 11)->value('points'))->toBe(0);
});

it('converges to the same arena total when a result is retried or arrives late', function (): void {
    $arena = chessArena(['ends_at' => now()->addHours(1)]);
    $late = chessResultPayload(['mode' => 'arena', 'arena_id' => $arena->public_id, 'ended_at' => now()->addMinutes(1)->getTimestampMs()]);
    $early = chessResultPayload(['mode' => 'arena', 'arena_id' => $arena->public_id, 'result' => 'black', 'ended_at' => now()->addMinutes(2)->getTimestampMs(), 'ply_count' => 30]);

    app(App\Services\Chess\ChessResultService::class)->store($early);
    app(App\Services\Chess\ChessResultService::class)->store($late);
    app(App\Services\Chess\ChessResultService::class)->store($late);

    expect(ChessArenaPlayer::query()->where('user_id', 11)->value('points'))->toBe(2)
        ->and(ChessArenaPlayer::query()->where('user_id', 12)->value('points'))->toBe(2);
});

it('rewrites every final rank when a counting result arrives after the ranks were final', function (): void {
    chessUser(13, 'third');
    $arena = chessArena([
        'starts_at' => now()->subHours(2),
        'ends_at' => now()->subHour(),
    ]);

    chessStore([
        'mode' => 'arena',
        'arena_id' => $arena->public_id,
        'white_user_id' => 11,
        'black_user_id' => 12,
        'result' => 'white',
        'ply_count' => 30,
        'ended_at' => now()->subHours(1)->subMinutes(10)->getTimestampMs(),
    ]);

    expect(app(ChessArenaService::class)->finalizeDue())->toBe(1);
    expect(ChessArenaPlayer::query()->orderBy('user_id')->pluck('final_rank', 'user_id')->all())->toBe([11 => 1, 12 => 2]);

    chessStore([
        'id' => (string) Str::uuid(),
        'mode' => 'arena',
        'arena_id' => $arena->public_id,
        'white_user_id' => 12,
        'black_user_id' => 13,
        'result' => 'white',
        'ply_count' => 30,
        'ended_at' => now()->subHours(1)->subMinutes(5)->getTimestampMs(),
    ]);
    chessStore([
        'id' => (string) Str::uuid(),
        'mode' => 'arena',
        'arena_id' => $arena->public_id,
        'white_user_id' => 12,
        'black_user_id' => 13,
        'result' => 'white',
        'ply_count' => 30,
        'ended_at' => now()->subHours(1)->subMinutes(4)->getTimestampMs(),
    ]);

    expect(ChessArenaPlayer::query()->orderBy('user_id')->pluck('final_rank', 'user_id')->all())->toBe([11 => 2, 12 => 1, 13 => 3]);
});

it('orders arena standings by points, then performance, then fewer games, then user id', function (): void {
    $arena = chessArena();

    foreach ([11, 12] as $id) {
        ChessArenaPlayer::query()->create(['chess_arena_id' => $arena->getKey(), 'user_id' => $id, 'points' => 4, 'games' => 3, 'performance' => 1200]);
    }
    chessUser(13, 'c');
    ChessArenaPlayer::query()->create(['chess_arena_id' => $arena->getKey(), 'user_id' => 13, 'points' => 4, 'games' => 2, 'performance' => 1200]);

    $rows = app(ChessArenaService::class)->standings($arena);

    expect(array_column($rows, 'user_id'))->toBe([13, 11, 12]);
});

it('records one play per stored non-aborted game', function (): void {
    chessStore();
    chessStore(['result' => 'aborted', 'reason' => 'aborted', 'ply_count' => 0, 'moves' => []]);

    $this->analytics->shouldHaveReceived('recordGamePlay')->with(DailyAnalyticsService::CONTEXT_FREE_GAME, 'chess')->once();
});
