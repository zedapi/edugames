<?php

use App\Support\ProportionStatistics;

function roundedInterval(?array $values): ?array
{
    return $values === null ? null : array_map(fn (float $value): float => round($value, 4) + 0.0, array_values($values));
}

it('gives the published Wilson intervals', function (int $count, int $total, array $interval): void {
    expect(roundedInterval(ProportionStatistics::wilson($count, $total)))->toBe($interval);
})->with([
    'Newcombe 1998, 81 of 263' => [81, 263, [0.2553, 0.3662]],
    'Newcombe 1998, 15 of 148' => [15, 148, [0.0624, 0.1605]],
    'Newcombe 1998, 0 of 20' => [0, 20, [0.0, 0.1611]],
    'Newcombe 1998, 1 of 29' => [1, 29, [0.0061, 0.1718]],
    'the mirror of 0 of 29' => [29, 29, [0.8830, 1.0]],
]);

it('gives the published intervals of a difference, method 10', function (int $a, int $m, int $b, int $n, array $result): void {
    expect(roundedInterval(ProportionStatistics::newcombe($a, $m, $b, $n)))->toBe($result);
})->with([
    '56/70 and 48/80' => [56, 70, 48, 80, [0.2, 0.0524, 0.3339]],
    '9/10 and 3/10' => [9, 10, 3, 10, [0.6, 0.1705, 0.8090]],
    '6/7 and 2/7' => [6, 7, 2, 7, [0.5714, 0.0582, 0.8062]],
    '5/56 and 0/29' => [5, 56, 0, 29, [0.0893, -0.0381, 0.1926]],
    '0/10 and 0/20' => [0, 10, 0, 20, [0.0, -0.1611, 0.2775]],
    '10/10 and 0/20' => [10, 10, 0, 20, [1.0, 0.6791, 1.0]],
]);

it('gives the published critical values of chi-square with three degrees of freedom', function (array $counts, float $p): void {
    expect(round((float) ProportionStatistics::equalQuartersP(...$counts), 4))->toBe($p);
})->with([
    'equal groups' => [[1000, 1000, 1000, 1000], 1.0],
    '2.366 is 0.50' => [[1028, 972, 1020, 980], 0.4996],
    '6.251 is 0.10' => [[1041, 959, 1038, 962], 0.1001],
    '7.815 is 0.05' => [[1062, 938, 1008, 992], 0.05],
    '11.345 is 0.01' => [[1074, 926, 1014, 986], 0.01],
    '16.266 is 0.001' => [[1090, 910, 1006, 994], 0.001],
]);

it('combines the four Wilson intervals of an interaction', function (array $counts, array $result): void {
    expect(roundedInterval(ProportionStatistics::interaction(...$counts)))->toBe($result);
})->with([
    'four shares' => [[[50, 100], [30, 200], [20, 100], [10, 100]], [0.25, 0.1007, 0.3951]],
    'the same turned round' => [[[10, 100], [20, 100], [50, 100], [30, 200]], [-0.45, -0.5948, -0.3005]],
    'four of 2300 against three times none is no finding' => [[[4, 2300], [0, 2300], [0, 2300], [0, 2300]], [0.0017, -0.0008, 0.0049]],
    'Newcombe 1998, 56/70 and 48/80, beside a second factor without uncertainty' => [[[56, 70], [48, 80], [0, 10 ** 12], [0, 10 ** 12]], [0.2, 0.0524, 0.3339]],
    'the same in the other factor' => [[[0, 10 ** 12], [0, 10 ** 12], [48, 80], [56, 70]], [0.2, 0.0524, 0.3339]],
    'no variance in any share' => [[[0, 5], [5, 5], [0, 5], [0, 5]], [-1.0, -1.4345, -0.2475]],
]);

it('has no answer without a denominator', function (): void {
    expect(ProportionStatistics::wilson(0, 0))->toBeNull()
        ->and(ProportionStatistics::newcombe(1, 2, 0, 0))->toBeNull()
        ->and(ProportionStatistics::newcombe(0, 0, 1, 2))->toBeNull()
        ->and(ProportionStatistics::interaction([1, 2], [0, 0], [1, 2], [1, 2]))->toBeNull()
        ->and(ProportionStatistics::interaction([1, 2], [1, 2], [1, 2], [0, 0]))->toBeNull()
        ->and(ProportionStatistics::equalQuartersP(0, 0, 0, 0))->toBeNull();
});
