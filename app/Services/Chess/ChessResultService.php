<?php

namespace App\Services\Chess;

use App\Models\ChessArena;
use App\Models\ChessGame;
use App\Models\ChessRating;
use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class ChessResultService
{
    public function __construct(
        private readonly ChessArenaService $arenas,
        private readonly DailyAnalyticsService $analytics,
    ) {}

    /**
     * @param  array<string, mixed>  $game
     * @return array<string, mixed>
     */
    public function store(array $game): array
    {
        $publicId = (string) $game['id'];

        $existing = ChessGame::query()->where('public_id', $publicId)->first();

        if ($existing !== null) {
            return $this->duplicate($existing);
        }

        try {
            [$stored, $arena, $response] = DB::transaction(fn (): array => $this->persist($game), attempts: 5);
        } catch (UniqueConstraintViolationException $e) {
            $existing = ChessGame::query()->where('public_id', $publicId)->first();

            if ($existing === null) {
                throw $e;
            }

            return $this->duplicate($existing);
        }

        if ($stored->result !== 'aborted') {
            try {
                $this->analytics->recordGamePlay(DailyAnalyticsService::CONTEXT_FREE_GAME, 'chess');
            } catch (Throwable $e) {
                report($e);
            }
        }

        if ($arena !== null) {
            $response['arena'] = $this->arenaRows($arena, $stored->white_user_id, $stored->black_user_id);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $game
     * @return array{0: ChessGame, 1: ChessArena|null, 2: array<string, mixed>}
     */
    private function persist(array $game): array
    {
        $aborted = $game['result'] === 'aborted';
        $arenaQuery = ($game['arena_id'] ?? null) === null
            ? null
            : ChessArena::query()->where('public_id', (string) $game['arena_id']);
        $arena = $arenaQuery !== null && ! $aborted ? (clone $arenaQuery)->lockForUpdate()->first() : null;

        $live = $this->liveUserIds([$game['white_user_id'] ?? null, $game['black_user_id'] ?? null]);
        $whiteId = $this->liveId($game['white_user_id'] ?? null, $live);
        $blackId = $this->liveId($game['black_user_id'] ?? null, $live);

        if ($aborted && $arenaQuery !== null) {
            $arena = $arenaQuery->first();
        }

        $control = (array) config('chess.controls.'.$game['control'], []);

        $stored = ChessGame::query()->create([
            'public_id' => (string) $game['id'],
            'mode' => (string) $game['mode'],
            'rated' => (bool) $game['rated'],
            'rating_class' => $game['rating_class'] ?? null,
            'time_initial' => $control['initial'] ?? null,
            'time_increment' => $control['increment'] ?? null,
            'white_user_id' => $whiteId,
            'black_user_id' => $blackId,
            'result' => (string) $game['result'],
            'reason' => (string) $game['reason'],
            'moves' => implode(' ', (array) $game['moves']),
            'ply_count' => (int) $game['ply_count'],
            'chess_arena_id' => $arena?->getKey(),
            'started_at' => $this->time($game['started_at'] ?? null),
            'ended_at' => $this->time($game['ended_at']),
        ]);

        $note = null;
        $ratings = ['white' => null, 'black' => null];

        if ($stored->rated && ! $aborted) {
            [$note, $ratings] = $this->rate($stored, $whiteId, $blackId);
            $stored->forceFill(['rating_note' => $note])->save();
        }

        $counted = null;

        if ($arena !== null && ! $aborted) {
            $userIds = array_values(array_filter([$whiteId, $blackId]));

            if ($userIds !== []) {
                $this->arenas->recompute($arena, $userIds);
            }

            if ($arena->finalized_at !== null) {
                $this->arenas->finalizeRanks($arena);
            }

            $counted = $arena;
        }

        return [$stored, $counted, [
            'ok' => true,
            'duplicate' => false,
            'note' => $note,
            'ratings' => $ratings,
            'arena' => ['white' => null, 'black' => null],
        ]];
    }

    /**
     * @return array{0: string|null, 1: array{white: array<string, int>|null, black: array<string, int>|null}}
     */
    private function rate(ChessGame $game, ?int $whiteId, ?int $blackId): array
    {
        $none = ['white' => null, 'black' => null];

        if ($whiteId === null || $blackId === null) {
            return ['opponent_deleted', $none];
        }

        $class = (string) $game->rating_class;
        $ids = [$whiteId, $blackId];
        sort($ids);

        foreach ($ids as $id) {
            DB::table('chess_ratings')->insertOrIgnore([
                'user_id' => $id,
                'rating_class' => $class,
                'rating' => (float) config('chess.rating.start'),
                'deviation' => (float) config('chess.rating.start_deviation'),
                'volatility' => (float) config('chess.rating.start_volatility'),
            ]);
        }

        $rows = ChessRating::query()
            ->where('rating_class', $class)
            ->whereIn('user_id', $ids)
            ->orderBy('user_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('user_id');

        $white = $rows->get($whiteId);
        $black = $rows->get($blackId);
        $whiteBefore = (int) round($white->rating);
        $blackBefore = (int) round($black->rating);

        $note = null;

        if ($game->ply_count < (int) config('chess.min_rated_plies')) {
            $note = 'too_short';
        } elseif ($this->pairGames($game, $whiteId, $blackId) >= (int) config('chess.pair_limit')) {
            $note = 'pair_limit';
        }

        if ($note === null) {
            $whiteScore = match ($game->result) {
                'white' => 1.0,
                'black' => 0.0,
                default => 0.5,
            };
            $glicko = new Glicko2((float) config('chess.rating.tau'), (float) config('chess.rating.min_deviation'));
            $whiteNew = $glicko->update($white->rating, $white->deviation, $white->volatility, [[$black->rating, $black->deviation, $whiteScore]]);
            $blackNew = $glicko->update($black->rating, $black->deviation, $black->volatility, [[$white->rating, $white->deviation, 1.0 - $whiteScore]]);

            $this->apply($white, $whiteNew, $whiteScore, $game);
            $this->apply($black, $blackNew, 1.0 - $whiteScore, $game);
        }

        $whiteAfter = (int) round($white->rating);
        $blackAfter = (int) round($black->rating);

        $game->forceFill([
            'white_rating_before' => $whiteBefore,
            'white_rating_after' => $whiteAfter,
            'black_rating_before' => $blackBefore,
            'black_rating_after' => $blackAfter,
        ])->save();

        return [$note, [
            'white' => $this->ratingPayload($whiteBefore, $whiteAfter, (int) $white->games),
            'black' => $this->ratingPayload($blackBefore, $blackAfter, (int) $black->games),
        ]];
    }

    /**
     * @param  array{rating: float, deviation: float, volatility: float}  $next
     */
    private function apply(ChessRating $row, array $next, float $score, ChessGame $game): void
    {
        $rounded = (int) round($next['rating']);

        $row->forceFill([
            'rating' => $next['rating'],
            'deviation' => $next['deviation'],
            'volatility' => $next['volatility'],
            'games' => $row->games + 1,
            'wins' => $row->wins + ($score === 1.0 ? 1 : 0),
            'draws' => $row->draws + ($score === 0.5 ? 1 : 0),
            'losses' => $row->losses + ($score === 0.0 ? 1 : 0),
            'peak' => max((int) $row->peak, $rounded),
            'last_played_at' => $game->ended_at,
        ])->save();
    }

    private function pairGames(ChessGame $game, int $whiteId, int $blackId): int
    {
        $ended = $game->ended_at;

        return ChessGame::query()
            ->whereKeyNot($game->getKey())
            ->where('rated', true)
            ->where('rating_class', $game->rating_class)
            ->where('result', '!=', 'aborted')
            ->where(function ($query) use ($whiteId, $blackId): void {
                $query->where(fn ($a) => $a->where('white_user_id', $whiteId)->where('black_user_id', $blackId))
                    ->orWhere(fn ($b) => $b->where('white_user_id', $blackId)->where('black_user_id', $whiteId));
            })
            ->where('ended_at', '>=', $ended->copy()->subHours((int) config('chess.rating.pair_window_hours')))
            ->where('ended_at', '<=', $ended)
            ->count();
    }

    /**
     * @return array{before: int, after: int, delta: int, games: int}
     */
    private function ratingPayload(int $before, int $after, int $games): array
    {
        return ['before' => $before, 'after' => $after, 'delta' => $after - $before, 'games' => $games];
    }

    /**
     * @return array{white: array<string, mixed>|null, black: array<string, mixed>|null}
     */
    private function arenaRows(ChessArena $arena, ?int $whiteId, ?int $blackId): array
    {
        $byUser = [];

        foreach ($this->arenas->standings($arena) as $row) {
            $byUser[$row['user_id']] = $row;
        }

        return [
            'white' => $whiteId !== null ? ($byUser[$whiteId] ?? null) : null,
            'black' => $blackId !== null ? ($byUser[$blackId] ?? null) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function duplicate(ChessGame $game): array
    {
        $ratings = ['white' => null, 'black' => null];

        if ($game->rated && $game->white_rating_before !== null && $game->black_rating_before !== null) {
            $games = ChessRating::query()
                ->where('rating_class', $game->rating_class)
                ->whereIn('user_id', array_filter([$game->white_user_id, $game->black_user_id]))
                ->pluck('games', 'user_id');

            $ratings = [
                'white' => $this->ratingPayload($game->white_rating_before, $game->white_rating_after, (int) ($games[$game->white_user_id] ?? 0)),
                'black' => $this->ratingPayload($game->black_rating_before, $game->black_rating_after, (int) ($games[$game->black_user_id] ?? 0)),
            ];
        }

        $arenaRows = ['white' => null, 'black' => null];

        if ($game->chess_arena_id !== null && $game->result !== 'aborted') {
            $arena = ChessArena::query()->find($game->chess_arena_id);

            if ($arena !== null) {
                $arenaRows = $this->arenaRows($arena, $game->white_user_id, $game->black_user_id);
            }
        }

        return [
            'ok' => true,
            'duplicate' => true,
            'note' => $game->rating_note,
            'ratings' => $ratings,
            'arena' => $arenaRows,
        ];
    }

    /**
     * @param  list<mixed>  $ids
     * @return list<int>
     */
    private function liveUserIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        return array_values(DB::table('users')
            ->whereIn('id', $ids)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->sharedLock()
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * @param  list<int>  $live
     */
    private function liveId(mixed $id, array $live): ?int
    {
        $id = (int) $id;

        return in_array($id, $live, true) ? $id : null;
    }

    private function time(mixed $milliseconds): ?Carbon
    {
        if ($milliseconds === null) {
            return null;
        }

        return Carbon::createFromTimestampMs((int) $milliseconds, (string) config('app.timezone'));
    }
}
