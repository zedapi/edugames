<?php

namespace App\Support;

use Illuminate\Support\Str;
use Normalizer;

final class SearchText
{
    private const CYRILLIC = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd',
        'е' => 'e', 'ё' => 'yo', 'ж' => 'j', 'з' => 'z', 'и' => 'i',
        'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n',
        'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
        'у' => 'u', 'ф' => 'f', 'х' => 'x', 'ц' => 'ts', 'ч' => 'ch',
        'ш' => 'sh', 'щ' => 'sh', 'ъ' => '', 'ы' => 'y', 'ь' => '',
        'э' => 'e', 'ю' => 'yu', 'я' => 'ya', 'ў' => 'o', 'ғ' => 'g',
        'қ' => 'q', 'ҳ' => 'h',
    ];

    public static function query(string $text): string
    {
        return self::fold($text, false);
    }

    public static function index(string $text): string
    {
        return implode(' ', self::variants($text));
    }

    /** @return list<string> */
    public static function variants(string $text): array
    {
        $primary = self::fold($text, false);
        $alternate = self::fold($text, true);

        return $primary === $alternate ? [$primary] : [$primary, $alternate];
    }

    private const APOSTROPHES = ["'", 'ʼ', 'ʻ', '‘', '’', '`', '´', '＇'];

    private static function fold(string $text, bool $alternate): string
    {
        // Before NFKC, which decomposes `´` into a space and a combining accent that no
        // later pass can recognise. The list therefore carries the compatibility forms
        // (`＇`) itself rather than waiting for NFKC to fold them.
        $text = str_replace(self::APOSTROPHES, '', $text);
        $text = mb_strtolower(Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text);
        $map = self::CYRILLIC;
        if ($alternate) {
            $map['ж'] = 'zh';
        }
        $text = Str::ascii(strtr($text, $map));
        $text = preg_replace_callback('/(?<![a-z0-9])(?:(\d{1,2})\s*[- ]\s*(?:sinf|klass)|grade\s+(\d{1,2}))(?![a-z0-9])/i',
            static fn (array $match): string => 'sinf'.str_pad((string) ((int) ($match[1] !== '' ? $match[1] : $match[2])), 2, '0', STR_PAD_LEFT),
            $text) ?? $text;

        return preg_replace('/\s+/u', ' ', trim($text)) ?? '';
    }
}
