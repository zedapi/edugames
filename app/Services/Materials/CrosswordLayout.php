<?php

namespace App\Services\Materials;

final class CrosswordLayout
{
    private const APOSTROPHES = [
        "\u{2018}",
        "\u{2019}",
        "\u{201B}",
        "\u{2032}",
        "\u{02BB}",
        "\u{02BC}",
        "\u{02B9}",
        "\u{FF07}",
        "\u{00B4}",
        '`',
    ];

    public static function tokens(string $word): array
    {
        return self::split($word, true);
    }

    public static function letterTokens(string $word): array
    {
        return self::split($word, false);
    }

    public static function wordTokens(array $word): array
    {
        $text = (string) ($word['word'] ?? '');
        $tokens = self::tokens($text);
        $length = self::declaredLength($word);

        if ($length === null || $length === count($tokens)) {
            return $tokens;
        }

        $letters = self::letterTokens($text);

        return count($letters) === $length ? $letters : $tokens;
    }

    public static function normalizeCell(mixed $value): ?string
    {
        return $value === null ? null : mb_strtoupper(str_replace(self::APOSTROPHES, "'", (string) $value));
    }

    public static function lengthMismatches(array $words): array
    {
        $mismatches = [];

        foreach ($words as $index => $word) {
            $length = is_array($word) ? self::declaredLength($word) : null;

            if ($length === null) {
                continue;
            }

            $tokens = self::wordTokens($word);

            if ($length !== count($tokens)) {
                $mismatches[] = [
                    'index' => $index,
                    'number' => (int) ($word['number'] ?? 0),
                    'direction' => (string) ($word['direction'] ?? ''),
                    'word' => (string) ($word['word'] ?? ''),
                    'length' => $length,
                    'cells' => count($tokens),
                ];
            }
        }

        return $mismatches;
    }

    public static function conflicts(array $words): array
    {
        $cells = [];

        foreach ($words as $index => $word) {
            if (! is_array($word)) {
                continue;
            }

            foreach (self::wordCells($word) as [$x, $y, $token]) {
                $cells["{$x}:{$y}"]['x'] = $x;
                $cells["{$x}:{$y}"]['y'] = $y;
                $cells["{$x}:{$y}"]['entries'][] = [
                    'index' => $index,
                    'number' => (int) ($word['number'] ?? 0),
                    'direction' => (string) ($word['direction'] ?? ''),
                    'word' => (string) ($word['word'] ?? ''),
                    'letter' => $token,
                ];
            }
        }

        return array_values(array_filter(
            $cells,
            fn (array $cell): bool => count(array_unique(array_column($cell['entries'], 'letter'))) > 1,
        ));
    }

    public static function wordCells(array $word, ?int $startY = null): array
    {
        $down = ($word['direction'] ?? null) === 'down';
        $x = (int) ($word['x'] ?? 0);
        $y = $startY ?? (int) ($word['y'] ?? 0);
        $cells = [];

        foreach (self::wordTokens($word) as $index => $token) {
            $cells[] = [$down ? $x : $x + $index, $down ? $y + $index : $y, $token];
        }

        return $cells;
    }

    public static function downStartFitsCrossings(array $words, int $index, int $startY): bool
    {
        $occupied = [];

        foreach ($words as $otherIndex => $other) {
            if ($otherIndex === $index || ! is_array($other)) {
                continue;
            }

            foreach (self::wordCells($other) as [$x, $y, $token]) {
                $occupied["{$x}:{$y}"] = $token;
            }
        }

        foreach (self::wordCells($words[$index], $startY) as [$x, $y, $token]) {
            if (isset($occupied["{$x}:{$y}"]) && $occupied["{$x}:{$y}"] !== $token) {
                return false;
            }
        }

        return true;
    }

    private static function declaredLength(array $word): ?int
    {
        $length = $word['length'] ?? null;

        return is_numeric($length) && (int) $length >= 1 ? (int) $length : null;
    }

    private static function split(string $word, bool $digraphs): array
    {
        $word = mb_strtoupper(str_replace(self::APOSTROPHES, "'", trim($word)));
        $word = preg_replace('/[\s\-\x{2010}-\x{2014}\x{2212}\x{00AD}]+/u', '', $word) ?: '';
        preg_match_all('/\X/u', $word, $matches);

        $tokens = [];
        $chunks = $matches[0];

        for ($index = 0; $index < count($chunks); $index += 1) {
            $chunk = $chunks[$index];

            if ($chunk === "'") {
                $last = count($tokens) - 1;
                if ($last >= 0) {
                    $tokens[$last] .= "'";
                }

                continue;
            }

            if ($digraphs && in_array($chunk, ['C', 'S'], true) && (($chunks[$index + 1] ?? null) === 'H')) {
                $tokens[] = $chunk.'H';
                $index += 1;

                continue;
            }

            $tokens[] = $chunk;
        }

        return $tokens;
    }
}
