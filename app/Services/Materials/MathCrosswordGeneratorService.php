<?php

namespace App\Services\Materials;

use App\Exceptions\MaterialGenerationException;

class MathCrosswordGeneratorService
{
    public const OPERATIONS = ['addition', 'subtraction', 'multiplication', 'division'];

    /**
     * Whole-puzzle build attempts when searching for a uniquely solvable layout.
     */
    private const MAX_PUZZLE_ATTEMPTS = 8;

    /**
     * Re-roll attempts for the hidden-cell selection before falling back.
     */
    private const MAX_HIDE_ATTEMPTS = 100;

    public function generate(array $config): array
    {
        $operations = $this->normalizeOperations($config['operations'] ?? []);
        if ($operations === []) {
            throw new MaterialGenerationException(__('materials.errors.invalid_operation'));
        }

        $digits = max(1, min(3, (int) ($config['digits'] ?? 1)));
        $questionCount = $this->normalizeQuestionCount((int) ($config['question_count'] ?? 15));
        $hideMode = in_array(($config['hide_mode'] ?? 'random'), ['random', 'all'], true)
            ? (string) $config['hide_mode']
            : 'random';

        $operationQueue = $this->buildOperationQueue($operations, $questionCount);
        [$puzzle, $hiddenCells] = $this->buildSolvablePuzzle($operationQueue, $digits, $questionCount, $hideMode);
        $puzzle['grid']['hiddenCells'] = array_keys($hiddenCells);

        foreach ($puzzle['grid']['words'] as &$word) {
            $word['clue'] = $this->maskedExpression($word, $hiddenCells);
        }
        unset($word);

        $puzzle['clues'] = $this->buildClues($puzzle['grid']['words']);
        $puzzle['config'] = [
            'operations' => $operations,
            'digits' => $digits,
            'question_count' => $questionCount,
            'hide_mode' => $hideMode,
        ];
        $puzzle['metadata'] = [
            'topic' => __('materials.math_crossword_title'),
            'questionCount' => $questionCount,
            'placedQuestionCount' => count($puzzle['grid']['words']),
            'operations' => $operations,
            'operationSymbols' => array_map(fn (string $operation): string => $this->operationSymbol($operation), $operations),
            'digits' => $digits,
            'hideMode' => $hideMode,
            'generatedAt' => now()->toIso8601String(),
        ];

        return $puzzle;
    }

    private function normalizeOperations(array $operations): array
    {
        return collect($operations)
            ->map(fn ($value): string => (string) $value)
            ->filter(fn (string $value): bool => in_array($value, self::OPERATIONS, true))
            ->unique()
            ->values()
            ->all();
    }

    private function normalizeQuestionCount(int $count): int
    {
        return in_array($count, [15, 20, 25, 30], true) ? $count : 15;
    }

    private function buildOperationQueue(array $operations, int $questionCount): array
    {
        $distribution = $this->operationDistribution($operations, $questionCount);
        $queue = [];

        foreach ($distribution as $operation => $count) {
            for ($index = 0; $index < $count; $index += 1) {
                $queue[] = $operation;
            }
        }

        return $queue;
    }

    private function operationDistribution(array $operations, int $count): array
    {
        $selectedCount = max(1, count($operations));
        $base = intdiv($count, $selectedCount);
        $remainder = $count % $selectedCount;
        $distribution = [];

        foreach (array_values($operations) as $index => $operation) {
            $distribution[$operation] = $base + ($index < $remainder ? 1 : 0);
        }

        return $distribution;
    }

    /**
     * Bounding-box balance of the placed equations: 0 (extreme strip) .. 1 (square).
     */
    private function placedBalance(array $placed): float
    {
        if ($placed === []) {
            return 0.0;
        }

        $minX = PHP_INT_MAX;
        $maxX = PHP_INT_MIN;
        $minY = PHP_INT_MAX;
        $maxY = PHP_INT_MIN;

        foreach ($placed as $word) {
            $length = (int) ($word['length'] ?? 1);
            $x = (int) ($word['x'] ?? 0);
            $y = (int) ($word['y'] ?? 0);
            $isDown = ($word['direction'] ?? 'across') === 'down';
            $endX = $isDown ? $x : $x + $length - 1;
            $endY = $isDown ? $y + $length - 1 : $y;

            $minX = min($minX, $x);
            $maxX = max($maxX, $endX);
            $minY = min($minY, $y);
            $maxY = max($maxY, $endY);
        }

        $width = $maxX - $minX + 1;
        $height = $maxY - $minY + 1;

        if ($width <= 0 || $height <= 0) {
            return 0.0;
        }

        return min($width, $height) / max($width, $height);
    }

    /**
     * Build a puzzle whose visible/hidden cells resolve to a single solution.
     *
     * Each equation run is already mathematically valid; the risk is that hiding
     * cells leaves an equation under-constrained (e.g. "□ × 2 = □"). We therefore
     * validate the whole board after hiding and retry until it is uniquely
     * solvable, regenerating the layout when re-hiding cannot fix it.
     *
     * @return array{0: array, 1: array<string, true>}
     */
    private function buildSolvablePuzzle(array $operationQueue, int $digits, int $questionCount, string $hideMode): array
    {
        for ($attempt = 0; $attempt < self::MAX_PUZZLE_ATTEMPTS; $attempt += 1) {
            $puzzle = $this->buildPuzzle($operationQueue, $digits, $questionCount);
            $words = $puzzle['grid']['words'];

            if ($words === []) {
                continue;
            }

            $hiddenCells = $this->selectSolvableHiddenCells($words, $hideMode, $digits);

            if ($hiddenCells !== null && $hiddenCells !== []) {
                return [$puzzle, $hiddenCells];
            }
        }

        throw new MaterialGenerationException(__('materials.errors.math_crossword_unsolvable'));
    }

