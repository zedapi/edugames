<?php

namespace App\Support;

use Closure;

final class BuilderErrorOrder
{
    private const UNMAPPED = [PHP_INT_MAX, 0, 0];

    private const ONLINE_QUIZ_FIELDS = [
        'name' => 0,
        'description' => 1,
        'language' => 4,
        'subject_id' => 5,
        'visibility' => 6,
        'questions' => 10,
    ];

    private const ONLINE_QUIZ_CONTROLS = [
        'question_id' => 0,
        'question_text' => 1,
        'option_a' => 3,
        'option_b' => 4,
        'option_c' => 5,
        'option_d' => 6,
        'correct_option' => 7,
        'time_limit_sec' => 8,
        'points' => 9,
    ];

    private const ONLINE_QUIZ_IMAGE_CONTROL = 2;

    private const JEOPARDY_FIELDS = [
        'title' => 0,
        'description' => 1,
        'language' => 4,
        'subject_id' => 5,
        'visibility' => 6,
        'board_rows' => 7,
        'point_step' => 7,
        'categories' => 7,
        'questions' => 7,
    ];

    private const JEOPARDY_CATEGORIES = 8;

    private const JEOPARDY_CELLS = 9;

    private const JEOPARDY_CONTROLS = ['caption' => 1, 'answer' => 2];

    public static function onlineQuiz(int $questionCount): Closure
    {
        return static function (string $key) use ($questionCount): array {
            if (array_key_exists($key, self::ONLINE_QUIZ_FIELDS)) {
                return [self::ONLINE_QUIZ_FIELDS[$key], -1, 0];
            }

            $shared = self::sharedField($key);

            if ($shared !== null) {
                return $shared;
            }

            if (preg_match('/^questions\.(\d+)\.([a-z_]+)$/', $key, $match) !== 1 || (int) $match[1] >= $questionCount) {
                return self::UNMAPPED;
            }

            return [20, (int) $match[1], self::ONLINE_QUIZ_CONTROLS[$match[2]] ?? self::ONLINE_QUIZ_IMAGE_CONTROL];
        };
    }

    /**
     * @param  list<string>  $categories
     * @param  list<array{category: string, points: int}>  $postedSlots
     */
    public static function jeopardy(array $categories, int $columns, array $postedSlots, int $rows, int $pointStep): Closure
    {
        $names = array_map(self::categoryName(...), $categories);
        $keys = array_map(fn (string $name): string => mb_strtolower($name, 'UTF-8'), $names);
        $columns = max(1, $columns);
        $pointStep = max(1, $pointStep);

        return static function (string $key) use ($names, $keys, $columns, $postedSlots, $rows, $pointStep): array {
            if (array_key_exists($key, self::JEOPARDY_FIELDS)) {
                return [self::JEOPARDY_FIELDS[$key], -1, 0];
            }

            $shared = self::sharedField($key);

            if ($shared !== null) {
                return $shared;
            }

            if (preg_match('/^categories\.(\d+)$/', $key, $match) === 1) {
                return (int) $match[1] < count($names) ? [self::JEOPARDY_CATEGORIES, (int) $match[1], 0] : [self::JEOPARDY_FIELDS['categories'], -1, 0];
            }

            if (preg_match('/^questions\.(\d+)\.([a-z_]+)/', $key, $match) !== 1) {
                return self::UNMAPPED;
            }

            $slot = $postedSlots[(int) $match[1]] ?? [];
            $name = self::categoryName((string) ($slot['category'] ?? ''));
            $categoryIndex = array_search($name, $names, true);

            if ($categoryIndex === false) {
                $categoryIndex = array_search(mb_strtolower($name, 'UTF-8'), $keys, true);
            }

            $level = (int) round(((int) ($slot['points'] ?? 0)) / $pointStep);

            if ($categoryIndex === false || $level < 1 || $level > $rows) {
                return self::UNMAPPED;
            }

            return [self::JEOPARDY_CELLS, ($level - 1) * $columns + $categoryIndex, self::JEOPARDY_CONTROLS[$match[2]] ?? 0];
        };
    }

    /**
     * @return array{int, int, int}|null
     */
    private static function sharedField(string $key): ?array
    {
        if (preg_match('/^grade_(id|ids|ids\.\d+)$/', $key) === 1) {
            return [2, -1, 0];
        }

        if (preg_match('/^(cover_image|cover_media_(uuid|id)|existing_cover_media_(uuid|id)|remove_cover_image)$/', $key) === 1) {
            return [3, -1, 0];
        }

        return null;
    }

    private static function categoryName(string $value): string
    {
        return preg_replace('/\s+/u', ' ', trim($value)) ?? '';
    }
}
