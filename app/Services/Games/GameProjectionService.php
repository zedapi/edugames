<?php

namespace App\Services\Games;

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\Projection\CanonicalSet;
use App\Services\Games\Projection\CanonicalSetReader;
use App\Services\Games\Projection\ProjectionEligibility;
use App\Services\Games\Projection\ProjectionPolicy;
use App\Services\Games\Projection\Projectors;
use App\Services\Games\Projection\StatementGenerator;
use Illuminate\Contracts\Session\Session;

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

    public function dealsDailyStatements(ContentSet $set): bool
    {
        return ! $this->isNative($set, GameContentService::GAME_GROUPING)
            && $this->playable($set, GameContentService::GAME_GROUPING)->groupingMode === ProjectionPolicy::GROUPING_STATEMENTS;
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

    /**
     * Re-derives the projected grouping answer key server-side. Never trusts a
     * client-supplied mapping; mirrors
     * `GameContentService::groupingPlacementIsCorrect`.
     */
    public function projectedGroupingPlacementIsCorrect(ContentSet $set, int $elementId, string $groupKey, ?Session $session = null, ?string $day = null): bool
    {
        $expected = $this->projectedGroupingKey($set, $session, $day)[$elementId] ?? null;

        return $expected !== null && hash_equals($expected, trim($groupKey));
    }

    /**
     * @param  array<int, array{element_id: int, group_key: string}>  $placements
     * @return array<string, mixed>
     */
    public function projectedGroupingPlacementResults(ContentSet $set, array $placements, ?Session $session = null, ?string $day = null): array
    {
        $expected = $this->projectedGroupingKey($set, $session, $day);

        $submittedIds = collect($placements)->pluck('element_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $expectedIds = collect(array_keys($expected))->sort()->values()->all();

        if ($submittedIds !== $expectedIds) {
            return ['valid_submission' => false, 'results' => [], 'correct_count' => 0, 'incorrect_count' => 0, 'all_correct' => false];
        }

        $results = [];
        $correct = 0;

        foreach ($placements as $placement) {
            $elementId = (int) $placement['element_id'];
            $isCorrect = hash_equals($expected[$elementId] ?? '', trim((string) $placement['group_key']));
            $correct += $isCorrect ? 1 : 0;
            $results[] = ['element_id' => $elementId, 'correct' => $isCorrect];
        }

        return [
            'valid_submission' => true,
            'results' => $results,
            'correct_count' => $correct,
            'incorrect_count' => count($results) - $correct,
            'all_correct' => $correct === count($results),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function projectedGroupingKey(ContentSet $set, ?Session $session, ?string $day = null): array
    {
        $layout = Projectors::groupingLayout(
            $this->playable($set, GameContentService::GAME_GROUPING),
            $this->statementSeed($set, $session, $day),
        );
        $expected = [];

        foreach ($layout['elements'] as $entry) {
            $expected[$entry['item']->sourceId] = $entry['key'];
        }

        return $expected;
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
