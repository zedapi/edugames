<?php

namespace App\Services\Games\Projection;

use App\Services\Games\GameContentService;

/**
 * Evaluates the `games.projection` matrix. All policy lives in config; this
 * class only decides whether a given canonical set satisfies it.
 */
final class ProjectionPolicy
{
    public const GROUPING_BUCKETS = 'buckets';

    public const GROUPING_ANSWERS = 'answers';

    public const GROUPING_STATEMENTS = 'statements';

    private const PROTECTION_RANK = [
        'plaintext' => 0,
        'digest' => 1,
        'server_graded' => 2,
    ];

    public function eligibility(CanonicalSet $canonical, string $targetGameKey, bool $viewerOwnsSet): ProjectionEligibility
    {
        $target = (array) config('games.projection.'.$targetGameKey, []);
        $accepts = (array) ($target['accepts_from'] ?? []);

        if (! array_key_exists($canonical->sourceGameKey, $accepts)) {
            return ProjectionEligibility::deny(ProjectionEligibility::REASON_NOT_OFFERED);
        }

        $playable = $this->itemsFor($canonical, $targetGameKey);
        $minimum = (int) ($target['min_items'] ?? PHP_INT_MAX);

        if ($playable->count() < $minimum) {
            return ProjectionEligibility::deny($canonical->count() < $minimum
                ? ProjectionEligibility::REASON_TOO_FEW_ITEMS
                : ProjectionEligibility::REASON_TOO_FEW_COMPATIBLE_ITEMS);
        }

        $protection = $this->protectionCheck($canonical, $target, $viewerOwnsSet);

        if ($protection !== null) {
            return $protection;
        }

        foreach ((array) $accepts[$canonical->sourceGameKey] as $requirement) {
            $failure = $this->requirementFailure($canonical, $playable, (string) $requirement);

            if ($failure !== null) {
                return ProjectionEligibility::deny($failure);
            }
        }

        return ProjectionEligibility::allow();
    }

    /**
     * The items a target can actually play. Eligibility, the browser payload and
     * every server-side grader read this same narrowed set.
     */
    public function itemsFor(CanonicalSet $canonical, string $targetGameKey): CanonicalSet
    {
        if ($targetGameKey === GameContentService::GAME_GROUPING) {
            $mode = $this->groupingMode($canonical);

            return $canonical->narrowedTo(match ($mode) {
                self::GROUPING_BUCKETS => $canonical->items,
                self::GROUPING_STATEMENTS => StatementGenerator::playableItems($canonical),
                default => $this->textAnswerItems($canonical),
            }, $mode);
        }

        return $canonical->narrowedTo(match ($targetGameKey) {
            GameContentService::GAME_TRUE_FALSE => StatementGenerator::playableItems($canonical),
            GameContentService::GAME_MATCH_PAIRS => array_values(array_filter(
                $canonical->items,
                fn (CanonicalItem $item): bool => ! $item->isBoolean(),
            )),
            default => $this->textAnswerItems($canonical),
        });
    }

    public function groupingMode(CanonicalSet $canonical): string
    {
        if ($canonical->hasBuckets() && $this->bucketGroupsFailure($canonical) === null) {
            return self::GROUPING_BUCKETS;
        }

        if ($this->answerGroupsFailure($canonical) === null) {
            return self::GROUPING_ANSWERS;
        }

        if ($this->statementGroupsAreUsable($canonical)) {
            return self::GROUPING_STATEMENTS;
        }

        return $canonical->hasBuckets() ? self::GROUPING_BUCKETS : self::GROUPING_ANSWERS;
    }

    private function protectionCheck(CanonicalSet $canonical, array $target, bool $viewerOwnsSet): ?ProjectionEligibility
    {
        if ($viewerOwnsSet || (string) $canonical->set->visibility === GameContentService::VISIBILITY_PUBLIC) {
            return null;
        }

        $source = (string) config('games.projection.'.$canonical->sourceGameKey.'.protection', 'plaintext');
        $destination = (string) ($target['protection'] ?? 'plaintext');

        $sourceRank = self::PROTECTION_RANK[$source] ?? 0;
        $destinationRank = self::PROTECTION_RANK[$destination] ?? 0;

        return $destinationRank < $sourceRank
            ? ProjectionEligibility::deny(ProjectionEligibility::REASON_WEAKER_ANSWER_PROTECTION)
            : null;
    }

