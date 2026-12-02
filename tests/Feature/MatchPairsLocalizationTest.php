<?php

function flattenMatchPairsKeys(array $items, string $prefix = ''): array
{
    $keys = [];

    foreach ($items as $key => $value) {
        $full = $prefix === '' ? $key : $prefix.'.'.$key;

        if (is_array($value)) {
            $keys = array_merge($keys, flattenMatchPairsKeys($value, $full));

            continue;
        }

        $keys[] = $full;
    }

    sort($keys);

    return $keys;
}

it('keeps match pairs play translations aligned across enabled locales', function (): void {
    $expected = flattenMatchPairsKeys((require lang_path('en/games.php'))['match_pairs']['play']);
    $locales = array_keys(config('localization.enabled', []));

    foreach ($locales as $locale) {
        $actual = flattenMatchPairsKeys((require lang_path($locale.'/games.php'))['match_pairs']['play']);
        expect($actual)->toEqual($expected);
    }
});
