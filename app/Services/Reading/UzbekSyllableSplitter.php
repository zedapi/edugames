<?php

namespace App\Services\Reading;

/**
 * Phonological syllable division for Uzbek, not orthographic line-break transfer:
 * a first reader says `o-na`, while Decision 339/1995 art. 76 would move `ona` whole.
 */
final class UzbekSyllableSplitter
{
    public const LANGUAGE = 'uz';

    private const VOWELS = ['a', 'e', 'i', 'o', 'u', "o'"];

    private const DIGRAPHS = ['sh', 'ch', 'ng'];

    /**
     * Suffixes whose opening `g` makes a preceding `n` a separate sound (O-404, O-407).
     * Matched as the head of the remainder, so stacked suffix material still matches.
     */
    private const SEAM_SUFFIXES = ['gacha', 'gach', 'gan', 'gina', 'giz', 'guncha', 'ga', 'gi'];

    /**
     * Stems whose `ng` stays one sound although a seam suffix shape follows it.
     * Matched as a prefix of the letter core, so stacked material still matches.
     */
    private const DIGRAPH_STEMS = [
        'chang',
        'dengiz',
        'jang',
        'keng',
        "ko'ngil",
        'ohang',
        'ong',
        'rang',
        'singil',
        "so'ng",
        'teng',
        'tong',
        'yangi',
    ];

    private const MAX_GRAPHEMES = 48;

    public static function supports(?string $language): bool
    {
        return $language === self::LANGUAGE;
    }

    /**
     * The pieces of one whitespace-delimited token; joining them returns the token
     * unchanged, so the separator is the caller's to render.
     *
     * @return list<string>
     */
    public static function split(string $token): array
    {
        if ($token === '') {
            return [''];
        }

        $characters = preg_split('//u', $token, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // Both guards keep a token whole rather than divide it. The ceiling bounds the
        // quadratic work of assemble() and isSeam() on a board render anyone may load; the
        // longest word this project's Uzbek corpus holds is 20 graphemes.
        if (count($characters) > self::MAX_GRAPHEMES) {
            return [$token];
        }

        $first = null;
        $last = null;

        foreach ($characters as $position => $character) {
            if (preg_match('/\p{L}/u', $character) === 1) {
                $first ??= $position;
                $last = $position;
            }
        }

        if ($first === null || $last === null) {
            return [$token];
        }

        $prefix = implode('', array_slice($characters, 0, $first));
        $suffix = implode('', array_slice($characters, $last + 1));
        $core = array_slice($characters, $first, $last - $first + 1);

        $graphemes = self::graphemes($core);

        // A token that carries its own divider is already divided: the renderer draws a hyphen
        // between pieces, so splitting `qip-qizil` further shows the reader `qip--qi-zil`.
        foreach ($graphemes as $grapheme) {
            if ($grapheme['type'] === 'break') {
                return [$token];
            }
        }

        $syllables = self::assemble($graphemes);

        if (count($syllables) < 2) {
            return [$token];
        }

        $syllables[0] = $prefix.$syllables[0];
        $syllables[count($syllables) - 1] .= $suffix;

        return $syllables;
    }

    /**
     * @param  list<string>  $core
     * @return list<array{text: string, type: string}>
     */
    private static function graphemes(array $core): array
    {
        $lower = array_map(static fn (string $character): string => mb_strtolower($character, 'UTF-8'), $core);
        $plain = implode('', $lower);
        $graphemes = [];
        $count = count($core);

        for ($position = 0; $position < $count; $position++) {
            $character = $lower[$position];
            $next = $lower[$position + 1] ?? '';

            if (($character === 'o' || $character === 'g') && $next === "'") {
                $graphemes[] = [
                    'text' => $core[$position].$core[$position + 1],
                    'type' => $character === 'o' ? 'vowel' : 'consonant',
                ];
                $position++;

                continue;
            }

            if (in_array($character.$next, self::DIGRAPHS, true)
                && ! ($next === 'g' && ($lower[$position + 2] ?? '') === "'")
                && ! ($character === 'n' && self::isSeam($plain, $position))) {
                $graphemes[] = [
                    'text' => $core[$position].$core[$position + 1],
                    'type' => 'consonant',
                ];
                $position++;

                continue;
            }

            if ($character === "'") {
                $graphemes[] = ['text' => $core[$position], 'type' => 'tutuq'];

                continue;
            }

            if (preg_match('/\p{L}/u', $character) !== 1) {
                $graphemes[] = ['text' => $core[$position], 'type' => 'break'];

                continue;
            }

            $graphemes[] = [
                'text' => $core[$position],
                'type' => in_array($character, self::VOWELS, true) ? 'vowel' : 'consonant',
            ];
        }

        return $graphemes;
    }

    private static function isSeam(string $plain, int $position): bool
    {
        $remainder = mb_substr($plain, $position + 1);
        $matched = false;

        foreach (self::SEAM_SUFFIXES as $suffix) {
            if (str_starts_with($remainder, $suffix)) {
                $matched = true;

                break;
            }
        }

        if (! $matched) {
            return false;
        }

        foreach (self::DIGRAPH_STEMS as $stem) {
            if (str_starts_with($plain, $stem) && mb_strlen($stem) > $position + 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{text: string, type: string}>  $graphemes
     * @return list<string>
     */
    private static function assemble(array $graphemes): array
    {
        $vowels = [];

        foreach ($graphemes as $position => $grapheme) {
            if ($grapheme['type'] === 'vowel') {
                $vowels[] = $position;
            }
        }

        if (count($vowels) < 2) {
            return [implode('', array_column($graphemes, 'text'))];
        }

        $breaks = [];

        for ($pair = 0; $pair < count($vowels) - 1; $pair++) {
            $left = $vowels[$pair];
            $right = $vowels[$pair + 1];
            $between = range($left + 1, $right - 1);
            $between = $right - $left === 1 ? [] : $between;
            $hard = null;

            foreach ($between as $position) {
                if ($graphemes[$position]['type'] === 'tutuq' || $graphemes[$position]['type'] === 'break') {
                    $hard = $position;
                }
            }

            if ($hard !== null) {
                $breaks[] = $hard + 1;

                continue;
            }

            $breaks[] = match (count($between)) {
                0 => $right,
                1 => $right - 1,
                2 => $left + 2,
                default => $right - 1,
            };
        }

        $syllables = [];
        $current = '';

        foreach ($graphemes as $position => $grapheme) {
            if (in_array($position, $breaks, true) && $current !== '') {
                $syllables[] = $current;
                $current = '';
            }

            $current .= $grapheme['text'];
        }

        if ($current !== '') {
            $syllables[] = $current;
        }

        return $syllables;
    }
}
