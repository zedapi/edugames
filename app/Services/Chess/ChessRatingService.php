<?php

namespace App\Services\Chess;

use App\Models\ChessRating;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ChessRatingService
{
    public const CLASSES = ['blitz', 'rapid'];

    /**
     * @return array{blitz: array{0: int, 1: int}, rapid: array{0: int, 1: int}}
     */
    public function claimsFor(int $userId): array
    {
        $rows = ChessRating::query()
            ->where('user_id', $userId)
            ->get(['rating_class', 'rating', 'games'])
            ->keyBy('rating_class');

        $claims = [];

        foreach (self::CLASSES as $class) {
            $row = $rows->get($class);
            $claims[$class] = $row === null
                ? [(int) config('chess.rating.start'), 0]
                : [(int) round($row->rating), (int) $row->games];
        }

        return $claims;
    }

    public function league(int $rating): string
    {
        $league = 'pawn';

        foreach ((array) config('chess.leagues') as $entry) {
            if ($entry['min'] !== null && $rating >= (int) $entry['min']) {
                $league = (string) $entry['key'];
            }
        }

        return $league;
    }

    /**
     * @return array{rows: list<array<string, mixed>>, you: array<string, mixed>|null}
     */
    public function board(string $class, ?int $viewerId, ?int $limit = null): array
    {
        $limit ??= (int) config('chess.limits.leaderboard');

        $rows = $this->eligible($class)
            ->orderByDesc('chess_ratings.rating')
            ->orderByDesc('chess_ratings.games')
            ->orderBy('chess_ratings.user_id')
            ->limit($limit)
            ->get(['chess_ratings.user_id', 'chess_ratings.rating', 'chess_ratings.games', 'users.username'])
            ->values()
            ->map(fn ($row, int $index): array => [
                'rank' => $index + 1,
                'pid' => ChessIdentity::pid($row->user_id),
                'handle' => ChessIdentity::handle((int) $row->user_id, $row->username),
                'rating' => (int) round($row->rating),
                'games' => (int) $row->games,
                'league' => $this->league((int) round($row->rating)),
            ])
            ->all();

        return ['rows' => $rows, 'you' => $viewerId ? $this->position($class, $viewerId) : null];
    }

    /**
     * @return array{rank: int, rating: int, games: int, league: string}|null
     */
    public function position(string $class, int $userId): ?array
    {
        $own = $this->eligible($class)
            ->where('chess_ratings.user_id', $userId)
            ->first(['chess_ratings.user_id', 'chess_ratings.rating', 'chess_ratings.games']);

        if ($own === null) {
            return null;
        }

        $ahead = $this->eligible($class)
            ->where(function (Builder $query) use ($own): void {
                $query->where('chess_ratings.rating', '>', $own->rating)
                    ->orWhere(fn (Builder $tie) => $tie
                        ->where('chess_ratings.rating', $own->rating)
                        ->where('chess_ratings.games', '>', $own->games))
                    ->orWhere(fn (Builder $tie) => $tie
                        ->where('chess_ratings.rating', $own->rating)
                        ->where('chess_ratings.games', $own->games)
                        ->where('chess_ratings.user_id', '<', $own->user_id));
            })
            ->count();

        return [
            'rank' => $ahead + 1,
            'rating' => (int) round($own->rating),
            'games' => (int) $own->games,
            'league' => $this->league((int) round($own->rating)),
        ];
    }

    /**
     * @return list<array{rank: int, handle: string, rating: int}>
     */
    public function top(string $class, int $limit): array
    {
        return array_map(
            static fn (array $row): array => ['rank' => $row['rank'], 'handle' => $row['handle'], 'rating' => $row['rating']],
            $this->board($class, null, $limit)['rows'],
        );
    }

    private function eligible(string $class): Builder
    {
        return DB::table('chess_ratings')
            ->join('users', 'users.id', '=', 'chess_ratings.user_id')
            ->whereNull('users.deleted_at')
            ->where('users.is_ban', false)
            ->where('chess_ratings.rating_class', $class)
            ->where('chess_ratings.games', '>=', (int) config('chess.provisional_games'));
    }
}