    /**
     * Pick a hidden-cell set that keeps the puzzle uniquely solvable.
     *
     * First it re-rolls the mode's natural hiding a bounded number of times. If
     * none is uniquely solvable it falls back to greedily hiding as many cells as
     * possible while every equation stays forced by the visible numbers, which is
     * guaranteed to succeed (hiding a single cell is always solvable).
     *
     * @return array<string, true>|null
     */
    private function selectSolvableHiddenCells(array $words, string $hideMode, int $digits): ?array
    {
        // "Hide all results" is a fixed contract: every result must stay hidden.
        // If a layout makes that ambiguous, regenerate the layout instead of
        // trimming results (which would leave some answers visible).
        if ($hideMode === 'all') {
            $hiddenCells = $this->hiddenCells($words, 'all');

            return ($hiddenCells !== [] && $this->isUniquelySolvable($words, $hiddenCells, $digits))
                ? $hiddenCells
                : null;
        }

        for ($attempt = 0; $attempt < self::MAX_HIDE_ATTEMPTS; $attempt += 1) {
            $hiddenCells = $this->hiddenCells($words, 'random');

            if ($hiddenCells !== [] && $this->isUniquelySolvable($words, $hiddenCells, $digits)) {
                return $hiddenCells;
            }
        }

        $greedy = $this->greedyHiddenCells($words, array_keys($this->allDigitCells($words)), $digits);

        return $greedy !== [] ? $greedy : null;
    }

    /**
     * Greedily hide candidate cells, keeping only those that preserve a unique
     * solution. The result is always uniquely solvable and never empty when at
     * least one candidate can be hidden.
     *
     * @param  array<int, string>  $candidateKeys
     * @return array<string, true>
     */
    private function greedyHiddenCells(array $words, array $candidateKeys, int $digits): array
    {
        shuffle($candidateKeys);
        $hidden = [];

        foreach ($candidateKeys as $key) {
            $trial = $hidden;
            $trial[$key] = true;

            if ($this->isUniquelySolvable($words, $trial, $digits)) {
                $hidden = $trial;
            }
        }

        return $hidden;
    }

    private function buildPuzzle(array $operationQueue, int $digits, int $questionCount): array
    {
        $gridSize = max(18, min(46, $questionCount + 10));
        $reusableNumberPool = $this->buildReusableNumberPool($digits, $questionCount);
        $best = null;
        $bestPlacedCount = 0;
        $bestScore = 0.0;

        for ($attempt = 0; $attempt < 8; $attempt += 1) {
            $grid = $this->createGrid($gridSize, $gridSize);
            $placed = [];
            $unplaced = [];
            $seenWords = [];
            $queue = $operationQueue;

            if ($attempt > 0) {
                shuffle($queue);
            }

            foreach ($queue as $operation) {
                if ($placed === []) {
                    $placement = $this->placeFirstEquation($grid, $operation, $digits, $reusableNumberPool, $seenWords, $gridSize, $gridSize);
                } else {
                    $placement = $this->findBestPlacementForOperation($grid, $operation, $digits, $reusableNumberPool, $seenWords, $gridSize, $gridSize);
                }

                if ($placement === null) {
                    $fallback = $this->fallbackEntry($operation, $digits, $reusableNumberPool, $seenWords);
                    if ($fallback !== null) {
                        $unplaced[] = $fallback;
                        $seenWords[$fallback['word']] = true;
                    }

                    continue;
                }

                $tokens = $this->splitTokens($placement['entry']['word']);
                $this->placeWord($grid, $tokens, $placement['x'], $placement['y'], $placement['dir']);
                $seenWords[$placement['entry']['word']] = true;

                $placed[] = [
                    'word' => $placement['entry']['word'],
                    'clue' => '',
                    'operation' => $operation,
                    'x' => $placement['x'],
                    'y' => $placement['y'],
                    'direction' => $placement['dir'],
                    'length' => count($tokens),
                ];
            }

            $placedCount = count($placed);
            $filled = collect($grid)->flatten()->filter(fn ($cell) => $cell !== null)->count();
            $density = $filled / max(1, ($gridSize * $gridSize));
            // Prefer compact, square-ish layouts (balance) so the board does not
            // come out as a very tall/narrow strip; density keeps it dense.
            $score = $density + 0.35 * $this->placedBalance($placed);

            if ($placedCount > $bestPlacedCount || ($placedCount === $bestPlacedCount && $score > $bestScore)) {
                $bestPlacedCount = $placedCount;
                $bestScore = $score;
                $best = compact('grid', 'placed', 'unplaced');
            }

            if ($placedCount >= $questionCount) {
                break;
            }
        }

        if (! $best) {
            return [
                'grid' => ['width' => 1, 'height' => 1, 'cells' => [[null]], 'words' => [], 'unplacedWords' => [], 'hiddenCells' => []],
                'clues' => ['across' => [], 'down' => []],
                'metadata' => [],
            ];
        }

        $trimmed = $this->trimGrid($best['grid'], $gridSize, $gridSize);
        foreach ($best['placed'] as &$placedWord) {
            $placedWord['x'] -= $trimmed['offsetX'];
            $placedWord['y'] -= $trimmed['offsetY'];
        }
        unset($placedWord);

        $numberMap = $this->buildNumberMap($trimmed['grid'], $trimmed['width'], $trimmed['height']);
        foreach ($best['placed'] as &$placedWord) {
            $placedWord['number'] = $numberMap[$placedWord['y']][$placedWord['x']] ?? null;
        }
        unset($placedWord);

        usort($best['placed'], fn (array $left, array $right) => (int) ($left['number'] ?? 0) <=> (int) ($right['number'] ?? 0));

        return [
            'grid' => [
                'width' => $trimmed['width'],
                'height' => $trimmed['height'],
                'cells' => $trimmed['grid'],
                'words' => array_values($best['placed']),
                'unplacedWords' => array_values($best['unplaced']),
                'hiddenCells' => [],
            ],
            'clues' => ['across' => [], 'down' => []],
            'metadata' => [],
        ];
    }

