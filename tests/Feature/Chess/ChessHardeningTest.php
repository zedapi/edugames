<?php

require_once __DIR__.'/Support.php';

use App\Models\ChessArenaPlayer;
use App\Models\ChessBlock;
use App\Models\ChessRating;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Chess\ChessArenaService;
use App\Services\Chess\ChessRatingService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    chessEnable();
    $analytics = Mockery::mock(DailyAnalyticsService::class);
    $analytics->shouldReceive('recordGamePlay')->byDefault();
    app()->instance(DailyAnalyticsService::class, $analytics);
    chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
});

function chessLockedStatements(callable $run): array
{
    $connection = DB::connection();
    $original = $connection->getQueryGrammar();
    $statements = [];

    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return $value === true ? ' /* for update */' : ($value === false ? ' /* lock in share mode */' : '');
        }
    });

    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    try {
        $run();
    } finally {
        $connection->setQueryGrammar($original);
    }

    return $statements;
}

function chessFirstIndex(array $statements, string $needle, int $from = 0): int
{
    foreach ($statements as $index => $sql) {
        if ($index >= $from && str_contains($sql, $needle)) {
            return $index;
        }
    }

    return -1;
}

it('opens the result transaction with the arena lock and the user locks, before the insert and the rating locks', function (): void {
    $arena = chessArena();

    $statements = chessLockedStatements(fn () => chessStore(['mode' => 'arena', 'arena_id' => $arena->public_id, 'ended_at' => now()->getTimestampMs()]));

    $arenaLock = chessFirstIndex($statements, 'from "chess_arenas"');
    $usersLock = chessFirstIndex($statements, 'from "users"');
    $gameInsert = chessFirstIndex($statements, 'insert into "chess_games"');
    $ratingInsert = chessFirstIndex($statements, 'into "chess_ratings"');
    $ratingLock = chessFirstIndex($statements, 'from "chess_ratings"');
    $pairCount = chessFirstIndex($statements, 'count(*)', $ratingLock);
    $arenaPlayers = chessFirstIndex($statements, 'into "chess_arena_players"');

    expect($statements[0])->toContain('"public_id"')->toContain('from "chess_games"')
        ->and($arenaLock)->toBe(1)
        ->and($statements[$arenaLock])->toContain('/* for update */')
        ->and($statements[$usersLock])->toContain('/* lock in share mode */')->toContain('order by "id" asc')
        ->and($statements[$ratingLock])->toContain('/* for update */')
        ->and([$arenaLock, $usersLock, $gameInsert, $ratingInsert, $ratingLock, $pairCount, $arenaPlayers])->toBe(
            collect([$arenaLock, $usersLock, $gameInsert, $ratingInsert, $ratingLock, $pairCount, $arenaPlayers])->sort()->values()->all(),
        )
        ->and(min($usersLock, $gameInsert, $ratingInsert, $ratingLock, $pairCount, $arenaPlayers))->toBeGreaterThan($arenaLock)
        ->and($gameInsert)->toBe($usersLock + 1);
});

it('reads no row of a rated non-arena result before the user locks', function (): void {
    $statements = chessLockedStatements(fn () => chessStore());

    expect(chessFirstIndex($statements, 'from "users"'))->toBe(1)
        ->and($statements[1])->toContain('/* lock in share mode */')
        ->and(chessFirstIndex($statements, 'insert into "chess_games"'))->toBe(2);
});

it('gives a game of a user erased before the lock no side and no rating', function (): void {
    User::query()->find(12)->delete();

    $answer = chessStore();

    expect($answer['note'])->toBe('opponent_deleted')
        ->and(ChessRating::query()->count())->toBe(0);
});

