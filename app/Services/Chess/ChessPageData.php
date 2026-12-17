<?php

namespace App\Services\Chess;

use App\Models\ChessArena;
use App\Models\ChessGame;
use App\Models\ChessLessonProgress;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class ChessPageData
{
    public function __construct(
        private readonly ChessRatingService $ratings,
        private readonly ChessArenaService $arenas,
        private readonly ChessSocketService $socket,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function boot(string $locale, ?User $user, array $data): array
    {
        return [
            'locale' => $locale,
            'user' => $user === null ? null : [
                'pid' => ChessIdentity::pid($user->getKey()),
                'handle' => ChessIdentity::handle((int) $user->getKey(), $user->username),
                'ratings' => $this->ratings->claimsFor((int) $user->getKey()),
            ],
            'leagues' => array_values((array) config('chess.leagues')),
            'controls' => (array) config('chess.controls'),
            'socket' => $user === null ? null : $this->socket->socket(),
            'urls' => $this->urls($locale),
            'data' => $data === [] ? new \stdClass : $data,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function urls(string $locale): array
    {
        $page = fn (string $name, array $parameters = []): string => route($name, ['locale' => $locale, ...$parameters], false);
        $api = fn (string $name, array $parameters = []): string => route($name, $parameters, false);

        return [
            'hub' => $page('games.chess.hub'),
            'play' => $page('games.chess.play'),
            'bot' => $page('games.chess.bot'),
            'learn' => $page('games.chess.learn'),
            'lesson' => $page('games.chess.lesson', ['lesson' => '__ID__']),
            'arenas' => $page('games.chess.arenas'),
            'arena' => $page('games.chess.arena', ['arena' => '__ID__']),
            'ratings' => $page('games.chess.ratings'),
            'history' => $page('games.chess.history'),
            'game' => $page('games.chess.game', ['game' => '__ID__']),
            'token' => $api('api.chess.token'),
            'botGames' => $api('api.chess.bot-games'),
            'lessons' => $api('api.chess.lessons', ['lesson' => '__ID__']),
            'report' => $api('api.chess.report', ['game' => '__ID__']),
            'blocks' => $api('api.chess.blocks.index'),
            'login' => $page('login'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function hub(?User $user): array
    {
        return [
            'nextLesson' => $user === null ? null : $this->nextLesson($this->completedLessons($user)),
            'arenas' => $this->openArenas(),
            'top' => $this->ratings->top('rapid', 5),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function learn(User $user): array
    {
        return ['completed' => $this->completedLessons($user)];
    }

    /**
     * @return array<string, mixed>
     */
    public function lesson(User $user, string $slug): array
    {
        $slugs = array_values((array) config('chess.lesson_slugs'));
        $position = array_search($slug, $slugs, true);

        return [
            'slug' => $slug,
            'completed' => in_array($slug, $this->completedLessons($user), true),
            'next' => $position === false ? null : ($slugs[$position + 1] ?? null),
        ];
    }

    /**
     * @return array{running: list<array<string, mixed>>, upcoming: list<array<string, mixed>>, past: list<array<string, mixed>>}
     */
    public function arenaLists(): array
    {
        $now = now();

        $running = ChessArena::query()->withCount('players')
            ->whereNull('cancelled_at')->where('starts_at', '<=', $now)->where('ends_at', '>', $now)
            ->orderBy('ends_at')->limit(20)->get();
        $upcoming = ChessArena::query()->withCount('players')
            ->whereNull('cancelled_at')->where('starts_at', '>', $now)
            ->orderBy('starts_at')->limit(20)->get();
        $past = ChessArena::query()->withCount('players')
            ->where(fn ($query) => $query->whereNotNull('cancelled_at')->orWhere('ends_at', '<=', $now))
            ->orderByDesc('ends_at')->limit(10)->get();

        return [
            'running' => $running->map(fn (ChessArena $arena): array => $this->arenaCard($arena))->all(),
            'upcoming' => $upcoming->map(fn (ChessArena $arena): array => $this->arenaCard($arena))->all(),
            'past' => $past->map(fn (ChessArena $arena): array => $this->arenaCard($arena))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function arena(ChessArena $arena, User $user): array
    {
        $arena->loadCount('players');

        return [
            'arena' => $this->arenaCard($arena),
            'rows' => array_map(
                fn (array $row): array => array_diff_key($row, ['user_id' => true]),
                $this->arenas->standings($arena, (int) config('chess.arena.standings_limit'), (int) $user->getKey()),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function game(string $publicId, ?ChessGame $stored, User $user): array
    {
        return [
            'id' => $publicId,
            'stored' => $stored === null ? null : $this->storedGame($stored, $user),
        ];
    }

    /**
     * @return array{rapid: array<string, mixed>, blitz: array<string, mixed>}
     */
    public function boards(?User $user): array
    {
        $viewerId = $user === null ? null : (int) $user->getKey();

        return [
            'blitz' => $this->ratings->board('blitz', $viewerId),
            'rapid' => $this->ratings->board('rapid', $viewerId),
        ];
    }

    public function history(User $user): LengthAwarePaginator
    {
        $userId = (int) $user->getKey();

        return ChessGame::query()
            ->with(['white:id,username', 'black:id,username'])
            ->where(fn ($query) => $query->where('white_user_id', $userId)->orWhere('black_user_id', $userId))
            ->orderByDesc('ended_at')
            ->orderByDesc('id')
            ->paginate((int) config('chess.limits.history_per_page'), [
                'id', 'public_id', 'mode', 'rated', 'time_initial', 'time_increment', 'white_user_id', 'black_user_id',
                'result', 'reason', 'white_rating_before', 'white_rating_after', 'black_rating_before', 'black_rating_after',
                'rating_note', 'ended_at',
            ])
            ->through(fn (ChessGame $game): array => $this->historyRow($game, $userId));
    }

    /**
     * @return list<string>
     */
    public function completedLessons(User $user): array
    {
        $done = ChessLessonProgress::query()->where('user_id', $user->getKey())->pluck('lesson')->all();

        return array_values(array_filter(
            (array) config('chess.lesson_slugs'),
            static fn (string $slug): bool => in_array($slug, $done, true),
        ));
    }

    /**
     * @param  list<string>  $completed
     * @return array{slug: string, index: int, done: int, total: int}|null
     */
    private function nextLesson(array $completed): ?array
    {
        $slugs = array_values((array) config('chess.lesson_slugs'));

        foreach ($slugs as $index => $slug) {
            if (! in_array($slug, $completed, true)) {
                return ['slug' => $slug, 'index' => $index + 1, 'done' => count($completed), 'total' => count($slugs)];
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openArenas(): array
    {
        $now = now();

        return ChessArena::query()->withCount('players')
            ->whereNull('cancelled_at')
            ->where('ends_at', '>', $now)
            ->orderBy('starts_at')
            ->limit(5)
            ->get()
            ->map(fn (ChessArena $arena): array => $this->arenaCard($arena))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function arenaCard(ChessArena $arena): array
    {
        return [
            'id' => $arena->public_id,
            'title' => $arena->title,
            'control' => $arena->time_control,
            'status' => $arena->status(),
            'startsAt' => $arena->starts_at->getTimestampMs(),
            'endsAt' => $arena->ends_at->getTimestampMs(),
            'players' => (int) ($arena->players_count ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function storedGame(ChessGame $game, User $viewer): array
    {
        $game->loadMissing(['white:id,username', 'black:id,username', 'arena:id,public_id']);

        return [
            'id' => $game->public_id,
            'mode' => $game->mode,
            'rated' => (bool) $game->rated,
            'control' => $this->controlKey($game),
            'ratingClass' => $game->rating_class,
            'result' => $game->result,
            'reason' => $game->reason,
            'note' => $game->rating_note,
            'moves' => $game->moveList(),
            'white' => $this->side($game, 'white'),
            'black' => $this->side($game, 'black'),
            'you' => $game->sideOf((int) $viewer->getKey()),
            'arenaId' => $game->arena?->public_id,
            'endedAt' => $game->ended_at?->getTimestampMs(),
        ];
    }

    /**
     * @return array{pid: string|null, handle: string|null, before: int|null, after: int|null}
     */
    private function side(ChessGame $game, string $side): array
    {
        $user = $game->{$side};

        return [
            'pid' => $user === null ? null : ChessIdentity::pid($user->getKey()),
            'handle' => $user === null ? null : ChessIdentity::handle((int) $user->getKey(), $user->username),
            'before' => $game->{$side.'_rating_before'},
            'after' => $game->{$side.'_rating_after'},
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function historyRow(ChessGame $game, int $userId): array
    {
        $side = $game->sideOf($userId);
        $other = $side === 'white' ? 'black' : 'white';
        $opponent = $game->{$other};
        $before = $side === null ? null : $game->{$side.'_rating_before'};
        $after = $side === null ? null : $game->{$side.'_rating_after'};

        return [
            'id' => $game->public_id,
            'outcome' => match (true) {
                $game->result === 'aborted' => 'aborted',
                $game->result === 'draw' => 'draw',
                $game->result === $side => 'win',
                default => 'loss',
            },
            'reason' => $game->reason,
            'mode' => $game->mode,
            'rated' => (bool) $game->rated,
            'control' => $this->controlKey($game),
            'opponent' => $opponent === null ? null : [
                'pid' => ChessIdentity::pid($opponent->getKey()),
                'handle' => ChessIdentity::handle((int) $opponent->getKey(), $opponent->username),
            ],
            'ratingBefore' => $before,
            'ratingAfter' => $after,
            'delta' => $before === null || $after === null ? null : $after - $before,
            'note' => $game->rating_note,
            'endedAt' => $game->ended_at?->getTimestampMs(),
            'url' => route('games.chess.game', ['locale' => app()->getLocale(), 'game' => $game->public_id], false),
        ];
    }

    private function controlKey(ChessGame $game): string
    {
        foreach ((array) config('chess.controls') as $key => $control) {
            if ($control['initial'] === $game->time_initial && $control['increment'] === $game->time_increment) {
                return (string) $key;
            }
        }

        return 'none';
    }
}
