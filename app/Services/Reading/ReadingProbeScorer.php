<?php

namespace App\Services\Reading;

/**
 * The only scorer. The board sends marks and the passage it marked; every stored total
 * is computed here from those marks and the server's own elapsed time.
 */
final class ReadingProbeScorer
{
    public const MISCUE_LABELS = ['substitution', 'omission', 'insertion', 'reversal', 'supplied'];

    public const STATE_CORRECT = 'correct';

    public const STATE_ERROR = 'error';

    /**
     * @param  array<int, mixed>  $marks
     * @return array{
     *     marks: list<array{index: int, state: string, label: string|null}>,
     *     words_read: int,
     *     errors_count: int,
     *     correct_count: int,
     *     elapsed_seconds: int,
     *     wcpm: int,
     *     accuracy: int
     * }
     */
    public function score(array $marks, int $wordCount, int $elapsedSeconds): array
    {
        $resolved = $this->resolveMarks($marks, $wordCount);
        $wordsRead = $resolved === [] ? 0 : max(array_keys($resolved)) + 1;
        $errors = count(array_filter(
            $resolved,
            static fn (array $mark): bool => $mark['state'] !== self::STATE_CORRECT,
        ));
        $correct = max(0, $wordsRead - $errors);
        $elapsed = max(1, $elapsedSeconds);

        ksort($resolved);

        return [
            'marks' => array_values($resolved),
            'words_read' => $wordsRead,
            'errors_count' => $errors,
            'correct_count' => $correct,
            'elapsed_seconds' => $elapsed,
            'wcpm' => $wordsRead === 0 ? 0 : (int) round($correct / $elapsed * 60),
            'accuracy' => $wordsRead === 0 ? 0 : (int) round($correct / $wordsRead * 100),
        ];
    }

    /**
     * How far into the passage the marks reach, without scoring the run.
     *
     * @param  array<int, mixed>  $marks
     */
    public function wordsRead(array $marks, int $wordCount): int
    {
        $resolved = $this->resolveMarks($marks, $wordCount);

        return $resolved === [] ? 0 : max(array_keys($resolved)) + 1;
    }

    /**
     * An unmarked word before the last mark would be scored as read correctly.
     *
     * @param  array<int, mixed>  $marks
     */
    public function hasGap(array $marks, int $wordCount): bool
    {
        $resolved = $this->resolveMarks($marks, $wordCount);

        return $resolved !== [] && max(array_keys($resolved)) + 1 !== count($resolved);
    }

    /**
     * A later mark on a word replaces the earlier one; a word is never counted twice and
     * a mark outside the passage is dropped rather than scored.
     *
     * @param  array<int, mixed>  $marks
     * @return array<int, array{index: int, state: string, label: string|null}>
     */
    private function resolveMarks(array $marks, int $wordCount): array
    {
        $resolved = [];

        foreach ($marks as $mark) {
            if (! is_array($mark)) {
                continue;
            }

            $index = (int) ($mark['index'] ?? -1);

            if ($index < 0 || $index >= $wordCount) {
                continue;
            }

            $state = (string) ($mark['state'] ?? '') === self::STATE_ERROR
                ? self::STATE_ERROR
                : self::STATE_CORRECT;
            $label = is_string($mark['label'] ?? null) && in_array($mark['label'], self::MISCUE_LABELS, true)
                ? (string) $mark['label']
                : null;

            $resolved[$index] = [
                'index' => $index,
                'state' => $state,
                'label' => $state === self::STATE_ERROR ? $label : null,
            ];
        }

        return $resolved;
    }
}
