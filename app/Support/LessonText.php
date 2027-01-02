<?php

namespace App\Support;

final class LessonText
{
    public const FRACTION = '(?<![\d\/])(?<!\d,)(100|[1-9]\d?)\/(100|[1-9]\d?)(?![\d\/]|,\d)';

    public static function html(string $text): string
    {
        return (string) preg_replace(
            ['/(?<=\d) (?=(?:[mcd]m[²]?|km|m[²]?|kg|g|t|min|soat|h|[мсд]м[²]?|км|м[²]?|кг|г|мин|ч)(?![\p{L}\p{N}²]))/u', '/ ≈ /u', '/(?<![\p{L}\p{N}])-\p{L}+/u', '/`([^`]*)`/u', '/\((?:qold\.|ост\.|residuo) \d+\)|(?<=\d )(?:R|Rest) \d+/u', '/'.self::FRACTION.'/u'],
            ["\u{A0}", "\u{A0}≈\u{A0}", '<span class="ls-nw">$0</span>', '<b class="ls-calc">$1</b>', '<span class="ls-nw">$0</span>', '<span class="ls-frac"><span>$0</span><span aria-hidden="true" data-top="$1" data-low="$2"></span></span>'],
            e(self::grouped($text)),
        );
    }

    public static function grouped(string $text): string
    {
        return (string) preg_replace_callback(
            '/(?<![\d,])\d{5,}/',
            fn (array $number): string => (string) preg_replace('/\B(?=(\d{3})+\z)/', "\u{202F}", $number[0]),
            $text,
        );
    }
}
