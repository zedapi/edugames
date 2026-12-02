<?php

namespace App\Services\Games\Projection;

final class StatementGenerator
{
    public const SEPARATOR = ' — ';

    public static function canGenerate(CanonicalSet $canonical): bool
    {
        $answers = [];

        foreach (self::choiceItems($canonical) as $item) {
            $answers[$item->comparableAnswer()] = true;
        }

        return count($answers) >= 2;
    }

    /**
     * @return list<CanonicalItem>
     */
    public static function playableItems(CanonicalSet $canonical): array
    {
        $generate = self::canGenerate($canonical);

        return array_values(array_filter(
            $canonical->items,
            fn (CanonicalItem $item): bool => $item->isBoolean() || ($generate && $item->hasTextAnswer()),
        ));
    }

    /**
     * @return array{true: int, false: int}
     */
    public static function truthCounts(CanonicalSet $canonical): array
    {
        $true = 0;
        $false = 0;
        $choices = 0;

        foreach ($canonical->items as $item) {
            if ($item->isBoolean()) {
                $item->booleanAnswer ? $true++ : $false++;
            } elseif ($item->hasTextAnswer()) {
                $choices++;
            }
        }

        return ['true' => $true + intdiv($choices + 1, 2), 'false' => $false + intdiv($choices, 2)];
    }

    /**
     * The grader rebuilds truth values from the same seed, so this must stay deterministic.
     *
     * @return array<int, array{item: CanonicalItem, text: string, truth: bool}>
     */
    public static function statements(CanonicalSet $canonical, string $seed): array
    {
        $items = self::playableItems($canonical);
        $choices = array_values(array_filter($items, fn (CanonicalItem $item): bool => ! $item->isBoolean()));

        usort($choices, fn (CanonicalItem $a, CanonicalItem $b): int => strcmp(
            self::digest($seed, 'order', $a->sourceId),
            self::digest($seed, 'order', $b->sourceId),
        ));

        $trueIds = array_flip(array_map(
            fn (CanonicalItem $item): int => $item->sourceId,
            array_slice($choices, 0, intdiv(count($choices) + 1, 2)),
        ));

        $statements = [];

        foreach ($items as $item) {
            if ($item->isBoolean()) {
                $statements[$item->sourceId] = ['item' => $item, 'text' => $item->promptLabel(), 'truth' => (bool) $item->booleanAnswer];

                continue;
            }

            $shown = $item->answerLabel();
            $truth = true;

            if (! array_key_exists($item->sourceId, $trueIds)) {
                $pool = self::distractorPool($canonical, $item);

                if ($pool !== []) {
                    $shown = $pool[hexdec(substr(self::digest($seed, 'pick', $item->sourceId), 0, 7)) % count($pool)];
                    $truth = false;
                }
            }

            $prompt = $item->promptLabel();

            $statements[$item->sourceId] = [
                'item' => $item,
                'text' => $prompt === '' ? $shown : $prompt.self::SEPARATOR.$shown,
                'truth' => $truth,
            ];
        }

        return $statements;
    }

    /**
     * @return list<CanonicalItem>
     */
    private static function choiceItems(CanonicalSet $canonical): array
    {
        return array_values(array_filter(
            $canonical->items,
            fn (CanonicalItem $item): bool => ! $item->isBoolean() && $item->hasTextAnswer(),
        ));
    }

    /**
     * @return list<string>
     */
    private static function distractorPool(CanonicalSet $canonical, CanonicalItem $item): array
    {
        $correct = $item->comparableAnswer();
        $authored = $item->authoredWrongOptions();
        $otherBucket = [];
        $sameBucket = [];

        if ($authored !== []) {
            return array_values($authored);
        }

        foreach (self::choiceItems($canonical) as $candidate) {
            $key = $candidate->comparableAnswer();

            if ($key === $correct) {
                continue;
            }

            if ($item->bucket === null || $candidate->bucket !== $item->bucket) {
                $otherBucket[$key] = $candidate->answerLabel();
            } else {
                $sameBucket[$key] = $candidate->answerLabel();
            }
        }

        return array_values($otherBucket !== [] ? $otherBucket : $sameBucket);
    }

    private static function digest(string $seed, string $purpose, int $sourceId): string
    {
        return hash('sha256', $seed.'|'.$purpose.'|'.$sourceId);
    }
}
