<?php

namespace App\Support;

use Illuminate\Support\Str;

final class GradeBadge
{
    /**
     * Localized grade chip ("5-sinf", "Grades 5–7", "3–4, 7 классы"); null when no grade has a
     * number, so an unresolved grade never reads as grade 0.
     *
     * @param  array<int, int|null>  $numbers
     */
    public static function format(array $numbers, ?string $locale = null): ?string
    {
        $numbers = collect($numbers)
            ->filter(fn (?int $number): bool => $number !== null)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($numbers === []) {
            return null;
        }

        return Str::ucfirst(trans_choice('games.set_title.grades', count($numbers), ['list' => self::runs($numbers)], $locale));
    }

    /**
     * @param  list<int>  $numbers  ascending, unique
     */
    private static function runs(array $numbers): string
    {
        $runs = [];
        $start = $previous = array_shift($numbers);

        foreach ($numbers as $number) {
            if ($number === $previous + 1) {
                $previous = $number;

                continue;
            }

            $runs[] = [$start, $previous];
            $start = $previous = $number;
        }

        $runs[] = [$start, $previous];

        return implode(', ', array_map(
            fn (array $run): string => $run[0] === $run[1] ? (string) $run[0] : $run[0].'–'.$run[1],
            $runs,
        ));
    }
}
