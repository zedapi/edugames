<?php

namespace App\Support;

class ContentLanguages
{
    /**
     * The full language map keyed by code: ['native' => ..., 'english' => ...].
     *
     * @return array<string, array{native: string, english: string}>
     */
    public static function map(): array
    {
        return config('content_languages', []);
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

    /**
     * The handful of languages promoted to one-tap pills in the pickers. Derived
     * from the UI locales so the two lists can never drift apart.
     *
     * @return array<int, array{code: string, native: string, english: string}>
     */
    public static function quick(): array
    {
        $codes = array_values(array_filter(
            Localization::enabledLocales(),
            fn ($code): bool => self::isSupported((string) $code),
        ));

        return array_map(
            fn (string $code): array => [
                'code' => $code,
                'native' => self::nativeName($code),
                'english' => self::englishName($code),
            ],
            $codes,
        );
    }

    /**
     * @return array<int, string>
     */
    public static function quickCodes(): array
    {
        return array_column(self::quick(), 'code');
    }

    /**
     * Every language that is not already a quick pill.
     *
     * @return array<int, array{code: string, native: string, english: string}>
     */
    public static function rest(): array
    {
        $quick = self::quickCodes();

        return array_values(array_filter(
            self::all(),
            fn (array $language): bool => ! in_array($language['code'], $quick, true),
        ));
    }

    public static function isSupported(?string $code): bool
    {
        return is_string($code) && array_key_exists($code, self::map());
    }

    /**
     * Canonicalizes the shape of a submitted code ("EN_us" -> "en") without
     * judging whether it is supported, so an unknown code still reaches the
     * validator and fails as invalid rather than as missing.
     */
    public static function normalize(?string $code): ?string
    {
        if (! is_string($code) || $code === '') {
            return null;
        }

        $code = str_replace('_', '-', strtolower(trim($code)));

        return explode('-', $code)[0] ?: null;
    }

    public static function nativeName(string $code): string
    {
        return (string) (self::map()[$code]['native'] ?? strtoupper($code));
    }

    public static function englishName(string $code): string
    {
        return (string) (self::map()[$code]['english'] ?? strtoupper($code));
    }

    /**
     * Picker payload for a code that may not be in the map (legacy rows), so a
     * saved value always renders as something meaningful.
     *
     * @return array{code: string, native: string, english: string}|null
     */
    public static function find(?string $code): ?array
    {
        $code = self::normalize($code);

        if ($code === null || ! self::isSupported($code)) {
            return null;
        }

        return [
            'code' => $code,
            'native' => self::nativeName($code),
            'english' => self::englishName($code),
        ];
    }
}
