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
     * @return array{difference: float, low: float|null, high: float|null}|null
     */
    public static function interaction(array $first, array $firstBase, array $second, array $secondBase): ?array
    {
        $shares = [];
        $variance = 0.0;

        foreach ([$first, $firstBase, $second, $secondBase] as [$count, $total]) {
            if ($total < 1) {
                return null;
            }

            $share = $count / $total;
            $shares[] = $share;
            $variance += $share * (1 - $share) / $total;
        }

        $difference = ($shares[0] - $shares[1]) - ($shares[2] - $shares[3]);
        $margin = self::Z * sqrt($variance);

        return [
            'difference' => $difference,
            'low' => $variance > 0 ? $difference - $margin : null,
            'high' => $variance > 0 ? $difference + $margin : null,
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
