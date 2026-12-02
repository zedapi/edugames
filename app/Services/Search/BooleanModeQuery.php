<?php

namespace App\Services\Search;

final class BooleanModeQuery
{
    public const MIN_TOKEN_LENGTH = 3;

    public const MAX_TOKENS = 8;

    private const STOPWORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from',
        'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to',
        'und', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'www',
    ];

    public static function build(string $query): string
    {
        preg_match_all('/[\pL\pN_]+/u', mb_strtolower($query), $matches);

        return collect($matches[0])
            ->filter(fn (string $token): bool => mb_strlen($token) >= self::MIN_TOKEN_LENGTH
                && ! in_array($token, self::STOPWORDS, true))
            ->unique()
            ->take(self::MAX_TOKENS)
            ->map(fn (string $token): string => '+'.$token.'*')
            ->implode(' ');
    }
}
