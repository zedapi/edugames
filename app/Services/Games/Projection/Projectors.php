<?php

namespace App\Services\Games\Projection;

use App\Services\Games\BarabanAnswerGrader;
use App\Services\Games\GameContentService;

/**
 * Renders a canonical set into each target game's native payload shape. The
 * shapes here are pinned by tests/Feature/GamePayloadShapeTest.php — a play
 * screen reads them verbatim, so drift is a breaking change.
 */
final class Projectors
{
    public function __construct(
        private readonly GameContentService $games,
        private readonly ProjectionPolicy $policy,
        private readonly BarabanAnswerGrader $grader,
    ) {}

    /**
     * Wrong options for a choice target: the ones the author wrote for this
     * item first, then, only to fill the remaining slots, answers of other
     * items in the same set, preferring a different bucket so the distractor
     * is not a sibling of the answer.
     *
     * @return list<string>
     */
    private function distractorsFor(CanonicalSet $canonical, CanonicalItem $item, int $limit): array
    {
        $correct = $item->comparableAnswer();
        $authored = $item->authoredWrongOptions();
        $otherBucket = [];
        $sameBucket = [];

        foreach ($canonical->items as $candidate) {
            if ($candidate->comparableAnswer() === $correct || $candidate->answerLabel() === '') {
                continue;
            }

            if ($item->bucket === null || $candidate->bucket !== $item->bucket) {
                $otherBucket[$candidate->comparableAnswer()] = $candidate->answerLabel();
            } else {
                $sameBucket[$candidate->comparableAnswer()] = $candidate->answerLabel();
            }
        }

        return array_slice(array_values($authored + $otherBucket + $sameBucket), 0, $limit);
    }

