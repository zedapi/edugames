<?php

namespace App\Services\Reading;

/**
 * One tokenisation for both sides: a word index means the same thing in the browser
 * and in the stored probe.
 */
final class ReadingPassageText
{
    public const MAX_WORDS = 600;

    public static function normalize(string $body): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $body);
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
