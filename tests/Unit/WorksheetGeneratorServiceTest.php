<?php

use App\Services\Materials\WorksheetGeneratorService;

uses(Tests\TestCase::class);

it('generates valid arithmetic worksheets', function (string $operation): void {
    /** @var WorksheetGeneratorService $service */
    $service = app(WorksheetGeneratorService::class);

    $worksheet = $service->generate([
        'operations' => [$operation],
        'first_digits' => 2,
        'second_digits' => 2,
        'problem_count' => 12,
    ]);

    expect($worksheet['problems'])->toHaveCount(12);

    foreach ($worksheet['problems'] as $problem) {
        $expected = match ($operation) {
            'addition' => $problem['a'] + $problem['b'],
            'subtraction' => $problem['a'] - $problem['b'],
            'multiplication' => $problem['a'] * $problem['b'],
            'division' => intdiv($problem['a'], $problem['b']),
            'compare' => $problem['a'] < $problem['b'] ? '<' : ($problem['a'] > $problem['b'] ? '>' : '='),
        };

        expect($problem['answer'])->toBe($expected);
    }
})->with(['addition', 'subtraction', 'multiplication', 'division', 'compare']);

it('supports the 25 problem edge case', function (): void {
    $worksheet = app(WorksheetGeneratorService::class)->generate([
        'operations' => ['multiplication'],
        'first_digits' => 5,
        'second_digits' => 5,
        'problem_count' => 25,
    ]);

    expect($worksheet['problems'])->toHaveCount(25);
});

it('distributes mixed operations in grouped blocks', function (): void {
    $worksheet = app(WorksheetGeneratorService::class)->generate([
        'operations' => ['addition', 'subtraction', 'compare'],
        'first_digits' => 2,
        'second_digits' => 2,
        'problem_count' => 12,
    ]);

    expect($worksheet['config']['operations'])->toBe(['addition', 'subtraction', 'compare'])
        ->and(array_column($worksheet['problems'], 'operation'))->toBe([
            'addition', 'addition', 'addition', 'addition',
            'subtraction', 'subtraction', 'subtraction', 'subtraction',
            'compare', 'compare', 'compare', 'compare',
        ]);
});

it('generates exact reduced fraction worksheet problems', function (): void {
    $gcd = function (int $a, int $b): int {
        $a = abs($a);
        $b = abs($b);

        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return max(1, $a);
    };

    $worksheet = app(WorksheetGeneratorService::class)->generate([
        'operations' => ['fraction'],
        'first_digits' => 2,
        'second_digits' => 2,
        'problem_count' => 12,
    ]);

    expect($worksheet['config']['operations'])->toBe(['fraction', 'addition', 'subtraction'])
        ->and($worksheet['problems'])->toHaveCount(12);

    foreach ($worksheet['problems'] as $problem) {
        expect($problem['operation'])->toBe('fraction')
            ->and($problem['operator'])->toBeIn(['+', '-'])
            ->and($problem['a'])->toMatch('/^\d+\/\d+$/')
            ->and($problem['b'])->toMatch('/^\d+\/\d+$/')
            ->and($problem['fractions']['left']['denominator'])->toBeGreaterThan(1)
            ->and($problem['fractions']['right']['denominator'])->toBeGreaterThan(1)
            ->and($problem['fractions']['answer']['denominator'])->toBeGreaterThan(0)
            ->and($problem['answer'])->toMatch('/^-?\d+(\/\d+)?$/');

        $answer = $problem['fractions']['answer'];

        expect($gcd((int) $answer['numerator'], (int) $answer['denominator']))->toBe(1);
    }
});

it('keeps randomized fraction answers reduced and consistent', function (): void {
    $gcd = function (int $a, int $b): int {
        $a = abs($a);
        $b = abs($b);

        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return max(1, $a);
    };
    $reduce = function (int $numerator, int $denominator) use ($gcd): array {
        $divisor = $gcd($numerator, $denominator);

        return [
            'numerator' => intdiv($numerator, $divisor),
            'denominator' => intdiv($denominator, $divisor),
        ];
    };
    $format = fn (array $fraction): string => $fraction['denominator'] === 1
        ? (string) $fraction['numerator']
        : $fraction['numerator'].'/'.$fraction['denominator'];
    $checked = 0;

    for ($worksheetIndex = 0; $worksheetIndex < 84; $worksheetIndex += 1) {
        $worksheet = app(WorksheetGeneratorService::class)->generate([
            'operations' => ['fraction'],
            'first_digits' => 2,
            'second_digits' => 2,
            'problem_count' => 12,
        ]);

        foreach ($worksheet['problems'] as $problem) {
            $left = $problem['fractions']['left'];
            $right = $problem['fractions']['right'];
            $expected = $problem['operator'] === '+'
                ? $reduce(
                    ($left['numerator'] * $right['denominator']) + ($right['numerator'] * $left['denominator']),
                    $left['denominator'] * $right['denominator']
                )
                : $reduce(
                    ($left['numerator'] * $right['denominator']) - ($right['numerator'] * $left['denominator']),
                    $left['denominator'] * $right['denominator']
                );

            expect($left['denominator'])->toBeGreaterThan(0)
                ->and($right['denominator'])->toBeGreaterThan(0)
                ->and($problem['fractions']['answer'])->toBe($expected)
                ->and($problem['answer'])->toBe($format($expected))
                ->and($gcd($expected['numerator'], $expected['denominator']))->toBe(1)
                // Whole-number subtraction swaps its operands so a pupil never
                // meets a negative answer; the fraction path keeps that promise.
                ->and($expected['numerator'])->toBeGreaterThanOrEqual(0);

            $checked += 1;
        }
    }

    expect($checked)->toBeGreaterThanOrEqual(1000);
});

