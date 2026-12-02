<?php

use App\Services\Materials\MathCrosswordGeneratorService;

uses(Tests\TestCase::class);

function mathCrosswordEntries(array $crossword): array
{
    return [
        ...((array) data_get($crossword, 'grid.words', [])),
        ...((array) data_get($crossword, 'grid.unplacedWords', [])),
    ];
}

function mathCrosswordDigitCells(array $word): array
{
    preg_match_all('/\d+|[^\d]/u', (string) ($word['word'] ?? ''), $matches);
    $tokens = $matches[0] ?? [];
    $cells = [];

    foreach ($tokens as $index => $token) {
        if (! ctype_digit($token)) {
            continue;
        }

        $x = ($word['direction'] ?? 'across') === 'down'
            ? (int) ($word['x'] ?? 0)
            : (int) ($word['x'] ?? 0) + $index;
        $y = ($word['direction'] ?? 'across') === 'down'
            ? (int) ($word['y'] ?? 0) + $index
            : (int) ($word['y'] ?? 0);

        $cells[] = "{$y}:{$x}";
    }

    return $cells;
}

function mathCrosswordResultCells(array $word): array
{
    preg_match_all('/\d+|[^\d]/u', (string) ($word['word'] ?? ''), $matches);
    $tokens = $matches[0] ?? [];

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

        $cells[] = "{$y}:{$x}";
    }

    return $cells;
}

function mathCrosswordIsNumberToken(string $token): bool
{
    return ctype_digit($token);
}

function mathCrosswordEquationResult(int $left, string $operator, int $right): ?int
{
    return match ($operator) {
        '+' => $left + $right,
        '-' => $left - $right,
        'x', 'X', '*' => $left * $right,
        '/' => ($right !== 0 && $left % $right === 0) ? intdiv($left, $right) : null,
        default => null,
    };
}

function mathCrosswordRunIsValid(array $tokens): bool
{
    if (count($tokens) !== 5) {
        return false;
    }

    [$left, $operator, $right, $equals, $answer] = $tokens;

    if (! mathCrosswordIsNumberToken($left)
        || ! in_array($operator, ['+', '-', 'x', 'X', '*', '/'], true)
        || ! mathCrosswordIsNumberToken($right)
        || $equals !== '='
        || ! mathCrosswordIsNumberToken($answer)) {
        return false;
    }

    return mathCrosswordEquationResult((int) $left, $operator, (int) $right) === (int) $answer;
}

function mathCrosswordRuns(array $grid): array
{
    $runs = [];
    $height = count($grid);
    $width = count($grid[0] ?? []);

    for ($row = 0; $row < $height; $row += 1) {
        $current = [];

        for ($col = 0; $col < $width; $col += 1) {
            $value = $grid[$row][$col] ?? null;

            if ($value === null) {
                if (count($current) > 1) {
                    $runs[] = $current;
                }
                $current = [];

                continue;
            }

            $current[] = $value;
        }

        if (count($current) > 1) {
            $runs[] = $current;
        }
    }

    for ($col = 0; $col < $width; $col += 1) {
        $current = [];

        for ($row = 0; $row < $height; $row += 1) {
            $value = $grid[$row][$col] ?? null;

            if ($value === null) {
                if (count($current) > 1) {
                    $runs[] = $current;
                }
                $current = [];

                continue;
            }

            $current[] = $value;
        }

        if (count($current) > 1) {
            $runs[] = $current;
        }
    }

    return $runs;
}

function mathCrosswordIntersectionTokens(array $words): array
{
    $map = [];

    foreach ($words as $word) {
        preg_match_all('/\d+|[^\d]/u', (string) ($word['word'] ?? ''), $matches);
        $tokens = $matches[0] ?? [];

        foreach ($tokens as $index => $token) {
            $x = ($word['direction'] ?? 'across') === 'down'
                ? (int) ($word['x'] ?? 0)
                : (int) ($word['x'] ?? 0) + $index;
            $y = ($word['direction'] ?? 'across') === 'down'
                ? (int) ($word['y'] ?? 0) + $index
                : (int) ($word['y'] ?? 0);

            $map["{$y}:{$x}"][] = $token;
        }
    }

    return array_values(array_filter($map, fn (array $tokens): bool => count($tokens) > 1));
}