    /**
     * @return list<string>
     */
    private function optionTextsFor(CanonicalSet $canonical, CanonicalItem $item, int $max): array
    {
        if ($item->booleanAnswer !== null) {
            return [__('games.builder.true'), __('games.builder.false')];
        }

        $options = array_merge(
            [$item->answerLabel()],
            $this->distractorsFor($canonical, $item, max(1, $max - 1)),
        );

        shuffle($options);

        return $options;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function tugOfWar(CanonicalSet $canonical): array
    {
        $max = GameContentService::TUG_MAX_OPTIONS;
        $questions = [];

        foreach ($canonical->items as $item) {
            $options = $this->optionTextsFor($canonical, $item, $max);

            if (count($options) < 2) {
                continue;
            }

            $payload = [
                'question' => $item->promptLabel(),
                'h' => $this->games->fastHash($item->answerLabel()),
                'options' => $options,
            ];

            if ($item->promptImageUrl !== null) {
                $payload['imageUrl'] = $item->promptImageUrl;
            }

            $questions[] = $payload;
        }

        return $questions;
    }

    /**
     * @return array{questions: list<array<string, mixed>>, answer_salt: string}
     */
    public function baraban(CanonicalSet $canonical): array
    {
        $salt = bin2hex(random_bytes(16));
        $questions = [];

        foreach ($canonical->items as $item) {
            $texts = $this->optionTextsFor($canonical, $item, GameContentService::TUG_MAX_OPTIONS);

            if (count($texts) < 2) {
                continue;
            }

            $options = [];
            $correctOptionIds = [];

            foreach ($texts as $index => $text) {
                $optionId = 'p'.$item->sourceId.'-'.$index;
                $options[] = ['id' => $optionId, 'text' => $text];

                if (mb_strtolower(trim($text)) === $item->comparableAnswer()) {
                    $correctOptionIds[] = $optionId;
                }
            }

            if ($correctOptionIds === []) {
                continue;
            }

            $question = [
                'id' => $item->sourceId,
                'type' => 'test',
                'format' => $item->promptImageUrl !== null ? 'image' : 'text',
                'question' => $item->promptLabel(),
                'prompt' => $item->promptLabel(),
                'options' => $options,
                // Opaque one-use capability; see BarabanAnswerGrader.
                'grade_token' => $this->grader->issueToken($correctOptionIds),
                'revision' => $this->grader->revision($item->sourceId, [
                    'test',
                    $item->promptLabel(),
                    $item->promptImageUrl !== null ? $item->promptImageKey : null,
                    $item->comparableAnswer(),
                ]),
            ];

            if ($item->promptImageUrl !== null) {
                $question['imageUrl'] = $item->promptImageUrl;
            }

            $questions[] = $question;
        }

        return ['questions' => $questions, 'answer_salt' => $salt];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function trueFalse(CanonicalSet $canonical, string $seed): array
    {
        $questions = [];

        foreach (StatementGenerator::statements($canonical, $seed) as $statement) {
            $item = $statement['item'];

            $questions[] = $item->promptImageUrl !== null
                ? [
                    'id' => $item->sourceId,
                    'type' => 'image',
                    'content' => $item->promptImageUrl,
                    'caption' => $statement['text'] !== '' ? $statement['text'] : null,
                ]
                : [
                    'id' => $item->sourceId,
                    'type' => 'text',
                    'content' => $statement['text'],
                    'caption' => null,
                ];
        }

        return $questions;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function matchPairs(CanonicalSet $canonical): array
    {
        $pairs = [];

        foreach ($canonical->items as $item) {
            $pairs[] = [
                'id' => $item->sourceId,
                'left' => $this->side($item->promptLabel(), $item->promptImageUrl),
                'right' => $this->side($item->answerLabel(), $item->answerType === 'image' ? $item->answerImageUrl : null),
            ];
        }

        return $pairs;
    }

    /**
     * @return array{type: string, value: string, thumb: string, name: string, caption: string}
     */
    private function side(string $text, ?string $imageUrl): array
    {
        return $imageUrl !== null
            ? ['type' => 'image', 'value' => $imageUrl, 'thumb' => $imageUrl, 'name' => $text, 'caption' => $text, 'image_unavailable' => false]
            : ['type' => 'text', 'value' => $text, 'thumb' => '', 'name' => '', 'caption' => '', 'image_unavailable' => false];
    }

    /**
     * The groups and each element's group key. The grader rebuilds its answer key
     * from this same layout, so an element it never renders is never expected back.
     *
     * @return array{groups: list<array{key: string, name: string}>, elements: list<array{item: CanonicalItem, text: string, key: string}>}
     */
    public static function groupingLayout(CanonicalSet $canonical, string $seed): array
    {
        if ($canonical->groupingMode === ProjectionPolicy::GROUPING_STATEMENTS) {
            $keys = [
                'true' => GroupKey::derive($canonical->set, 'statements:true'),
                'false' => GroupKey::derive($canonical->set, 'statements:false'),
            ];
            $elements = [];

            foreach (StatementGenerator::statements($canonical, $seed) as $statement) {
                $elements[] = ['item' => $statement['item'], 'text' => $statement['text'], 'key' => $keys[$statement['truth'] ? 'true' : 'false']];
            }

            return [
                'groups' => [
                    ['key' => $keys['true'], 'name' => (string) __('games.builder.true')],
                    ['key' => $keys['false'], 'name' => (string) __('games.builder.false')],
                ],
                'elements' => $elements,
            ];
        }

        $byBucket = $canonical->groupingMode === ProjectionPolicy::GROUPING_BUCKETS;
        $labels = $byBucket ? $canonical->buckets : $canonical->distinctAnswers();
        $keyByLabel = [];
        $groups = [];

        foreach ($labels as $label) {
            $key = GroupKey::derive($canonical->set, (string) $label);
            $keyByLabel[mb_strtolower(trim((string) $label))] = $key;
            $groups[] = ['key' => $key, 'name' => (string) $label];
        }

        $elements = [];

        foreach ($canonical->items as $item) {
            $label = $byBucket ? ($item->bucket ?? $item->answerLabel()) : $item->answerLabel();
            $key = $keyByLabel[mb_strtolower(trim((string) $label))] ?? null;

            if ($key !== null) {
                $elements[] = ['item' => $item, 'text' => $item->promptLabel(), 'key' => $key];
            }
        }

        return ['groups' => $groups, 'elements' => $elements];
    }

    /**
     * @return array{groups: list<array<string, mixed>>, elements: list<array<string, mixed>>}
     */
    public function grouping(CanonicalSet $canonical, string $seed, bool $withAnswerKey = true): array
    {
        $palette = ['emerald', 'blue', 'violet', 'amber', 'rose', 'cyan', 'lime', 'orange'];
        $layout = self::groupingLayout($canonical, $seed);
        $groups = [];

        foreach ($layout['groups'] as $index => $group) {
            $groups[] = [
                'id' => 0,
                'key' => $group['key'],
                'name' => $group['name'],
                'color' => $palette[$index % count($palette)],
                'background_url' => '',
                'background_srcset' => '',
            ];
        }

        $elements = [];

        foreach ($layout['elements'] as $entry) {
            $item = $entry['item'];
            $element = [
                'id' => $item->sourceId,
                'type' => $item->promptImageUrl !== null ? 'image' : 'text',
                'text' => $entry['text'],
                'image_url' => $item->promptImageUrl ?? '',
                'image_thumb_url' => $item->promptImageUrl ?? '',
                'image_srcset' => '',
                // A projection carries no media row of its own, so it can never be the
                // unavailable case; the key is present because the renderer reads it.
                'image_unavailable' => false,
            ];

            if ($withAnswerKey) {
                $element['group_key'] = $entry['key'];
            }

            $elements[] = $element;
        }

        return ['groups' => $groups, 'elements' => $elements];
    }

    /**
     * @return array<string, mixed>
     */
    public function jeopardy(CanonicalSet $canonical, int $board = 0): array
    {
        $shape = $this->policy->boardShape($canonical->count());

        if ($shape === null) {
            return ['categories' => [], 'rows' => 0, 'maxRows' => 0, 'pointStep' => 100, 'questionCount' => 0, 'totalPoints' => 0, 'questions' => []];
        }

        $pointStep = (int) config('games.jeopardy.point_step', 100);
        $categoryCount = $shape['categories'];
        $rows = $shape['rows'];
        $items = self::boardItems($canonical, $categoryCount * $rows, $board);

        $categories = $canonical->hasBuckets() && count($canonical->buckets) === $categoryCount
            ? $canonical->buckets
            : $this->syntheticCategories($categoryCount);

        $questions = [];
        $totalPoints = 0;

        foreach ($items as $index => $item) {
            $column = intdiv($index, $rows);
            $level = ($index % $rows) + 1;
            $points = $level * $pointStep;
            $totalPoints += $points;

            $questions[] = [
                'id' => $item->sourceId,
                'category' => (string) ($categories[$column] ?? $categories[0]),
                'points' => $points,
                'type' => $item->promptImageUrl !== null ? 'image' : 'text',
                'content' => $item->promptImageUrl ?? $item->promptLabel(),
                'caption' => $item->promptImageUrl !== null ? $item->promptLabel() : '',
                'answer' => $item->answerLabel(),
            ];
        }

        return [
            'categories' => $categories,
            'rows' => $rows,
            'maxRows' => (int) config('games.jeopardy.max_rows', 6),
            'pointStep' => $pointStep,
            'questionCount' => count($questions),
            'totalPoints' => $totalPoints,
            'questions' => $questions,
        ];
    }

    /**
     * The items on one board. A fixed seeded order is walked a board at a time, so the
     * next board starts with the items the previous one left out and no board repeats one.
     *
     * @return list<CanonicalItem>
     */
    public static function boardItems(CanonicalSet $canonical, int $size, int $board): array
    {
        $count = $canonical->count();

        if ($size >= $count) {
            return $canonical->items;
        }

        $positions = array_keys($canonical->items);
        usort($positions, fn (int $a, int $b): int => strcmp(
            hash('sha256', $canonical->set->getKey().'|board|'.$canonical->items[$a]->sourceId),
            hash('sha256', $canonical->set->getKey().'|board|'.$canonical->items[$b]->sourceId),
        ));

        $start = (max(0, $board) * $size) % $count;
        $chosen = [];

        for ($offset = 0; $offset < $size; $offset++) {
            $chosen[] = $positions[($start + $offset) % $count];
        }

        sort($chosen);

        return array_map(fn (int $position): CanonicalItem => $canonical->items[$position], $chosen);
    }

    /**
     * @return list<string>
     */
    private function syntheticCategories(int $count): array
    {
        return array_map(
            fn (int $i): string => __('games.switch.category_fallback', ['number' => $i]),
            range(1, $count),
        );
    }

    /**
     * @return array{tickets: list<array<string, mixed>>, ticketCount: int, questionCount: int}
     */
    public function tickets(CanonicalSet $canonical): array
    {
        $perTicket = max(1, (int) config('games.tickets.max_questions_per_ticket', 5));
        $grouped = [];

        if ($canonical->hasBuckets()) {
            foreach ($canonical->items as $item) {
                $grouped[(string) ($item->bucket ?? '')][] = $item;
            }
        } else {
            foreach ($canonical->items as $index => $item) {
                $grouped[(string) (intdiv($index, $perTicket) + 1)][] = $item;
            }
        }

        $tickets = [];
        $number = 1;
        $questionCount = 0;

        foreach ($grouped as $items) {
            $questions = [];

            foreach ($items as $position => $item) {
                $questions[] = [
                    'number' => $position + 1,
                    'question' => $item->promptLabel(),
                    'answer' => $item->answerLabel(),
                    'imageUrl' => (string) ($item->promptImageUrl ?? ''),
                    'imageUnavailable' => false,
                ];
                $questionCount++;
            }

            // `id` is what tickets-play.blade.php keys its x-for on. Without it
            // every ticket shares an undefined key and Alpine renders only one.
            $tickets[] = ['id' => $number, 'number' => $number, 'questions' => $questions];
            $number++;
        }

        return [
            'tickets' => $tickets,
            'ticketCount' => count($tickets),
            'questionCount' => $questionCount,
        ];
    }
}
