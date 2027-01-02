<?php

namespace App\Support;

use InvalidArgumentException;

final class MathsCalculation
{
    /**
     * @return array{int, int}
     */
    public static function fraction(int $numerator, int $denominator): array
    {
        if ($denominator === 0) {
            throw new InvalidArgumentException('division by zero');
        }

        [$a, $b] = [abs($numerator), abs($denominator)];

        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        $divisor = ($denominator < 0 ? -1 : 1) * max($a, 1);

        return [intdiv($numerator, $divisor), intdiv($denominator, $divisor)];
    }

    /**
     * @param  array<int, mixed>|string  $node
     * @return array{int, int}
     */
    public static function value(array|string $node): array
    {
        if (is_string($node)) {
            if (str_contains($node, '/')) {
                return self::fraction(...array_map(intval(...), explode('/', $node)));
            }

            [$whole, $part] = array_pad(explode(',', $node), 2, '');

            return self::fraction((int) ($whole.$part), 10 ** strlen($part));
        }

        [$operator, $left, $right] = $node;
        [$a, $b] = self::value($left);
        [$c, $d] = self::value($right);

        return match ($operator) {
            '+' => self::fraction($a * $d + $c * $b, $b * $d),
            '−' => self::fraction($a * $d - $c * $b, $b * $d),
            '·' => self::fraction($a * $c, $b * $d),
            ':' => self::fraction($a * $d, $b * $c),
            default => throw new InvalidArgumentException('unknown operator'),
        };
    }

    /**
     * @return array<int, mixed>|string
     */
    public static function tree(string $expression): array|string
    {
        preg_match_all('/\d+(?:[\/,]\d+)?|\S/u', $expression, $found);
        $tokens = $found[0];
        $at = 0;

        $read = function (int $level) use (&$read, &$at, $tokens): array|string {
            if ($level === 2) {
                $token = $tokens[$at++] ?? '';

                if ($token === '(') {
                    $inner = $read(0);

                    if (! isset($tokens[$at]) || $tokens[$at++] !== ')') {
                        throw new InvalidArgumentException('unclosed bracket');
                    }

                    return $inner;
                }

                if (preg_match('/^\d+([\/,]\d+)?$/', $token) !== 1) {
                    throw new InvalidArgumentException("unexpected '{$token}'");
                }

                return $token;
            }

            $node = $read($level + 1);

            while (in_array($tokens[$at] ?? '', [['+', '−'], ['·', ':']][$level], true)) {
                $operator = $tokens[$at++];
                $node = [$operator, $node, $read($level + 1)];
            }

            return $node;
        };

        $tree = $read(0);

        if ($at !== count($tokens)) {
            throw new InvalidArgumentException('unread text');
        }

        return $tree;
    }

    public static function holds(string $calculation): bool
    {
        $parts = (array) preg_split('/([=<>])/', $calculation, -1, PREG_SPLIT_DELIM_CAPTURE);

        for ($i = 1; $i < count($parts); $i += 2) {
            [$left, $operator, $right] = [trim($parts[$i - 1]), $parts[$i], trim($parts[$i + 1])];

            if ($right === '?') {
                continue;
            }

            if (preg_match('/^(.*?)\s*\(qold\.\s*(\d+)\)$/u', $right, $match) === 1) {
                $tree = self::tree($left);

                if ($operator !== '=' || ! is_array($tree) || $tree[0] !== ':') {
                    throw new InvalidArgumentException('a remainder needs a division');
                }

                [$a, $ad] = self::value($tree[1]);
                [$b, $bd] = self::value($tree[2]);
                [$q, $qd] = self::value(self::tree($match[1]));
                $r = (int) $match[2];

                if ($ad !== 1 || $bd !== 1 || $qd !== 1 || $r < 0 || $r >= $b || $a !== $b * $q + $r) {
                    return false;
                }

                continue;
            }

            [$a, $b] = self::value(self::tree($left));
            [$c, $d] = self::value(self::tree($right));
            $difference = $a * $d - $c * $b;
            $holds = match ($operator) {
                '=' => $difference === 0,
                '<' => $difference < 0,
                default => $difference > 0,
            };

            if (! $holds) {
                return false;
            }
        }

        return true;
    }
}