it('generates balanced math crossword distributions across selected operations', function (): void {
    $crossword = app(MathCrosswordGeneratorService::class)->generate([
        'operations' => ['addition', 'division'],
        'digits' => 2,
        'question_count' => 20,
        'hide_mode' => 'random',
    ]);

    $entries = mathCrosswordEntries($crossword);
    $counts = array_count_values(array_map(static fn (array $entry): string => (string) ($entry['operation'] ?? ''), $entries));

    expect($entries)->toHaveCount(20)
        ->and(data_get($crossword, 'config.operations'))->toBe(['addition', 'division'])
        ->and(data_get($crossword, 'metadata.questionCount'))->toBe(20)
        ->and($counts['addition'] ?? 0)->toBe(10)
        ->and($counts['division'] ?? 0)->toBe(10)
        ->and(data_get($crossword, 'grid.hiddenCells'))->not->toBeEmpty();
});

it('hides only equation results (keeping operands visible) in all-hide mode', function (): void {
    $crossword = app(MathCrosswordGeneratorService::class)->generate([
        'operations' => ['multiplication'],
        'digits' => 2,
        'question_count' => 15,
        'hide_mode' => 'all',
    ]);

    $placedWords = (array) data_get($crossword, 'grid.words', []);
    $expectedResultCells = collect($placedWords)
        ->flatMap(static fn (array $word): array => mathCrosswordResultCells($word))
        ->unique()
        ->values()
        ->all();
    $allDigitCells = collect($placedWords)
        ->flatMap(static fn (array $word): array => mathCrosswordDigitCells($word))
        ->unique()
        ->values()
        ->all();
    $hidden = (array) data_get($crossword, 'grid.hiddenCells', []);

    // "Hide all answers" = hide every equation result, not every digit — otherwise
    // the puzzle would be under-constrained and unsolvable.
    expect($hidden)
        ->not->toBeEmpty()
        ->toEqualCanonicalizing($expectedResultCells);
    expect(count($hidden))->toBeLessThan(count($allDigitCells));
});

it('keeps multi-digit operands and answers inside single crossword cells', function (): void {
    $crossword = app(MathCrosswordGeneratorService::class)->generate([
        'operations' => ['addition'],
        'digits' => 2,
        'question_count' => 15,
        'hide_mode' => 'random',
    ]);

    $multiDigitCells = collect((array) data_get($crossword, 'grid.cells', []))
        ->flatten()
        ->filter(static fn ($value): bool => is_string($value) && ctype_digit($value) && strlen($value) > 1)
        ->values()
        ->all();

    expect($multiDigitCells)->not->toBeEmpty();
});

it('intersects equations only on number cells', function (): void {
    $crossword = app(MathCrosswordGeneratorService::class)->generate([
        'operations' => ['addition', 'subtraction', 'multiplication', 'division'],
        'digits' => 1,
        'question_count' => 20,
        'hide_mode' => 'random',
    ]);

    $intersections = mathCrosswordIntersectionTokens((array) data_get($crossword, 'grid.words', []));

    expect($intersections)->not->toBeEmpty();

    foreach ($intersections as $tokens) {
        expect(count(array_unique($tokens)))->toBe(1)
            ->and(mathCrosswordIsNumberToken((string) $tokens[0]))->toBeTrue();
    }
});

it('keeps every occupied row and column run as a valid math equation', function (): void {
    $crossword = app(MathCrosswordGeneratorService::class)->generate([
        'operations' => ['addition', 'subtraction', 'multiplication', 'division'],
        'digits' => 2,
        'question_count' => 20,
        'hide_mode' => 'all',
    ]);

    $runs = mathCrosswordRuns((array) data_get($crossword, 'grid.cells', []));

    expect($runs)->not->toBeEmpty();

    foreach ($runs as $run) {
        expect(mathCrosswordRunIsValid($run))->toBeTrue();
    }
});

it('places the requested number of equations for supported digit modes', function (): void {
    $service = app(MathCrosswordGeneratorService::class);

    foreach ([[1, 15], [2, 20], [3, 20], [2, 30]] as [$digits, $count]) {
        $crossword = $service->generate([
            'operations' => ['addition', 'subtraction', 'multiplication', 'division'],
            'digits' => $digits,
            'question_count' => $count,
            'hide_mode' => 'random',
        ]);

        expect(data_get($crossword, 'grid.words'))->toHaveCount($count)
            ->and(data_get($crossword, 'metadata.placedQuestionCount'))->toBe($count);
    }
});

function mathWord(string $expression, string $direction, int $x, int $y): array
{
    return ['word' => $expression, 'direction' => $direction, 'x' => $x, 'y' => $y];
}

function mathHidden(array $keys): array
{
    return array_fill_keys($keys, true);
}

