<?php

use App\Support\MathsCalculation;

function lessonSets(): array
{
    return array_map(
        fn (string $file): array => json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR),
        glob(dirname(__DIR__, 2).'/database/official-sets/uz/lesson-uz-*.json') ?: [],
    );
}

it('keeps the three lesson sets equal to what their builder writes', function (): void {
    exec(PHP_BINARY.' '.escapeshellarg(dirname(__DIR__, 2).'/scripts/build-lesson-sets.php').' --check 2>&1', $output, $status);

    expect($status)->toBe(0, implode("\n", $output))
        ->and(array_combine(array_column(lessonSets(), 'source'), array_map(fn (array $set): int => count($set['questions']), lessonSets())))->toBe([
            'lesson-uz-g1-add-cross-ten' => 20,
            'lesson-uz-g2-multiply-first' => 20,
            'lesson-uz-g4-order-of-operations' => 30,
        ]);
});

it('has exactly one right option in every question', function (): void {
    foreach (lessonSets() as $set) {
        foreach ($set['questions'] as $question) {
            $true = array_keys(array_filter(
                $question['options'],
                fn (string $option): bool => MathsCalculation::holds(str_replace('?', $option, $question['prompt'])),
            ));

            expect($true)->toBe([$question['correct_option']], $set['source'].': '.$question['prompt'])
                ->and(array_unique($question['options']))->toHaveCount(4);
        }
    }
});

it('asks nothing twice and spreads the right places', function (): void {
    foreach (lessonSets() as $set) {
        $places = array_count_values(array_column($set['questions'], 'correct_option'));

        expect(array_unique(array_column($set['questions'], 'prompt')))->toHaveCount(count($set['questions']))
            ->and($places)->toHaveCount(4)
            ->and(max($places) - min($places))->toBeLessThanOrEqual(1);
    }
});

it('offers the answer of the wrong order in the order of operations set', function (): void {
    $set = lessonSets()[2];
    $offered = 0;

    foreach ($set['questions'] as $question) {
        if (preg_match('/^(\d+) ([+−]) (\d+) ([·:]) (\d+) = \?$/u', $question['prompt'], $part) !== 1) {
            continue;
        }

        [$value, $divisor] = MathsCalculation::value(MathsCalculation::tree("({$part[1]} {$part[2]} {$part[3]}) {$part[4]} {$part[5]}"));

        if ($divisor === 1) {
            $offered++;
            expect($question['options'])->toContain((string) $value);
        }
    }

    expect($offered)->toBeGreaterThanOrEqual(8);
});