it('keeps division operands inside the requested digit counts', function (int $first, int $second): void {
    /** @var WorksheetGeneratorService $service */
    $service = app(WorksheetGeneratorService::class);

    $worksheet = $service->generate([
        'operations' => ['division'],
        'first_digits' => $first,
        'second_digits' => $second,
        'problem_count' => 25,
    ]);

    foreach ($worksheet['problems'] as $problem) {
        expect(strlen((string) $problem['a']))->toBe(max($first, $second))
            ->and(strlen((string) $problem['b']))->toBe(min($first, $second))
            ->and($problem['a'] % $problem['b'])->toBe(0)
            ->and($problem['answer'])->toBe(intdiv($problem['a'], $problem['b']))
            ->and($problem['answer'])->toBeGreaterThan(1);
    }
})->with([[3, 3], [3, 2], [2, 3], [3, 1], [1, 1], [2, 2]]);

it('clamps a worksheet request to three digits', function (): void {
    $worksheet = app(WorksheetGeneratorService::class)->generate([
        'operations' => ['addition', 'multiplication'],
        'first_digits' => 5,
        'second_digits' => 4,
        'problem_count' => 12,
    ]);

    expect($worksheet['config']['first_digits'])->toBe(3)
        ->and($worksheet['config']['second_digits'])->toBe(3);

    foreach ($worksheet['problems'] as $problem) {
        expect(strlen((string) $problem['a']))->toBeLessThanOrEqual(3)
            ->and(strlen((string) $problem['b']))->toBeLessThanOrEqual(3);
    }
});

it('builds fraction problems for every arithmetic operation selected beside them', function (): void {
    $gcd = function (int $a, int $b): int {
        $a = abs($a);
        $b = abs($b);

        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return max(1, $a);
    };

    $worksheet = app(WorksheetGeneratorService::class)->generate([
        'operations' => ['fraction', 'multiplication', 'division'],
        'first_digits' => 1,
        'second_digits' => 1,
        'problem_count' => 12,
    ]);

    expect($worksheet['config']['operations'])->toBe(['fraction', 'multiplication', 'division'])
        ->and($worksheet['config']['operation'])->toBe('fraction')
        ->and(array_column($worksheet['problems'], 'operation'))->toBe(array_fill(0, 12, 'fraction'))
        ->and(array_values(array_unique(array_column($worksheet['problems'], 'operator'))))
        ->toEqualCanonicalizing(['×', '÷']);

    foreach ($worksheet['problems'] as $problem) {
        $left = $problem['fractions']['left'];
        $right = $problem['fractions']['right'];
        [$numerator, $denominator] = $problem['operator'] === '×'
            ? [$left['numerator'] * $right['numerator'], $left['denominator'] * $right['denominator']]
            : [$left['numerator'] * $right['denominator'], $left['denominator'] * $right['numerator']];
        $divisor = $gcd($numerator, $denominator);

        expect($problem['fractions']['answer'])->toBe([
            'numerator' => intdiv($numerator, $divisor),
            'denominator' => intdiv($denominator, $divisor),
        ])->and($problem['fractions']['answer']['numerator'])->toBeGreaterThan(0);
    }
});

it('sizes fraction denominators from the digit sliders', function (int $first, int $second): void {
    $worksheet = app(WorksheetGeneratorService::class)->generate([
        'operations' => ['fraction', 'addition'],
        'first_digits' => $first,
        'second_digits' => $second,
        'problem_count' => 12,
    ]);

    expect($worksheet['config']['first_digits'])->toBe($first)
        ->and($worksheet['config']['second_digits'])->toBe($second);

    foreach ($worksheet['problems'] as $problem) {
        expect(strlen((string) $problem['fractions']['left']['denominator']))->toBe($first)
            ->and(strlen((string) $problem['fractions']['right']['denominator']))->toBe($second)
            // A fraction the pupil sees reduced must be the fraction the sheet
            // was built from, or the digit count on the slider is a promise the
            // printed sheet breaks.
            ->and($problem['a'])->toBe($problem['fractions']['left']['numerator'].'/'.$problem['fractions']['left']['denominator'])
            ->and($problem['b'])->toBe($problem['fractions']['right']['numerator'].'/'.$problem['fractions']['right']['denominator']);
    }
})->with([[1, 1], [2, 2], [2, 1], [1, 2]]);

it('clamps fraction worksheets to two digits', function (): void {
    $worksheet = app(WorksheetGeneratorService::class)->generate([
        'operations' => ['fraction', 'subtraction'],
        'first_digits' => 3,
        'second_digits' => 3,
        'problem_count' => 12,
    ]);

    expect($worksheet['config']['first_digits'])->toBe(WorksheetGeneratorService::MAX_FRACTION_DIGITS)
        ->and($worksheet['config']['second_digits'])->toBe(WorksheetGeneratorService::MAX_FRACTION_DIGITS);

    foreach ($worksheet['problems'] as $problem) {
        expect($problem['fractions']['left']['denominator'])->toBeLessThanOrEqual(99)
            ->and($problem['fractions']['right']['denominator'])->toBeLessThanOrEqual(99);
    }
});

it('drops whole-number comparison from a fraction worksheet', function (): void {
    $worksheet = app(WorksheetGeneratorService::class)->generate([
        'operations' => ['fraction', 'compare', 'addition'],
        'first_digits' => 1,
        'second_digits' => 1,
        'problem_count' => 12,
    ]);

    expect($worksheet['config']['operations'])->toBe(['fraction', 'addition'])
        ->and(array_column($worksheet['problems'], 'operation'))->toBe(array_fill(0, 12, 'fraction'));
});
