<?php

namespace App\Services\Games;

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\Projection\CanonicalSet;
use App\Services\Games\Projection\CanonicalSetReader;
use App\Services\Games\Projection\GroupingState;
use App\Services\Games\Projection\ProjectionEligibility;
use App\Services\Games\Projection\ProjectionPolicy;
use App\Services\Games\Projection\Projectors;
use App\Services\Games\Projection\StatementGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Arr;
use Random\Randomizer;

/**
 * Lets a set be *played* as a game it was not authored for, by projecting its
 * stored content into the target game's payload at request time. Nothing is
 * copied or mutated.
 *
 * This is deliberately separate from `GameContentService::supportsGame()`,
 * which still gates authoring, editing and the online game. Widening that
 * predicate would let a set be opened in the wrong builder and overwritten.
 */
final class GameProjectionService
{
    public function __construct(
        private readonly GameContentService $games,
        private readonly CanonicalSetReader $reader,
        private readonly ProjectionPolicy $policy,
        private readonly Projectors $projectors,
        private readonly GameSessionState $sessionState,
    ) {}

    public function isNative(ContentSet $set, string $gameKey): bool
    {
        return $this->games->supportsGame($set, $gameKey);
    }

    public function canPlayAs(ContentSet $set, string $gameKey, ?User $viewer = null): bool
    {
        return $this->eligibility($set, $gameKey, $viewer)->allowed;
    }

    public function eligibility(ContentSet $set, string $gameKey, ?User $viewer = null): ProjectionEligibility
    {
        $normalized = $this->games->normalizeGameKey($gameKey);

        if ($this->isNative($set, $normalized)) {
            return ProjectionEligibility::allow();
        }

        return $this->policy->eligibility(
            $this->canonical($set),
            $normalized,
            $this->games->canManage($viewer, $set),
        );
    }

    /**
     * Every game a viewer may play this set as, native game first.
     *
     * @return list<array{game_key: string, native: bool}>
     */
    public function playableGames(ContentSet $set, ?User $viewer = null): array
    {
        $native = $this->games->normalizeGameKey((string) data_get($set->config, 'game_key'));
        $playable = [['game_key' => $native, 'native' => true]];

        foreach (array_keys((array) config('games.supported_games', [])) as $gameKey) {
            if ($gameKey !== $native && $this->canPlayAs($set, (string) $gameKey, $viewer)) {
                $playable[] = ['game_key' => (string) $gameKey, 'native' => false];
            }
        }

        return $playable;
    }

    /**
     * The target game's payload: the native builder's output verbatim when the
     * set belongs to that game, the projector's output otherwise.
     */
    public function payloadFor(ContentSet $set, string $gameKey, ?string $locale = null, ?Session $session = null): mixed
    {
        $normalized = $this->games->normalizeGameKey($gameKey);

        if ($this->isNative($set, $normalized)) {
            return $this->nativePayload($set, $normalized, $locale);
        }

        $canonical = $this->playable($set, $normalized, $locale);

        return match ($normalized) {
            GameContentService::GAME_BARABAN => $this->projectors->baraban($canonical),
            GameContentService::GAME_TRUE_FALSE => $this->projectors->trueFalse($canonical, $this->statementSeed($set, $session)),
            GameContentService::GAME_MATCH_PAIRS => $this->projectors->matchPairs($canonical),
            GameContentService::GAME_GROUPING => $this->projectors->grouping($canonical, $this->statementSeed($set, $session)),
            GameContentService::GAME_JEOPARDY => $this->projectors->jeopardy($canonical, $this->jeopardyBoardNumber($set, $session)),
            GameContentService::GAME_TICKETS => $this->projectors->tickets($canonical),
            default => $this->projectors->tugOfWar($canonical),
        };
    }

    /**
     * How many of the set's items a projected game plays, when it leaves some out.
     *
     * @return array{playable: int, total: int}|null
     */
    public function partialCoverage(ContentSet $set, string $gameKey): ?array
    {
        $normalized = $this->games->normalizeGameKey($gameKey);

        if ($this->isNative($set, $normalized)) {
            return null;
        }

        $playable = $this->playable($set, $normalized);

        return $playable->count() < $playable->sourceItemCount()
            ? ['playable' => $playable->count(), 'total' => $playable->sourceItemCount()]
            : null;
    }

    /**
     * @return array{groups: list<array<string, mixed>>, elements: list<array<string, mixed>>, second_order: list<int>, play_revision: string, statement_day: string|null}
     */
    public function groupingRound(ContentSet $set, ?string $locale, Session $session): array
    {
        $native = $this->isNative($set, GameContentService::GAME_GROUPING);

        if (! $native) {
            $this->beginStatementPass($set, $session);
        }

        $day = $native ? null : $this->statementDay($set, $session);
        $items = $native ? $set->items()->with('media')->orderBy('sort_order')->get() : null;
        $state = $items !== null ? GroupingState::stored($items) : $this->groupingState($set, day: $day);
        $payload = $items !== null
            ? $this->games->groupingData($set, $locale, items: $items)
            : $this->projectors->grouping(
                $this->playable($set, GameContentService::GAME_GROUPING, $locale),
                $this->statementSeed($set, null, $day),
            );
        $cards = array_values($payload['elements']);
        $groups = array_map(static fn (array $card): string => trim((string) ($card['group_key'] ?? '')), $cards);
        $first = $this->openingOrder($groups);
        $second = $this->openingOrder($groups, $first);

        return [
            'groups' => array_values($payload['groups']),
            'elements' => array_map(static fn (int $position): array => Arr::except($cards[$position], ['group_key']), $first),
            'second_order' => array_map(static fn (int $position): int => (int) $cards[$position]['id'], $second),
            'play_revision' => $state->revision(),
            'statement_day' => $state->day,
        ];
    }