    private function placeFirstEquation(array $grid, string $operation, int $digits, array $reusableNumberPool, array $seenWords, int $width, int $height): ?array
    {
        $x = max(0, intdiv($width - 5, 2));
        $y = intdiv($height, 2);

        for ($attempt = 0; $attempt < 100; $attempt += 1) {
            $entry = $this->buildRandomEntry($operation, $digits, $reusableNumberPool);
            if (isset($seenWords[$entry['word']])) {
                continue;
            }

            [$ok] = $this->canPlace($grid, $this->splitTokens($entry['word']), $x, $y, 'across', $width, $height);

            if ($ok) {
                return ['entry' => $entry, 'x' => $x, 'y' => $y, 'dir' => 'across', 'score' => 0];
            }
        }

        return null;
    }

    private function findBestPlacementForOperation(
        array $grid,
        string $operation,
        int $digits,
        array $reusableNumberPool,
        array $seenWords,
        int $width,
        int $height
    ): ?array {
        $best = null;
        $anchors = $this->numberAnchors($grid, $width, $height);
        shuffle($anchors);

        foreach ($anchors as $anchor) {
            foreach (['across', 'down'] as $dir) {
                foreach ([0, 2, 4] as $sharedIndex) {
                    $startX = $dir === 'across' ? $anchor['x'] - $sharedIndex : $anchor['x'];
                    $startY = $dir === 'down' ? $anchor['y'] - $sharedIndex : $anchor['y'];

                    for ($attempt = 0; $attempt < 8; $attempt += 1) {
                        $entry = $this->buildEntryForSharedValue($operation, $digits, $sharedIndex, (int) $anchor['value'], $reusableNumberPool);
                        if ($entry === null || isset($seenWords[$entry['word']])) {
                            continue;
                        }

                        $letters = $this->splitTokens($entry['word']);
                        [$ok, $intersections, $intersectionScore] = $this->canPlace($grid, $letters, $startX, $startY, $dir, $width, $height);

                        if (! $ok || $intersections === 0) {
                            continue;
                        }

                        $score = $this->scorePlacement($intersectionScore + ($intersections * 16), $startX, $startY, $width, $height, count($letters));
                        if ($best === null || $score > $best['score']) {
                            $best = [
                                'entry' => $entry,
                                'x' => $startX,
                                'y' => $startY,
                                'dir' => $dir,
                                'score' => $score,
                            ];
                        }
                    }
                }
            }
        }

        return $best;
    }

    private function fallbackEntry(string $operation, int $digits, array $reusableNumberPool, array $seenWords): ?array
    {
        for ($attempt = 0; $attempt < 100; $attempt += 1) {
            $entry = $this->buildRandomEntry($operation, $digits, $reusableNumberPool);
            if (! isset($seenWords[$entry['word']])) {
                return $entry;
            }
        }

        return null;
    }

    private function buildRandomEntry(string $operation, int $digits, array $reusableNumberPool = []): array
    {
        $reuseWeight = 76;
        $a = $this->numberWithDigits($digits, $reusableNumberPool, $reuseWeight);
        $b = $this->numberWithDigits($digits, $reusableNumberPool, $reuseWeight);

        if ($operation === 'subtraction' && $a < $b) {
            [$a, $b] = [$b, $a];
        }

        if ($operation === 'division') {
            $b = max(1, $b);
            $answer = $this->numberWithDigits($digits, $reusableNumberPool, $reuseWeight);
            $a = $b * $answer;
        }

        $answer = $this->equationResultFromOperation($operation, $a, $b);

        return [
            'word' => $this->expression($a, $operation, $b, $answer),
            'clue' => '',
            'operation' => $operation,
        ];
    }

