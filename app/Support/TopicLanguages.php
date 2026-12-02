<?php

namespace App\Support;

class TopicLanguages
{
    /**
     * The full language map keyed by code: ['native' => ..., 'english' => ...].
     *
     * @return array<string, array{native: string, english: string}>
     */
    public static function map(): array
    {
        return config('topic_languages', []);
    }

    /**
     * Ordered picker list: [['code' => ..., 'native' => ..., 'english' => ...], ...].
     *
     * @return array<int, array{code: string, native: string, english: string}>
     */
    public static function all(): array
    {
        $list = [];

        foreach (self::map() as $code => $names) {
            $list[] = [
                'code' => (string) $code,
                'native' => (string) $names['native'],
                'english' => (string) $names['english'],
            ];
        }

        return $list;
    }

    /**
     * @return array<int, string>
     */
    public static function codes(): array
    {
        return array_keys(self::map());
    }

    public static function isSupported(?string $code): bool
    {
        return is_string($code) && array_key_exists($code, self::map());
    }

    public static function nativeName(string $code): string
    {
        return (string) (self::map()[$code]['native'] ?? strtoupper($code));
    }

    public static function englishName(string $code): string
    {
        return (string) (self::map()[$code]['english'] ?? 'English');
    }
}