it('rejects an equation with two hidden numbers and no crossing constraint', function (): void {
    // Reproduces the reported "□ × 2 = □" bug: both an operand and the answer are
    // hidden, so multiple pairs (3×2=6, 4×2=8, 5×2=10, ...) fit the visible cells.
    $service = app(MathCrosswordGeneratorService::class);
    $words = [mathWord('3x2=6', 'across', 0, 0)];

    expect($service->isUniquelySolvable($words, mathHidden(['0:0', '0:4']), 1))->toBeFalse();
});

it('reproduces the crossing ambiguity from the screenshot and rejects it', function (): void {
    // Across "□ × 2 = □" crossing down "2 × □ = □" sharing the visible "2".
    // Neither equation is pinned down, so the board has many solutions.
    $service = app(MathCrosswordGeneratorService::class);
    $words = [
        mathWord('3x2=6', 'across', 0, 0),
        mathWord('2x4=8', 'down', 2, 0),
    ];

    expect($service->isUniquelySolvable($words, mathHidden(['0:0', '0:4', '2:2', '4:2']), 1))->toBeFalse();
});

it('accepts 7 × 2 = □ where the answer is forced to a single value', function (): void {
    $service = app(MathCrosswordGeneratorService::class);
    $words = [mathWord('7x2=14', 'across', 0, 0)];

    expect($service->isUniquelySolvable($words, mathHidden(['0:4']), 1))->toBeTrue();
});

it('accepts □ × 2 = 14 where the operand is forced to a single value', function (): void {
    $service = app(MathCrosswordGeneratorService::class);
    $words = [mathWord('7x2=14', 'across', 0, 0)];

    expect($service->isUniquelySolvable($words, mathHidden(['0:0']), 1))->toBeTrue();
});

it('accepts intersecting equations that jointly force a unique value', function (): void {
    // Across "8 × 2 = □" shares its hidden answer with down "□ ÷ 4 = □"; the across
    // equation forces 16, which then forces the down answer to 4.
    $service = app(MathCrosswordGeneratorService::class);
    $words = [
        mathWord('8x2=16', 'across', 0, 0),
        mathWord('16/4=4', 'down', 4, 0),
    ];

    expect($service->isUniquelySolvable($words, mathHidden(['0:4', '4:4']), 1))->toBeTrue();
});

it('rejects a puzzle that keeps two or more solutions', function (): void {
    // "□ + □ = 9" has ten operand pairs (0+9 ... 9+0); with both operands hidden
    // the answer alone cannot force a single solution.
    $service = app(MathCrosswordGeneratorService::class);
    $words = [mathWord('4+5=9', 'across', 0, 0)];

    expect($service->isUniquelySolvable($words, mathHidden(['0:0', '0:2']), 1))->toBeFalse();
});

it('rejects an unsolvable puzzle with no valid value', function (): void {
    // "□ × 2 = 7" has no whole-number operand, so the puzzle is unsolvable.
    $service = app(MathCrosswordGeneratorService::class);
    $words = [mathWord('3x2=7', 'across', 0, 0)];

    expect($service->isUniquelySolvable($words, mathHidden(['0:0']), 1))->toBeFalse();
});

it('only ships uniquely solvable puzzles across a large batch', function (): void {
    $service = app(MathCrosswordGeneratorService::class);
    $configs = [
        ['operations' => ['multiplication'], 'digits' => 1, 'question_count' => 15, 'hide_mode' => 'random'],
        ['operations' => ['addition', 'subtraction'], 'digits' => 1, 'question_count' => 15, 'hide_mode' => 'random'],
        ['operations' => ['multiplication', 'division'], 'digits' => 2, 'question_count' => 15, 'hide_mode' => 'random'],
        ['operations' => ['addition', 'subtraction', 'multiplication', 'division'], 'digits' => 1, 'question_count' => 20, 'hide_mode' => 'random'],
        ['operations' => ['multiplication'], 'digits' => 2, 'question_count' => 15, 'hide_mode' => 'all'],
    ];

    for ($index = 0; $index < 100; $index += 1) {
        $config = $configs[$index % count($configs)];
        $crossword = $service->generate($config);
        $words = (array) data_get($crossword, 'grid.words', []);
        $hidden = mathHidden((array) data_get($crossword, 'grid.hiddenCells', []));

        expect($words)->not->toBeEmpty()
            ->and($hidden)->not->toBeEmpty()
            ->and($service->isUniquelySolvable($words, $hidden, (int) $config['digits']))->toBeTrue();
    }
});