    private function requirementFailure(CanonicalSet $canonical, CanonicalSet $playable, string $requirement): ?string
    {
        return match ($requirement) {
            'distractors' => $this->distractorFailure($playable),

            'groupable_answers' => $this->groupableFailure($canonical),

            'board_shape' => $this->boardShape($playable->count()) !== null
                ? null
                : ProjectionEligibility::REASON_NO_VALID_BOARD_SHAPE,

            default => ProjectionEligibility::REASON_NOT_OFFERED,
        };
    }

    private function distractorFailure(CanonicalSet $playable): ?string
    {
        if ($playable->count() < 3) {
            return ProjectionEligibility::REASON_TOO_FEW_ITEMS;
        }

        $answers = [];

        foreach ($playable->items as $item) {
            if (! $item->isBoolean()) {
                $answers[$item->comparableAnswer()] = true;
            }
        }

        return $answers === [] || count($answers) >= 2
            ? null
            : ProjectionEligibility::REASON_DEGENERATE_ANSWERS;
    }

    private function groupableFailure(CanonicalSet $canonical): ?string
    {
        return match ($this->groupingMode($canonical)) {
            self::GROUPING_BUCKETS => $this->bucketGroupsFailure($canonical),
            self::GROUPING_STATEMENTS => null,
            default => $this->answerGroupsFailure($canonical),
        };
    }

    private function bucketGroupsFailure(CanonicalSet $canonical): ?string
    {
        return $this->groupCountFailure(count($canonical->buckets), $canonical->count());
    }

    private function answerGroupsFailure(CanonicalSet $canonical): ?string
    {
        $items = $canonical->narrowedTo($this->textAnswerItems($canonical));

        return $this->groupCountFailure(count($items->distinctAnswers()), $items->count());
    }

    private function groupCountFailure(int $groups, int $items): ?string
    {
        $min = (int) config('games.grouping.min_groups', 2);
        $max = (int) config('games.grouping.max_groups', 8);

        if ($groups < $min || $groups > $max) {
            return ProjectionEligibility::REASON_BUCKET_COUNT_OUT_OF_RANGE;
        }

        return $groups < $items
            ? null
            : ProjectionEligibility::REASON_DEGENERATE_ANSWERS;
    }

    private function statementGroupsAreUsable(CanonicalSet $canonical): bool
    {
        $counts = StatementGenerator::truthCounts($canonical->narrowedTo(StatementGenerator::playableItems($canonical)));

        return $counts['true'] > 0 && $counts['false'] > 0;
    }

    /**
     * @return list<CanonicalItem>
     */
    private function textAnswerItems(CanonicalSet $canonical): array
    {
        return array_values(array_filter(
            $canonical->items,
            fn (CanonicalItem $item): bool => $item->hasTextAnswer(),
        ));
    }

    /**
     * The largest legal board that fits the item count, preferring more categories on a
     * tie. Sets too small for a full board fall back to the projection-only row minimum.
     *
     * @return array{categories:int, rows:int}|null
     */
    public function boardShape(int $count): ?array
    {
        $minRows = (int) config('games.jeopardy.min_rows', 3);

        return $this->largestBoard($count, $minRows)
            ?? $this->largestBoard($count, min($minRows, (int) config('games.jeopardy.projection_min_rows', $minRows)));
    }

    /**
     * @return array{categories:int, rows:int}|null
     */
    private function largestBoard(int $count, int $minRows): ?array
    {
        $minCategories = (int) config('games.jeopardy.min_categories', 3);
        $maxCategories = (int) config('games.jeopardy.max_categories', 5);
        $maxRows = (int) config('games.jeopardy.max_rows', 6);
        $best = null;

        for ($categories = $maxCategories; $categories >= $minCategories; $categories--) {
            $rows = min($maxRows, intdiv($count, $categories));

            if ($rows < $minRows) {
                continue;
            }

            if ($best === null || $categories * $rows > $best['categories'] * $best['rows']) {
                $best = ['categories' => $categories, 'rows' => $rows];
            }
        }

        return $best;
    }
}