    private function buildEntryForSharedValue(string $operation, int $digits, int $sharedIndex, int $sharedValue, array $reusableNumberPool = []): ?array
    {
        [$min, $max] = $this->operandRange($digits);

        for ($attempt = 0; $attempt < 36; $attempt += 1) {
            $a = null;
            $b = null;
            $answer = null;

            switch ($operation) {
                case 'addition':
                    if ($sharedIndex === 0 || $sharedIndex === 2) {
                        if (! $this->isOperandSized($sharedValue, $digits)) {
                            continue 2;
                        }

                        $a = $sharedIndex === 0 ? $sharedValue : $this->numberWithDigits($digits, $reusableNumberPool, 82);
                        $b = $sharedIndex === 2 ? $sharedValue : $this->numberWithDigits($digits, $reusableNumberPool, 82);
                        $answer = $a + $b;
                    } else {
                        if ($sharedValue < ($min * 2) || $sharedValue > ($max * 2)) {
                            continue 2;
                        }

                        $b = $this->numberWithDigits($digits, $reusableNumberPool, 82);
                        $a = $sharedValue - $b;
                        if (! $this->isOperandSized($a, $digits)) {
                            continue 2;
                        }
                        $answer = $sharedValue;
                    }
                    break;

                case 'subtraction':
                    if ($sharedIndex === 0) {
                        if (! $this->isOperandSized($sharedValue, $digits)) {
                            continue 2;
                        }

                        if ($sharedValue < $min) {
                            continue 2;
                        }

                        $a = $sharedValue;
                        $b = $this->numberBetween($digits, $min, min($max, $a), $reusableNumberPool);
                        if ($b === null) {
                            continue 2;
                        }
                        $answer = $a - $b;
                    } elseif ($sharedIndex === 2) {
                        if (! $this->isOperandSized($sharedValue, $digits)) {
                            continue 2;
                        }

                        $b = $sharedValue;
                        if ($b > $max) {
                            continue 2;
                        }

                        $a = $this->numberBetween($digits, max($min, $b), $max, $reusableNumberPool);
                        if ($a === null) {
                            continue 2;
                        }
                        $answer = $a - $b;
                    } else {
                        if ($sharedValue < 0 || $sharedValue > ($max - $min)) {
                            continue 2;
                        }

                        $b = $this->numberWithDigits($digits, $reusableNumberPool, 82);
                        $a = $sharedValue + $b;
                        if (! $this->isOperandSized($a, $digits)) {
                            continue 2;
                        }
                        $answer = $sharedValue;
                    }
                    break;

                case 'multiplication':
                    if ($sharedIndex === 0 || $sharedIndex === 2) {
                        if (! $this->isOperandSized($sharedValue, $digits)) {
                            continue 2;
                        }

                        $a = $sharedIndex === 0 ? $sharedValue : $this->numberWithDigits($digits, $reusableNumberPool, 82);
                        $b = $sharedIndex === 2 ? $sharedValue : $this->numberWithDigits($digits, $reusableNumberPool, 82);
                        $answer = $a * $b;
                    } else {
                        if ($sharedValue < ($min * $min) || $sharedValue > ($max * $max)) {
                            continue 2;
                        }

                        $b = $this->numberWithDigits($digits, $reusableNumberPool, 82);
                        if ($b === 0 || $sharedValue % $b !== 0) {
                            continue 2;
                        }

                        $a = intdiv($sharedValue, $b);
                        if (! $this->isOperandSized($a, $digits)) {
                            continue 2;
                        }
                        $answer = $sharedValue;
                    }
                    break;

                case 'division':
                    if ($sharedIndex === 0) {
                        $a = $sharedValue;
                        $b = $this->numberWithDigits($digits, $reusableNumberPool, 82);
                        if ($b === 0 || $a % $b !== 0) {
                            continue 2;
                        }

                        $answer = intdiv($a, $b);
                        if (! $this->isOperandSized($answer, $digits)) {
                            continue 2;
                        }
                    } elseif ($sharedIndex === 2) {
                        if (! $this->isOperandSized($sharedValue, $digits)) {
                            continue 2;
                        }

                        $b = max(1, $sharedValue);
                        $answer = $this->numberWithDigits($digits, $reusableNumberPool, 82);
                        $a = $b * $answer;
                    } else {
                        if (! $this->isOperandSized($sharedValue, $digits)) {
                            continue 2;
                        }

                        $answer = max(1, $sharedValue);
                        $b = $this->numberWithDigits($digits, $reusableNumberPool, 82);
                        $a = $b * $answer;
                    }
                    break;
            }

            if ($a === null || $b === null || $answer === null) {
                continue;
            }

            return [
                'word' => $this->expression($a, $operation, $b, $answer),
                'clue' => '',
                'operation' => $operation,
            ];
        }

        return null;
    }

    private function expression(int $a, string $operation, int $b, int $answer): string
    {
        return match ($operation) {
            'subtraction' => "{$a}-{$b}={$answer}",
            'multiplication' => "{$a}x{$b}={$answer}",
            'division' => "{$a}/{$b}={$answer}",
            default => "{$a}+{$b}={$answer}",
        };
    }

    private function equationResultFromOperation(string $operation, int $a, int $b): int
    {
        return match ($operation) {
            'addition' => $a + $b,
            'subtraction' => $a - $b,
            'multiplication' => $a * $b,
            'division' => intdiv($a, $b),
        };
    }

    private function operandRange(int $digits): array
    {
        $min = $digits === 1 ? 1 : 10 ** ($digits - 1);
        $max = (10 ** $digits) - 1;

        return [$min, $max];
    }

    private function isOperandSized(int $value, int $digits): bool
    {
        [$min, $max] = $this->operandRange($digits);

        return $value >= $min && $value <= $max;
    }

    private function numberBetween(int $digits, int $lower, int $upper, array $reusableNumberPool = []): ?int
    {
        if ($lower > $upper) {
            return null;
        }

        $pool = collect($reusableNumberPool)
            ->filter(fn ($value): bool => is_int($value) && $this->isOperandSized($value, $digits) && $value >= $lower && $value <= $upper)
            ->values()
            ->all();

        if ($pool !== [] && random_int(1, 100) <= 82) {
            return $pool[array_rand($pool)];
        }

        return random_int($lower, $upper);
    }

