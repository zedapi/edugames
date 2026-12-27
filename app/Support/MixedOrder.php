<?php

namespace App\Support;

class MixedOrder
{
    private const RANGE = 4294967296;

    /**
     * @return list<int>
     */
    public static function of(int $count, string $key): array
    {
        $order = range(0, max(0, $count - 1));

        if ($count < 2) {
            return $order;
        }

        $state = 7.0;

        foreach (mb_str_split($key) as $letter) {
            $state = fmod($state * 31 + mb_ord($letter), self::RANGE);
        }

        for ($last = $count - 1; $last > 0; $last--) {
            $state = fmod($state * 1103515245 + 12345, self::RANGE);
            $other = intdiv((int) $state, 256) % ($last + 1);
            [$order[$last], $order[$other]] = [$order[$other], $order[$last]];
        }

        for ($turn = 0; $turn < $count && self::settled($order) !== []; $turn++) {
            $order[] = array_shift($order);
        }

        foreach (self::settled($order) as $place) {
            $next = ($place + 1) % $count;
            [$order[$place], $order[$next]] = [$order[$next], $order[$place]];
        }

        return array_values($order);
    }

    /**
     * @param  list<int>  $order
     * @return list<int>
     */
    private static function settled(array $order): array
    {
        return array_keys(array_filter($order, fn (int $item, int $place): bool => $item === $place, ARRAY_FILTER_USE_BOTH));
    }
}