    public function groupingState(ContentSet $set, ?Session $session = null, ?string $day = null): GroupingState
    {
        if ($this->isNative($set, GameContentService::GAME_GROUPING)) {
            return GroupingState::stored($set->items()->get(['id', 'type', 'prompt', 'answer_payload', 'media_id']));
        }

        $day ??= $this->statementDay($set, $session);

        return GroupingState::projected(
            $this->playable($set, GameContentService::GAME_GROUPING),
            $this->statementSeed($set, null, $day),
            $day,
        );
    }

    /**
     * @param  list<string>  $groups
     * @param  list<int>|null  $taken
     * @return list<int>
     */
    private function openingOrder(array $groups, ?array $taken = null): array
    {
        $positions = array_keys($groups);
        $mixable = count($groups) > 3 && count(array_unique($groups)) > 1;
        $randomizer = new Randomizer;

        do {
            $order = $randomizer->shuffleArray($positions);
            $opening = array_unique(array_map(static fn (int $position): string => $groups[$position], array_slice($order, 0, 3)));
        } while (($mixable && count($opening) === 1) || (count($positions) > 1 && $order === $taken));

        return $order;
    }

    /**
     * Pins the statement seed for this pass, so a page opened before midnight is
     * still graded against the statements it showed.
     */
    public function beginStatementPass(ContentSet $set, Session $session): void
    {
        $this->sessionState->put($session, $this->statementDayKey($set), now()->toDateString(), $this->sessionState->sessionLifetimeSeconds());
    }

    public function statementDay(ContentSet $set, ?Session $session): string
    {
        $day = $session !== null ? $this->sessionState->get($session, $this->statementDayKey($set)) : null;

        return is_string($day) && $day !== '' ? $day : now()->toDateString();
    }

    public function acceptsStatementDay(string $day): bool
    {
        return in_array($day, [now()->toDateString(), now()->subDay()->toDateString()], true);
    }

    public function beginJeopardyBoard(ContentSet $set, Session $session): void
    {
        $current = $this->sessionState->get($session, $this->jeopardyBoardKey($set));

        $this->sessionState->put(
            $session,
            $this->jeopardyBoardKey($set),
            is_int($current) ? $current + 1 : 0,
            $this->sessionState->sessionLifetimeSeconds(),
        );
    }

    /**
     * True when a projected jeopardy board leaves items out, so another board shows them.
     */
    public function jeopardyHasMoreBoards(ContentSet $set): bool
    {
        if ($this->isNative($set, GameContentService::GAME_JEOPARDY)) {
            return false;
        }

        $playable = $this->playable($set, GameContentService::GAME_JEOPARDY);
        $shape = $this->policy->boardShape($playable->count());

        return $shape !== null && $playable->count() > $shape['categories'] * $shape['rows'];
    }

    /**
     * @return array<int, bool>
     */
    public function projectedTrueFalseKey(ContentSet $set, ?Session $session = null, ?string $day = null): array
    {
        $key = [];

        foreach (StatementGenerator::statements($this->playable($set, GameContentService::GAME_TRUE_FALSE), $this->statementSeed($set, $session, $day)) as $id => $statement) {
            $key[$id] = $statement['truth'];
        }

        return $key;
    }

    private function nativePayload(ContentSet $set, string $gameKey, ?string $locale): mixed
    {
        return match ($gameKey) {
            GameContentService::GAME_BARABAN => $this->games->barabanQuestionBundle($set),
            GameContentService::GAME_TRUE_FALSE => $this->games->trueFalseQuestions($set, $locale),
            GameContentService::GAME_MATCH_PAIRS => $this->games->matchPairsCards($set, $locale),
            GameContentService::GAME_GROUPING => $this->games->groupingData($set, $locale),
            GameContentService::GAME_JEOPARDY => $this->games->jeopardyBoard($set, $locale),
            GameContentService::GAME_TICKETS => $this->games->ticketsBoard($set),
            default => $this->games->tugOfWarQuestions($set),
        };
    }

    private function playable(ContentSet $set, string $gameKey, ?string $locale = null): CanonicalSet
    {
        return $this->policy->itemsFor($this->canonical($set, $locale), $gameKey);
    }

    private function statementSeed(ContentSet $set, ?Session $session, ?string $day = null): string
    {
        return $set->getKey().'|'.($day ?? $this->statementDay($set, $session));
    }

    private function statementDayKey(ContentSet $set): string
    {
        return 'projection-statement-day:'.$set->getKey();
    }

    private function jeopardyBoardNumber(ContentSet $set, ?Session $session): int
    {
        $board = $session !== null ? $this->sessionState->get($session, $this->jeopardyBoardKey($set)) : null;

        return is_int($board) ? $board : 0;
    }

    private function jeopardyBoardKey(ContentSet $set): string
    {
        return 'projection-jeopardy-board:'.$set->getKey();
    }

    private function canonical(ContentSet $set, ?string $locale = null): CanonicalSet
    {
        return $this->reader->read($set, $locale);
    }
}