    private function numberWithDigits(int $digits, array $reusableNumberPool = [], int $reuseWeight = 70): int
    {
        $pool = collect($reusableNumberPool)
            ->filter(fn ($value): bool => is_int($value) && $this->isOperandSized($value, $digits))
            ->values()
            ->all();

        if ($pool !== [] && $reuseWeight > 0 && random_int(1, 100) <= $reuseWeight) {
            return $pool[array_rand($pool)];
        }

        [$min, $max] = $this->operandRange($digits);

        return random_int($min, $max);
    }

    private function buildReusableNumberPool(int $digits, int $questionCount): array
    {
        $maxUnique = 9 * (10 ** ($digits - 1));
        $target = min($maxUnique, max(5, min(12, (int) ceil($questionCount / 2))));
        $pool = [];

        while (count($pool) < $target) {
            $value = $this->numberWithDigits($digits, [], 0);
            $pool[$value] = $value;
        }

        return array_values($pool);
    }

    private function numberAnchors(array $grid, int $width, int $height): array
    {
        $anchors = [];

        for ($y = 0; $y < $height; $y += 1) {
            for ($x = 0; $x < $width; $x += 1) {
                $value = $grid[$y][$x];
                if ($value === null || ! $this->isNumberToken((string) $value)) {
                    continue;
                }

                $anchors[] = ['x' => $x, 'y' => $y, 'value' => $value];
            }
        }

        return $anchors;
    }

    private function hiddenCells(array $words, string $hideMode): array
    {
        $allDigitCells = [];
        foreach ($words as $word) {
            foreach ($this->digitCells($word) as $cellKey) {
                $allDigitCells[$cellKey] = true;
            }
        }

        if ($hideMode === 'all') {
            // "Hide all answer numbers" means hide every equation's RESULT (the
            // number after "="), not every digit. Hiding all operands too would
            // make most equations under-constrained and unsolvable.
            $hidden = [];
            foreach ($words as $word) {
                foreach ($this->resultCells($word) as $cellKey) {
                    $hidden[$cellKey] = true;
                }
            }

            return $hidden !== [] ? $hidden : $allDigitCells;
        }

        $hidden = [];

        foreach ($words as $word) {
            $digitCells = array_values($this->digitCells($word));
            if ($digitCells === []) {
                continue;
            }

            $hidden[$digitCells[array_rand($digitCells)]] = true;
        }

        // Keep the hidden ratio modest: dense crossword intersections mean a high
        // ratio quickly produces equations with two unknowns. The uniqueness
        // validator is the real guarantee, but a lower ratio makes it pass faster.
        $target = max(count($hidden), (int) round(count($allDigitCells) * 0.30));
        $remaining = array_values(array_diff(array_keys($allDigitCells), array_keys($hidden)));

        while (count($hidden) < $target && $remaining !== []) {
            $index = array_rand($remaining);
            $hidden[$remaining[$index]] = true;
            unset($remaining[$index]);
            $remaining = array_values($remaining);
        }

        return $hidden;
    }

    /**
     * Decide whether the puzzle has exactly one solution in the state the user
     * sees (visible numbers fixed, hidden numbers unknown).
     *
     * Every hidden cell is a variable and every equation "left op right = answer"
     * is a constraint. We resolve by constraint propagation: repeatedly fill any
     * equation that has a single unknown, because two known cells force the third
     * to one value. A cell shared by two equations chains the deduction between
     * them. The puzzle is accepted only when every hidden cell is forced this way
     * — which both proves uniqueness (each step yields a single value) and means a
     * student can actually solve it step by step. If an equation keeps two or more
     * unknowns (e.g. "□ × 2 = □" with no crossing constraint) it stays unresolved
     * and the puzzle is rejected.
     *
     * @param  array<string, true>  $hiddenCells
     */
    public function isUniquelySolvable(array $words, array $hiddenCells, int $digits): bool
    {
        $equations = $this->buildEquationModel($words);

        if ($equations === []) {
            return false;
        }

        $known = [];
        foreach ($equations as $equation) {
            foreach ($equation['cells'] as $cell) {
                if (! isset($hiddenCells[$cell['key']])) {
                    $known[$cell['key']] = $cell['value'];
                }
            }
        }

        do {
            $changed = false;

            foreach ($equations as $equation) {
                $unknown = null;
                $unknownCount = 0;

                foreach ($equation['cells'] as $cell) {
                    if (! isset($known[$cell['key']])) {
                        $unknown = $cell;
                        $unknownCount += 1;
                    }
                }

                if ($unknownCount !== 1) {
                    continue;
                }

                $derived = $this->deriveCellValue($equation, $known, $unknown['role'], $digits);

                if ($derived === null) {
                    continue; // not forced to a single value (e.g. divide by zero)
                }

                if (isset($known[$unknown['key']]) && $known[$unknown['key']] !== $derived) {
                    return false; // contradictory constraints
                }

                $known[$unknown['key']] = $derived;
                $changed = true;
            }
        } while ($changed);

        foreach (array_keys($hiddenCells) as $key) {
            if (! isset($known[$key])) {
                return false; // an unknown was never forced -> ambiguous
            }
        }

        foreach ($equations as $equation) {
            if (! $this->equationHolds($equation, $known)) {
                return false; // includes fully visible but inconsistent equations
            }
        }

        return true;
    }

