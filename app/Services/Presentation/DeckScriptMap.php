<?php

declare(strict_types=1);

/**
 * Expected script families per content language, for the advisory check in
 * DeckEngine. A code absent from the map is written in the Latin alphabet.
 * Framework-free, like the engine beside it.
 */
const DECK_SCRIPT_FAMILIES = [
    'ab' => ['Cyrillic'],
    'av' => ['Cyrillic'],
    'ba' => ['Cyrillic'],
    'be' => ['Cyrillic'],
    'bg' => ['Cyrillic'],
    'ce' => ['Cyrillic'],
    'cu' => ['Cyrillic'],
    'cv' => ['Cyrillic'],
    'kk' => ['Cyrillic'],
    'kv' => ['Cyrillic'],
    'ky' => ['Cyrillic'],
    'mk' => ['Cyrillic'],
    'mn' => ['Cyrillic'],
    'os' => ['Cyrillic'],
    'ru' => ['Cyrillic'],
    'sr' => ['Cyrillic', 'Latin'],
    'tg' => ['Cyrillic'],
    'tt' => ['Cyrillic'],
    'uk' => ['Cyrillic'],

    'el' => ['Greek'],
    'hy' => ['Armenian'],
    'ka' => ['Georgian'],

    'ar' => ['Arabic'],
    'fa' => ['Arabic'],
    'ks' => ['Arabic'],
    'ku' => ['Arabic', 'Latin'],
    'ps' => ['Arabic'],
    'sd' => ['Arabic'],
    'ug' => ['Arabic', 'Latin'],
    'ur' => ['Arabic'],

    'he' => ['Hebrew'],
    'yi' => ['Hebrew'],

    'hi' => ['Devanagari'],
    'mr' => ['Devanagari'],
    'ne' => ['Devanagari'],
    'sa' => ['Devanagari', 'Latin'],
    'pi' => ['Devanagari', 'Latin'],

    'as' => ['Bengali'],
    'bn' => ['Bengali'],
    'pa' => ['Gurmukhi'],
    'gu' => ['Gujarati'],
    'or' => ['Oriya'],
    'ta' => ['Tamil'],
    'te' => ['Telugu'],
    'kn' => ['Kannada'],
    'ml' => ['Malayalam'],
    'si' => ['Sinhala'],
    'dv' => ['Thaana'],

    'th' => ['Thai'],
    'lo' => ['Lao'],
    'bo' => ['Tibetan'],
    'dz' => ['Tibetan'],
    'my' => ['Myanmar'],
    'km' => ['Khmer'],

    'am' => ['Ethiopic'],
    'ti' => ['Ethiopic'],

    'zh' => ['Han'],
    'ja' => ['Han', 'Hiragana', 'Katakana'],
    'ko' => ['Hangul'],
    'ii' => ['Yi'],

    'cr' => ['Canadian_Aboriginal', 'Latin'],
    'iu' => ['Canadian_Aboriginal', 'Latin'],
    'oj' => ['Canadian_Aboriginal', 'Latin'],
];

/** Every family the advisory check can name as the dominant script of a deck. */
const DECK_SCRIPT_CANDIDATES = [
    'Latin', 'Cyrillic', 'Greek', 'Arabic', 'Hebrew', 'Armenian', 'Georgian',
    'Devanagari', 'Bengali', 'Gurmukhi', 'Gujarati', 'Oriya', 'Tamil', 'Telugu',
    'Kannada', 'Malayalam', 'Sinhala', 'Thaana', 'Thai', 'Lao', 'Tibetan',
    'Myanmar', 'Khmer', 'Ethiopic', 'Han', 'Hiragana', 'Katakana', 'Hangul',
    'Yi', 'Canadian_Aboriginal',
];
