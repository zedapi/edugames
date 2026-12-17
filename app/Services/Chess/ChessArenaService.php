<?php

namespace App\Services\Chess;

use App\Models\ChessArena;
use App\Models\ChessArenaPlayer;
use App\Models\ChessGame;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ChessArenaService
{
    private const GAME_COLUMNS = ['id', 'white_user_id', 'black_user_id', 'result', 'ply_count', 'ended_at', 'white_rating_before', 'black_rating_before'];

    /**
     * @param  Collection<int, ChessGame>  $games  every non-aborted game of the arena, in ended_at, id order
     * @return array<int, array{points: int, games: int, wins: int, draws: int, losses: int, streak: int, performance: int|null, last: list<float>}>
     */
    public function tally(ChessArena $arena, Collection $games, ?array $userIds = null): array
    {
        $until = $arena->countsUntil();
        $minDrawPlies = (int) config('chess.arena_min_draw_plies');
        /** @var array<int, array{points: int, games: int, wins: int, draws: int, losses: int, streak: int, performance: int|null, last: list<float>}> $table */
        $table = [];
        $opponentRatings = [];

        foreach ($games as $game) {
            if ($game->result === 'aborted' || $game->ended_at === null || $game->ended_at->gt($until)) {
                continue;
            }

            foreach (['white' => 'black', 'black' => 'white'] as $side => $other) {
                $userId = (int) $game->{$side.'_user_id'};

                if ($userId < 1 || ($userIds !== null && ! in_array($userId, $userIds, true))) {
                    continue;
                }

                $table[$userId] ??= [
                    'points' => 0, 'games' => 0, 'wins' => 0, 'draws' => 0, 'losses' => 0,
                    'streak' => 0, 'performance' => null, 'last' => [],
                ];
                $row = &$table[$userId];

                $row['games']++;
                $doubled = $row['streak'] >= 2;

                if ($game->result === $side) {
                    $row['wins']++;
                    $row['points'] += $doubled ? 4 : 2;
                    $row['streak']++;
                    $row['last'][] = 1.0;
                } elseif ($game->result === 'draw') {
                    $row['draws']++;
                    $row['streak'] = 0;
                    $row['points'] += $game->ply_count < $minDrawPlies ? 0 : ($doubled ? 2 : 1);
                    $row['last'][] = 0.5;
                } else {
                    $row['losses']++;
                    $row['streak'] = 0;
                    $row['last'][] = 0.0;
                }

                $opponentBefore = $game->{$other.'_rating_before'};

                if ($opponentBefore !== null) {
                    $opponentRatings[$userId][] = (int) $opponentBefore;
                }

                unset($row);
            }
        }

        foreach ($table as $userId => &$row) {
            $ratings = $opponentRatings[$userId] ?? [];

            $row['performance'] = $ratings === [] || $row['games'] < 1
                ? null
                : (int) round(array_sum($ratings) / count($ratings) + 400 * ($row['wins'] - $row['losses']) / $row['games']);
            $row['last'] = array_slice($row['last'], -5);
        }

        unset($row);

        return $table;
    }

    /**
     * @param  list<int>  $userIds
     * @return Collection<int, ChessGame>
     */
    public function lockedGames(ChessArena $arena, array $userIds): Collection
    {
        return ChessGame::query()
            ->where('chess_arena_id', $arena->getKey())
            ->where('result', '!=', 'aborted')
            ->where(fn ($query) => $query->whereIn('white_user_id', $userIds)->orWhereIn('black_user_id', $userIds))
            ->orderBy('ended_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(self::GAME_COLUMNS);
    }

    /**
     * @param  list<int>  $userIds
     */
    public function recompute(ChessArena $arena, array $userIds): void
    {
        sort($userIds);

        foreach ($userIds as $userId) {
            DB::table('chess_arena_players')->insertOrIgnore([
                'chess_arena_id' => $arena->getKey(),
                'user_id' => $userId,
            ]);
        }

        $games = $this->lockedGames($arena, $userIds);
        $table = $this->tally($arena, $games, $userIds);

        foreach ($userIds as $userId) {
            $row = $table[$userId] ?? ['points' => 0, 'games' => 0, 'wins' => 0, 'draws' => 0, 'losses' => 0, 'streak' => 0, 'performance' => null];

            ChessArenaPlayer::query()
                ->where('chess_arena_id', $arena->getKey())
                ->where('user_id', $userId)
                ->update([
                    'points' => $row['points'],
                    'games' => $row['games'],
                    'wins' => $row['wins'],
                    'draws' => $row['draws'],
                    'losses' => $row['losses'],
                    'streak' => $row['streak'],
                    'performance' => $row['performance'],
                ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function standings(ChessArena $arena, ?int $limit = null, ?int $keepUserId = null): array
    {
        $players = ChessArenaPlayer::query()
            ->join('users', 'users.id', '=', 'chess_arena_players.user_id')
            ->whereNull('users.deleted_at')
            ->where('chess_arena_players.chess_arena_id', $arena->getKey())
            ->get(['chess_arena_players.*', 'users.username'])
            ->all();

        usort($players, $this->compare(...));

        $games = ChessGame::query()
            ->where('chess_arena_id', $arena->getKey())
            ->where('result', '!=', 'aborted')
            ->orderBy('ended_at')
            ->orderBy('id')
            ->get(self::GAME_COLUMNS);
        $last = array_map(static fn (array $row): array => $row['last'], $this->tally($arena, $games));

        $rows = [];

        foreach ($players as $index => $player) {
            $rows[] = $this->row($player, $index + 1, $last[$player->user_id] ?? []);
        }

        if ($limit === null || count($rows) <= $limit) {
            return $rows;
        }

        $visible = array_slice($rows, 0, $limit);

        if ($keepUserId !== null) {
            foreach (array_slice($rows, $limit) as $row) {
                if ($row['user_id'] === $keepUserId) {
                    $visible[] = $row;
                }
            }
        }

        return $visible;
    }

    /**
     * @param  list<float>  $last
     * @return array<string, mixed>
     */
    public function row(ChessArenaPlayer $player, int $rank, array $last): array
    {
        return [
            'user_id' => (int) $player->user_id,
            'pid' => ChessIdentity::pid($player->user_id),
            'handle' => ChessIdentity::handle((int) $player->user_id, $player->getAttribute('username')),
            'rank' => $rank,
            'points' => (int) $player->points,
            'games' => (int) $player->games,
            'wins' => (int) $player->wins,
            'draws' => (int) $player->draws,
            'losses' => (int) $player->losses,
            'streak' => (int) $player->streak,
            'performance' => $player->performance === null ? null : (int) $player->performance,
            'last' => array_map(static fn (float $value): int|float => $value === 1.0 ? 1 : ($value === 0.0 ? 0 : 0.5), $last),
        ];
    }

    public function finalizeRanks(ChessArena $arena): void
    {
        DB::transaction(function () use ($arena): void {
            $players = ChessArenaPlayer::query()
                ->where('chess_arena_id', $arena->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->all();

            usort($players, $this->compare(...));

            foreach ($players as $index => $player) {
                if ($player->final_rank !== $index + 1) {
                    $player->forceFill(['final_rank' => $index + 1])->save();
                }
            }
        });
    }

    public function finalizeDue(?Carbon $now = null): int
    {
        $now ??= now();
        $delay = (int) config('chess.arena.finalize_delay_minutes');
        $done = 0;

        ChessArena::query()
            ->whereNull('finalized_at')
            ->where(function ($query) use ($now, $delay): void {
                $query->where(fn ($open) => $open
                    ->whereNull('cancelled_at')
                    ->where('ends_at', '<=', $now->copy()->subMinutes($delay)))
                    ->orWhere(fn ($cancelled) => $cancelled
                        ->whereNotNull('cancelled_at')
                        ->where('cancelled_at', '<=', $now->copy()->subMinutes($delay)));
            })
            ->orderBy('id')
            ->each(function (ChessArena $arena) use (&$done, $now): void {
                DB::transaction(function () use ($arena, $now): void {
                    ChessArena::query()->whereKey($arena->getKey())->lockForUpdate()->first();
                    $this->finalizeRanks($arena);

                    ChessArena::query()
                        ->whereKey($arena->getKey())
                        ->whereNull('finalized_at')
                        ->update(['finalized_at' => $now]);
                });

                $done++;
            });

        return $done;
    }

    private function compare(ChessArenaPlayer $a, ChessArenaPlayer $b): int
    {
        return [$b->points, $b->performance ?? PHP_INT_MIN, $a->games, $a->user_id]
            <=> [$a->points, $a->performance ?? PHP_INT_MIN, $b->games, $b->user_id];
    }
}