    /**
     * Convert placed equations into constraint objects keyed by grid cell.
     *
     * @return array<int, array{operator: string, left: string, right: string, answer: string, cells: array<int, array{key: string, value: int, role: string}>}>
     */
    private function buildEquationModel(array $words): array
    {
        $equations = [];

        foreach ($words as $word) {
            $direction = ($word['direction'] ?? 'across') === 'down' ? 'down' : 'across';
            $baseX = (int) ($word['x'] ?? 0);
            $baseY = (int) ($word['y'] ?? 0);
            $numbers = [];
            $operator = null;

            foreach ($this->splitTokens((string) ($word['word'] ?? '')) as $index => $token) {
                if (ctype_digit($token)) {
                    $x = $direction === 'down' ? $baseX : $baseX + $index;
                    $y = $direction === 'down' ? $baseY + $index : $baseY;
                    $numbers[] = ['key' => "{$y}:{$x}", 'value' => (int) $token];
                } elseif ($this->tokenType($token) === 'operator') {
                    $operator = $token;
                }
            }

            if (count($numbers) !== 3 || $operator === null) {
                continue;
            }

            $equations[] = [
                'operator' => $operator,
                'left' => $numbers[0]['key'],
                'right' => $numbers[1]['key'],
                'answer' => $numbers[2]['key'],
                'cells' => [
                    ['key' => $numbers[0]['key'], 'value' => $numbers[0]['value'], 'role' => 'left'],
                    ['key' => $numbers[1]['key'], 'value' => $numbers[1]['value'], 'role' => 'right'],
                    ['key' => $numbers[2]['key'], 'value' => $numbers[2]['value'], 'role' => 'answer'],
                ],
            ];
        }

        return $equations;
    }

    /**
     * Derive the single missing cell of an equation from its two known cells.
     * Returns null when the value is not uniquely determined or is out of range.
     *
     * @param  array<string, int>  $known
     */
    private function deriveCellValue(array $equation, array $known, string $role, int $digits): ?int
    {
        $operator = $equation['operator'];
        $left = $known[$equation['left']] ?? null;
        $right = $known[$equation['right']] ?? null;
        $answer = $known[$equation['answer']] ?? null;

        $value = match ($role) {
            'answer' => ($left === null || $right === null) ? null : $this->equationResult($left, $operator, $right),
            'left' => $this->deriveLeftOperand($operator, $right, $answer),
            'right' => $this->deriveRightOperand($operator, $left, $answer),
            default => null,
        };

        if ($value === null || $value < 0) {
            return null;
        }

        // Operands must stay inside the configured digit range; equation results may
        // legitimately be larger (e.g. 9 × 9 = 81 with one-digit operands).
        if ($role !== 'answer' && ! $this->isOperandSized($value, $digits)) {
            return null;
        }

        return $value;
    }

    private function deriveLeftOperand(string $operator, ?int $right, ?int $answer): ?int
    {
        if ($right === null || $answer === null) {
            return null;
        }

        return match ($operator) {
            '+' => $answer - $right,
            '-' => $answer + $right,
            'x', 'X', '*' => $right !== 0 && $answer % $right === 0 ? intdiv($answer, $right) : null,
            '/' => $answer * $right,
            default => null,
        };
    }

    private function deriveRightOperand(string $operator, ?int $left, ?int $answer): ?int
    {
        if ($left === null || $answer === null) {
            return null;
        }

        return match ($operator) {
            '+' => $answer - $left,
            '-' => $left - $answer,
            'x', 'X', '*' => $left !== 0 && $answer % $left === 0 ? intdiv($answer, $left) : null,
            '/' => $answer !== 0 && $left % $answer === 0 ? intdiv($left, $answer) : null,
            default => null,
        };
    }

    /**
     * @param  array<string, int>  $known
     */
    private function equationHolds(array $equation, array $known): bool
    {
        $left = $known[$equation['left']] ?? null;
        $right = $known[$equation['right']] ?? null;
        $answer = $known[$equation['answer']] ?? null;

        if ($left === null || $right === null || $answer === null) {
            return false;
        }

        return $this->equationResult($left, $equation['operator'], $right) === $answer;
    }

    /**
     * @return array<string, true>
     */
    private function allDigitCells(array $words): array
    {
        $cells = [];
        foreach ($words as $word) {
            foreach ($this->digitCells($word) as $key) {
                $cells[$key] = true;
            }
        }

        return $cells;
    }

    private function digitCells(array $word): array
    {
        $cells = [];
        foreach ($this->splitTokens((string) ($word['word'] ?? '')) as $index => $token) {
            if (! ctype_digit($token)) {
                continue;
            }

            $x = ($word['direction'] ?? 'across') === 'down'
                ? (int) ($word['x'] ?? 0)
                : (int) ($word['x'] ?? 0) + $index;
            $y = ($word['direction'] ?? 'across') === 'down'
                ? (int) ($word['y'] ?? 0) + $index
                : (int) ($word['y'] ?? 0);

            $cells["{$y}:{$x}"] = "{$y}:{$x}";
        }

        return $cells;
    }

    /**
     * Cells holding the result of an equation — the number token(s) after "=".
     *
     * @return array<string, string>
     */
    private function resultCells(array $word): array
    {
        $tokens = $this->splitTokens((string) ($word['word'] ?? ''));
        $equalsIndex = null;
        foreach ($tokens as $index => $token) {
            if ($token === '=') {
                $equalsIndex = $index;
                break;
            }
        }

        if ($equalsIndex === null) {
            return [];
        }

        $cells = [];
        foreach ($tokens as $index => $token) {
            if ($index <= $equalsIndex || ! ctype_digit($token)) {
                continue;
            }

            $x = ($word['direction'] ?? 'across') === 'down'
                ? (int) ($word['x'] ?? 0)
                : (int) ($word['x'] ?? 0) + $index;
            $y = ($word['direction'] ?? 'across') === 'down'
                ? (int) ($word['y'] ?? 0) + $index
                : (int) ($word['y'] ?? 0);

            $cells["{$y}:{$x}"] = "{$y}:{$x}";
        }

        return $cells;
    }