it('writes final ranks for a player whose only arena game ended after the arena was finalized', function (): void {
    chessUser(13, 'third');
    chessUser(14, 'fourth');
    $arena = chessArena(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);

    chessStore([
        'mode' => 'arena', 'arena_id' => $arena->public_id, 'white_user_id' => 11, 'black_user_id' => 12,
        'result' => 'white', 'ply_count' => 30, 'ended_at' => now()->subMinutes(70)->getTimestampMs(),
    ]);
    expect(app(ChessArenaService::class)->finalizeDue())->toBe(1);

    chessStore([
        'id' => (string) Str::uuid(), 'mode' => 'arena', 'arena_id' => $arena->public_id, 'white_user_id' => 13, 'black_user_id' => 14,
        'result' => 'white', 'ply_count' => 30, 'ended_at' => now()->subMinutes(5)->getTimestampMs(),
    ]);

    $ranks = ChessArenaPlayer::query()->orderBy('user_id')->pluck('final_rank', 'user_id')->all();

    expect($ranks)->toHaveKeys([11, 12, 13, 14])
        ->and(array_filter($ranks, fn ($rank) => $rank === null))->toBe([])
        ->and(ChessArenaPlayer::query()->where('user_id', 13)->value('points'))->toBe(0);
});

it('repairs a chess table that lost its unique key', function (): void {
    Schema::table('chess_games', fn ($table) => $table->dropUnique('chess_games_public_id_unique'));
    Schema::table('chess_blocks', fn ($table) => $table->dropUnique('chess_blocks_pair_unique'));

    expect(Schema::hasIndex('chess_games', 'chess_games_public_id_unique', 'unique'))->toBeFalse();

    (require base_path('database/migrations/2026_12_16_100000_create_chess_tables.php'))->up();

    expect(Schema::hasIndex('chess_games', 'chess_games_public_id_unique', 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('chess_blocks', 'chess_blocks_pair_unique', 'unique'))->toBeTrue();
});

it('lists the real handle of a blocked account only when the two shared a stored game', function (): void {
    chessUser(13, 'never.met');
    chessStore();
    $user = User::query()->find(11);

    $this->actingAs($user)->postJson('/api/chess/blocks/100012')->assertOk();
    $this->actingAs($user)->postJson('/api/chess/blocks/100013')->assertOk();

    $this->actingAs($user)->getJson('/api/chess/blocks')->assertOk()->assertExactJson([
        'ok' => true,
        'blocked' => [
            ['pid' => '100012', 'handle' => 'jasur_07'],
            ['pid' => '100013', 'handle' => 'user-100013'],
        ],
    ]);
    expect(ChessBlock::query()->count())->toBe(2);
});

it('lists the real handle when the blocked account played as white against the blocker', function (): void {
    chessStore(['white_user_id' => 12, 'black_user_id' => 11]);

    $this->actingAs(User::query()->find(11))->postJson('/api/chess/blocks/100012')->assertOk();

    $this->actingAs(User::query()->find(11))->getJson('/api/chess/blocks')->assertExactJson([
        'ok' => true,
        'blocked' => [['pid' => '100012', 'handle' => 'jasur_07']],
    ]);
});

it('leaves accounts soft-deleted by an administrator out of ratings, hub board, standings and the arena page', function (): void {
    config()->set('chess.provisional_games', 0);
    $arena = chessArena();

    foreach ([11, 12] as $id) {
        ChessRating::query()->create(['user_id' => $id, 'rating_class' => 'rapid', 'rating' => 1500 + $id, 'deviation' => 80, 'volatility' => 0.06, 'games' => 9]);
        ChessArenaPlayer::query()->create(['chess_arena_id' => $arena->getKey(), 'user_id' => $id, 'points' => 4, 'games' => 2]);
    }

    User::query()->find(12)->delete();

    $ratings = app(ChessRatingService::class);

    expect(array_column($ratings->board('rapid', null)['rows'], 'handle'))->toBe(['malika.sh'])
        ->and(array_column($ratings->top('rapid', 5), 'handle'))->toBe(['malika.sh'])
        ->and($ratings->position('rapid', 12))->toBeNull()
        ->and(array_column(app(ChessArenaService::class)->standings($arena), 'handle'))->toBe(['malika.sh']);
});
