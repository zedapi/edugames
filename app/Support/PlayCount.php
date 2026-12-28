<?php

namespace App\Support;

final class PlayCount
{
    public static function label(int $count, string $key = 'games.plays_count'): string
    {
        $count = max(0, $count);

        return trans_choice($key, $count, [
            'count' => str_replace(' ', "\u{00A0}", number_format($count, 0, '.', ' ')),
        ]);
    }
}
