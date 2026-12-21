<?php

namespace App\Services\Reading;

/**
 * One tokenisation for both sides: a word index means the same thing in the browser
 * and in the stored probe.
 */
final class ReadingPassageText
{
    public const MAX_WORDS = 600;

    /**
     * The syllable splitter reads `o'`, `g'` and the tutuq belgisi as one ASCII
     * apostrophe, so a model's U+02BB or an iOS keyboard's U+2019 is folded on write.
     */
    private const APOSTROPHES = ["\u{02BB}", "\u{02BC}", "\u{2018}", "\u{2019}", "\u{2032}", "\u{00B4}", '`'];

    public static function normalize(string $body): string
    {
        $normalized = str_replace(self::APOSTROPHES, "'", $body);
        $normalized = str_replace(["\r\n", "\r"], "\n", $normalized);
        $normalized = preg_replace('/[ \t]+/u', ' ', $normalized) ?? $normalized;
        $normalized = preg_replace('/\n{3,}/u', "\n\n", $normalized) ?? $normalized;

        return trim($normalized);
    }

    /**
     * @return list<string>
     */
    public static function words(string $body): array
    {
        $words = [];

        foreach (self::paragraphs($body) as $paragraph) {
            foreach ($paragraph as $token) {
                if ($token['index'] !== null) {
                    $words[] = $token['text'];
                }
            }
        }

        return $words;
    }

    public static function wordCount(string $body): int
    {
        return count(self::words($body));
    }

    /**
     * @return list<list<array{index: int|null, text: string}>>
     */
    public static function paragraphs(string $body): array
    {
        $paragraphs = [];
        $index = 0;

        foreach (preg_split('/\n+/u', self::normalize($body)) ?: [] as $line) {
            $line = trim((string) $line);

            if ($line === '') {
                continue;
            }

            $tokens = [];

            foreach (preg_split('/\s+/u', $line) ?: [] as $chunk) {
                $chunk = (string) $chunk;

                if ($chunk === '') {
                    continue;
                }

                $isWord = preg_match('/[\p{L}\p{N}]/u', $chunk) === 1;
                $tokens[] = [
                    'index' => $isWord ? $index : null,
                    'text' => $chunk,
                ];

                if ($isWord) {
                    $index++;
                }
            }

            if ($tokens !== []) {
                $paragraphs[] = $tokens;
            }
        }

        return $paragraphs;
    }
}
