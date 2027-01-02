<?php

namespace App\Support;

use InvalidArgumentException;

final class LessonMeasures
{
    private const KINDS = [
        ['mm' => 1, 'cm' => 10, 'dm' => 100, 'm' => 1000, 'km' => 1000000],
        ['g' => 1, 'kg' => 1000, 's' => 100000, 't' => 1000000],
        ['sekund' => 1, 'min' => 60, 'soat' => 3600, 'kun' => 86400],
        ['mm²' => 1, 'cm²' => 100, 'dm²' => 10000, 'm²' => 1000000],
        ["so'm" => 1],
    ];

    private const NUMBER = '\d+(?:[\/,]\d+)?';

    private const AMOUNT = '('.self::NUMBER.')\s*(mm²|cm²|dm²|m²|mm|cm|dm|km|m|kg|g|sekund|soat|so\'m|s|t|min|kun)(?![\p{L}\p{N}\'])';

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(array_merge(...self::KINDS));
    }

    /**
     * @return list<string>
     */
    public static function units(string $calculation): array
    {
        preg_match_all('/'.self::AMOUNT.'/u', $calculation, $found);

        return array_values(array_unique($found[2]));
    }

    /**
     * @return list<string>
     */
    public static function plain(string $calculation): array
    {
        $units = self::units($calculation);

        if ($units === []) {
            return [$calculation];
        }

        $scales = array_values(array_filter(self::KINDS, fn (array $kind): bool => array_intersect_key($kind, array_flip($units)) !== []));

        if (count($scales) !== 1) {
            throw new InvalidArgumentException('two kinds of unit');
        }

        $least = min(array_intersect_key($scales[0], array_flip($units)));
        $scale = array_map(fn (int $size): int => intdiv($size, $least), $scales[0]);
        $parts = (array) preg_split('/([=<>])/', $calculation, -1, PREG_SPLIT_DELIM_CAPTURE);

        for ($i = 2; $i < count($parts) - 1; $i += 2) {
            if (count($units) > 1 && self::units((string) $parts[$i]) === []) {
                throw new InvalidArgumentException('a number without a unit stands between two units');
            }
        }

        $plain = [];

        for ($i = 1; $i < count($parts); $i += 2) {
            $plain[] = self::compared(trim((string) $parts[$i - 1]), (string) $parts[$i], trim((string) $parts[$i + 1]), $scale);
        }

        return $plain;
    }

    /**
     * @param  array<string, int>  $scale
     */
    private static function compared(string $left, string $operator, string $right, array $scale): string
    {
        foreach ([[$left, $right], [$right, $left]] as $turned => [$bare, $named]) {
            if (self::units($bare) === [] && preg_match('/\A'.self::AMOUNT.'\z/u', $named, $label) === 1) {
                return $turned === 0 ? "{$bare} {$operator} {$label[1]}" : "{$label[1]} {$operator} {$bare}";
            }
        }

        [$first, $measured] = self::side($left, $scale);
        [$second, $same] = self::side($right, $scale);

        if ($measured !== $same) {
            throw new InvalidArgumentException('a number with a unit is compared to one without');
        }

        return "{$first} {$operator} {$second}";
    }

    /**
     * @param  array<string, int>  $scale
     * @return array{string, bool}
     */
    private static function side(string $side, array $scale): array
    {
        $named = [];
        $text = (string) preg_replace_callback(
            '/(?:'.self::AMOUNT.'\s*)+|'.self::NUMBER.'/u',
            function (array $found) use ($scale, &$named): string {
                $named[] = isset($found[2]);

                return isset($found[2]) ? self::amount($found[0], $scale).' ' : $found[0];
            },
            $side,
        );

        return [$text, self::measured(MathsCalculation::tree($text), $named)];
    }

    /**
     * @param  array<string, int>  $scale
     */
    private static function amount(string $text, array $scale): string
    {
        preg_match_all('/'.self::AMOUNT.'/u', $text, $parts, PREG_SET_ORDER);
        [$sum, $divisor] = [0, 1];
        $before = PHP_INT_MAX;

        foreach ($parts as [, $number, $unit]) {
            if ($scale[$unit] >= $before) {
                throw new InvalidArgumentException('units must fall from the large to the small');
            }

            [$value, $under] = MathsCalculation::value($number);
            [$sum, $divisor] = MathsCalculation::fraction($sum * $under + $value * $scale[$unit] * $divisor, $divisor * $under);
            $before = $scale[$unit];
        }

        return $divisor === 1 ? (string) $sum : "{$sum}/{$divisor}";
    }

    /**
     * @param  array<int, mixed>|string  $node
     * @param  list<bool>  $named
     */
    private static function measured(array|string $node, array &$named): bool
    {
        if (is_string($node)) {
            return (bool) array_shift($named);
        }

        [$operator, $left, $right] = $node;
        $first = self::measured($left, $named);
        $second = self::measured($right, $named);

        return match (true) {
            in_array($operator, ['+', '−'], true) && $first === $second => $first,
            $operator === '·' && ! ($first && $second) => $first || $second,
            $operator === ':' && ($first || ! $second) => $first && ! $second,
            default => throw new InvalidArgumentException('a unit does not fit its sign'),
        };
    }
}
