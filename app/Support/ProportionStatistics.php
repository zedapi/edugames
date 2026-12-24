<?php

namespace App\Support;

final class ProportionStatistics
{
    private const Z = 1.959963984540054;

    /**
     * @return array{0: float, 1: float}|null
     */
    public static function wilson(int $count, int $total): ?array
    {
        if ($total < 1) {
            return null;
        }

        $share = $count / $total;
        $square = self::Z ** 2;
        $scale = 1 + $square / $total;
        $centre = ($share + $square / (2 * $total)) / $scale;
        $margin = self::Z * sqrt($share * (1 - $share) / $total + $square / (4 * $total ** 2)) / $scale;

        return [
            $count === 0 ? 0.0 : max(0.0, $centre - $margin),
            $count === $total ? 1.0 : min(1.0, $centre + $margin),
        ];
    }

    /**
     * @return array{difference: float, low: float, high: float}|null
     */
    public static function newcombe(int $firstCount, int $firstTotal, int $secondCount, int $secondTotal): ?array
    {
        $first = self::wilson($firstCount, $firstTotal);
        $second = self::wilson($secondCount, $secondTotal);

        if ($first === null || $second === null) {
            return null;
        }

        $firstShare = $firstCount / $firstTotal;
        $secondShare = $secondCount / $secondTotal;
        $difference = $firstShare - $secondShare;

        return [
            'difference' => $difference,
            'low' => $difference - sqrt(($firstShare - $first[0]) ** 2 + ($second[1] - $secondShare) ** 2),
            'high' => $difference + sqrt(($first[1] - $firstShare) ** 2 + ($secondShare - $second[0]) ** 2),
        ];
    }

    /**
     * @param  array{0: int, 1: int}  $first
     * @param  array{0: int, 1: int}  $firstBase
     * @param  array{0: int, 1: int}  $second
     * @param  array{0: int, 1: int}  $secondBase
     * @return array{difference: float, low: float, high: float}|null
     */
    public static function interaction(array $first, array $firstBase, array $second, array $secondBase): ?array
    {
        $difference = 0.0;
        $below = 0.0;
        $above = 0.0;

        foreach ([[1, $first], [-1, $firstBase], [-1, $second], [1, $secondBase]] as [$sign, [$count, $total]]) {
            $limits = self::wilson($count, $total);

            if ($limits === null) {
                return null;
            }

            $share = $count / $total;
            [$low, $high] = $sign === 1 ? $limits : [$limits[1], $limits[0]];
            $difference += $sign * $share;
            $below += ($share - $low) ** 2;
            $above += ($high - $share) ** 2;
        }

        return [
            'difference' => $difference,
            'low' => $difference - sqrt($below),
            'high' => $difference + sqrt($above),
        ];
    }

    public static function equalQuartersP(int $first, int $second, int $third, int $fourth): ?float
    {
        $counts = [$first, $second, $third, $fourth];
        $total = array_sum($counts);

        if ($total < 1) {
            return null;
        }

        $expected = $total / 4;
        $statistic = array_sum(array_map(fn (int $count): float => ($count - $expected) ** 2 / $expected, $counts));

        return min(1.0, self::complementaryError(sqrt($statistic / 2)) + sqrt(2 * $statistic / M_PI) * exp(-$statistic / 2));
    }

    private static function complementaryError(float $value): float
    {
        $t = 1 / (1 + $value / 2);
        $sum = 0.17087277;

        foreach ([-0.82215223, 1.48851587, -1.13520398, 0.27886807, -0.18628806, 0.09678418, 0.37409196, 1.00002368] as $coefficient) {
            $sum = $coefficient + $t * $sum;
        }

        return $t * exp(-$value ** 2 - 1.26551223 + $t * $sum);
    }
}