    private function maskedExpression(array $word, array $hiddenCells): string
    {
        $tokens = [];

        foreach ($this->splitTokens((string) ($word['word'] ?? '')) as $index => $token) {
            $x = ($word['direction'] ?? 'across') === 'down'
                ? (int) ($word['x'] ?? 0)
                : (int) ($word['x'] ?? 0) + $index;
            $y = ($word['direction'] ?? 'across') === 'down'
                ? (int) ($word['y'] ?? 0) + $index
                : (int) ($word['y'] ?? 0);

            if (ctype_digit($token) && isset($hiddenCells["{$y}:{$x}"])) {
                $tokens[] = str_repeat('_', max(1, strlen($token)));

                continue;
            }

            $tokens[] = $token;
        }

        return $this->formatTokens($tokens);
    }

    private function formatTokens(array $tokens): string
    {
        $segments = [];
        $current = '';

        foreach ($tokens as $token) {
            if (ctype_digit($token) || $token === '_') {
                $current .= $token;

                continue;
            }

            if ($current !== '') {
                $segments[] = $current;
                $current = '';
            }

            $segments[] = $token;
        }

        if ($current !== '') {
            $segments[] = $current;
        }

        return implode(' ', $segments);
    }

    private function buildClues(array $words): array
    {
        $across = [];
        $down = [];

        foreach ($words as $word) {
            $entry = [
                'number' => (int) ($word['number'] ?? 0),
                'clue' => (string) ($word['clue'] ?? ''),
                'word' => (string) ($word['word'] ?? ''),
                'operation' => (string) ($word['operation'] ?? ''),
            ];

            if (($word['direction'] ?? 'across') === 'down') {
                $down[] = $entry;
            } else {
                $across[] = $entry;
            }
        }

        usort($across, fn (array $left, array $right) => $left['number'] <=> $right['number']);
        usort($down, fn (array $left, array $right) => $left['number'] <=> $right['number']);

        return [
            'across' => array_values($across),
            'down' => array_values($down),
        ];
    }

    private function createGrid(int $width, int $height): array
    {
        return array_fill(0, $height, array_fill(0, $width, null));
    }

    private function splitTokens(string $word): array
    {
        preg_match_all('/\d+|[^\d]/u', $word, $matches);

        return $matches[0] ?? [];
    }

    private function tokenType(string $token): string
    {
        if (ctype_digit($token)) {
            return 'number';
        }

        if ($token === '=') {
            return 'equals';
        }

        return in_array($token, ['+', '-', 'x', 'X', '*', '/'], true)
            ? 'operator'
            : 'other';
    }

    private function isNumberToken(string $token): bool
    {
        return $this->tokenType($token) === 'number';
    }

    private function hasSameDirectionNeighbor(array $grid, int $x, int $y, string $dir, int $width, int $height): bool
    {
        if ($dir === 'across') {
            return ($x > 0 && $grid[$y][$x - 1] !== null) || ($x < $width - 1 && $grid[$y][$x + 1] !== null);
        }

        return ($y > 0 && $grid[$y - 1][$x] !== null) || ($y < $height - 1 && $grid[$y + 1][$x] !== null);
    }

    private function extractRun(array $grid, int $x, int $y, string $dir, int $width, int $height): array
    {
        $dx = $dir === 'across' ? 1 : 0;
        $dy = $dir === 'down' ? 1 : 0;
        $startX = $x;
        $startY = $y;

        while ($startX - $dx >= 0
            && $startY - $dy >= 0
            && $startX - $dx < $width
            && $startY - $dy < $height
            && $grid[$startY - $dy][$startX - $dx] !== null) {
            $startX -= $dx;
            $startY -= $dy;
        }

        $tokens = [];
        $cx = $startX;
        $cy = $startY;

        while ($cx >= 0 && $cy >= 0 && $cx < $width && $cy < $height && $grid[$cy][$cx] !== null) {
            $tokens[] = $grid[$cy][$cx];
            $cx += $dx;
            $cy += $dy;
        }

        return $tokens;
    }

    private function isValidEquationRun(array $tokens): bool
    {
        if (count($tokens) !== 5) {
            return false;
        }

        [$left, $operator, $right, $equals, $answer] = $tokens;

        if (! $this->isNumberToken($left)
            || $this->tokenType($operator) !== 'operator'
            || ! $this->isNumberToken($right)
            || $equals !== '='
            || ! $this->isNumberToken($answer)) {
            return false;
        }

        return $this->equationResult((int) $left, $operator, (int) $right) === (int) $answer;
    }

    private function equationResult(int $left, string $operator, int $right): ?int
    {
        return match ($operator) {
            '+' => $left + $right,
            '-' => $left - $right,
            'x', 'X', '*' => $left * $right,
            '/' => ($right !== 0 && $left % $right === 0) ? intdiv($left, $right) : null,
            default => null,
        };
    }

