<?php

namespace App\Support;

class TextEncoding
{
    public static function normalize(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = self::repairMojibake($value);

        $map = [
            'â' => "'",
            'â€™' => "'",
            'â' => "'",
            'â€˜' => "'",
            'â' => "'",
            'â' => "'",
            'â��' => "'",
            'â' => '"',
            'â€œ' => '"',
            'â' => '"',
            'â€' => '"',
            'â' => '"',
            'â' => '"',
            'â' => '-',
            'â' => '-',
            'â€“' => '-',
            'â€”' => '-',
            'â' => '-',
            'â' => '-',
            'â¦' => '...',
            'â€¦' => '...',
            'â¦' => '...',
            'Â ' => ' ',
            'Â' => '',
        ];

        $value = str_replace(array_keys($map), array_values($map), $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{0080}-\x{009F}]/u', '', $value) ?? $value;
        $value = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $value) ?? $value;

        return trim($value);
    }

    private static function repairMojibake(string $value): string
    {
        if (! preg_match('/(?:â|Ã|Â|Ð|Ñ|ð|ï|�)/u', $value)) {
            return $value;
        }

        $best = $value;
        $bestScore = self::mojibakeScore($value);

        foreach (['ISO-8859-1', 'Windows-1252'] as $encoding) {
            $candidate = @mb_convert_encoding($value, $encoding, 'UTF-8');

            if (! is_string($candidate) || ! mb_check_encoding($candidate, 'UTF-8')) {
                continue;
            }

            $score = self::mojibakeScore($candidate);

            if ($score < $bestScore) {
                $best = $candidate;
                $bestScore = $score;
            }
        }

        return $best;
    }

    private static function mojibakeScore(string $value): int
    {
        preg_match_all('/(?:â|Ã|Â|Ð|Ñ|ð|ï¿½|�|[\x{0080}-\x{009F}])/u', $value, $matches);

        return count($matches[0] ?? []);
    }
}