    private function validatePlacementRuns(array $grid, array $letters, int $x, int $y, string $dir, int $width, int $height): bool
    {
        if ($this->extractRun($grid, $x, $y, $dir, $width, $height) !== $letters) {
            return false;
        }

        $perpendicular = $dir === 'across' ? 'down' : 'across';

        foreach ($letters as $index => $letter) {
            $cx = $dir === 'across' ? $x + $index : $x;
            $cy = $dir === 'down' ? $y + $index : $y;
            $run = $this->extractRun($grid, $cx, $cy, $perpendicular, $width, $height);

            if (count($run) <= 1) {
                continue;
            }

            if (! $this->isValidEquationRun($run)) {
                return false;
            }
        }

        return true;
    }

    private function canPlace(array $grid, array $letters, int $x, int $y, string $dir, int $width, int $height): array
    {
        $length = count($letters);
        $intersections = 0;
        $score = 0;

        if ($dir === 'across') {
            if ($x < 0 || $x + $length > $width || $y < 0 || $y >= $height) {
                return [false, 0, 0];
            }
            if ($x > 0 && $grid[$y][$x - 1] !== null) {
                return [false, 0, 0];
            }
            if ($x + $length < $width && $grid[$y][$x + $length] !== null) {
                return [false, 0, 0];
            }
        } else {
            if ($y < 0 || $y + $length > $height || $x < 0 || $x >= $width) {
                return [false, 0, 0];
            }
            if ($y > 0 && $grid[$y - 1][$x] !== null) {
                return [false, 0, 0];
            }
            if ($y + $length < $height && $grid[$y + $length][$x] !== null) {
                return [false, 0, 0];
            }
        }

        foreach ($letters as $index => $letter) {
            $cx = $dir === 'across' ? $x + $index : $x;
            $cy = $dir === 'down' ? $y + $index : $y;
            $cell = $grid[$cy][$cx];

            if ($cell !== null && $cell !== $letter) {
                return [false, 0, 0];
            }

            if ($cell !== null) {
                if (! $this->isNumberToken($letter) || $this->hasSameDirectionNeighbor($grid, $cx, $cy, $dir, $width, $height)) {
                    return [false, 0, 0];
                }
            }

            if ($cell === null) {
                if ($dir === 'across') {
                    if (($cy > 0 && $grid[$cy - 1][$cx] !== null) || ($cy < $height - 1 && $grid[$cy + 1][$cx] !== null)) {
                        return [false, 0, 0];
                    }
                } elseif (($cx > 0 && $grid[$cy][$cx - 1] !== null) || ($cx < $width - 1 && $grid[$cy][$cx + 1] !== null)) {
                    return [false, 0, 0];
                }
            } else {
                $intersections++;
                $score += 120;
            }
        }

        $nextGrid = $grid;
        $this->placeWord($nextGrid, $letters, $x, $y, $dir);

        if (! $this->validatePlacementRuns($nextGrid, $letters, $x, $y, $dir, $width, $height)) {
            return [false, 0, 0];
        }

        return [true, $intersections, $score];
    }

    private function placeWord(array &$grid, array $letters, int $x, int $y, string $dir): void
    {
        foreach ($letters as $index => $letter) {
            $cx = $dir === 'across' ? $x + $index : $x;
            $cy = $dir === 'down' ? $y + $index : $y;
            $grid[$cy][$cx] = $letter;
        }
    }

    private function scorePlacement(int $intersectionScore, int $x, int $y, int $gridWidth, int $gridHeight, int $wordLength): float
    {
        $centerX = $gridWidth / 2;
        $centerY = $gridHeight / 2;
        $distance = sqrt(($x - $centerX) ** 2 + ($y - $centerY) ** 2);
        $maxDistance = sqrt($centerX ** 2 + $centerY ** 2);

        return $intersectionScore + ((1 - ($distance / max($maxDistance, 1))) * 28) + ($wordLength * 2);
    }

    private function buildNumberMap(array $grid, int $width, int $height): array
    {
        $numbers = array_fill(0, $height, array_fill(0, $width, null));
        $current = 1;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($grid[$y][$x] === null) {
                    continue;
                }

                $startsAcross = ($x === 0 || $grid[$y][$x - 1] === null) && ($x + 1 < $width && $grid[$y][$x + 1] !== null);
                $startsDown = ($y === 0 || $grid[$y - 1][$x] === null) && ($y + 1 < $height && $grid[$y + 1][$x] !== null);

                if ($startsAcross || $startsDown) {
                    $numbers[$y][$x] = $current++;
                }
            }
        }

        return $numbers;
    }

    private function trimGrid(array $grid, int $width, int $height): array
    {
        $minX = $width;
        $maxX = -1;
        $minY = $height;
        $maxY = -1;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($grid[$y][$x] === null) {
                    continue;
                }

                $minX = min($minX, $x);
                $maxX = max($maxX, $x);
                $minY = min($minY, $y);
                $maxY = max($maxY, $y);
            }
        }

        if ($maxX < 0 || $maxY < 0) {
            return ['grid' => [[null]], 'width' => 1, 'height' => 1, 'offsetX' => 0, 'offsetY' => 0];
        }

        $trimmed = [];
        for ($y = $minY; $y <= $maxY; $y++) {
            $trimmed[] = array_slice($grid[$y], $minX, $maxX - $minX + 1);
        }

        return [
            'grid' => $trimmed,
            'width' => $maxX - $minX + 1,
            'height' => $maxY - $minY + 1,
            'offsetX' => $minX,
            'offsetY' => $minY,
        ];
    }

    private function operationSymbol(string $operation): string
    {
        return match ($operation) {
            'subtraction' => '−',
            'multiplication' => '×',
            'division' => '÷',
            default => '+',
        };
    }
}
