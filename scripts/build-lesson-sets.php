<?php

declare(strict_types=1);

use App\Services\Lessons\LessonNotation;
use App\Support\MathsCalculation;
use Random\Engine\Mt19937;
use Random\Randomizer;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/lesson-sets-wave-two.php';
require __DIR__.'/lesson-sets-languages.php';

const LESSON_SET_SEED = 20261228;

const LESSON_SET_ATTEMPTS = 20000;

const LESSON_SETS = [
    'lesson-uz-g1-add-cross-ten' => [
        'grade' => 1,
        'count' => 20,
        'title' => "1-sinf matematika: o'nlikdan o'tib qo'shish, 20 ta savol",
        'description' => "9 + 2, 6 + 7 kabi o'nlikdan o'tib qo'shishga oid 20 ta misol. 1-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'lesson-uz-g2-multiply-first' => [
        'grade' => 2,
        'count' => 20,
        'title' => "2-sinf matematika: ko'paytirish nima, 20 ta savol",
        'description' => "Bir xil qo'shiluvchilar yig'indisini ko'paytirish bilan yozish va dastlabki ko'paytmalar: 20 ta savol. 2-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'lesson-uz-g4-order-of-operations' => [
        'grade' => 4,
        'count' => 30,
        'title' => '4-sinf matematika: amallar tartibi, 30 ta savol',
        'description' => "Qavsli va qavssiz ifodalarda amallar tartibiga oid 30 ta misol. 4-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
];

const LESSON_SET_ADDENDS = [[2, 9], [3, 8], [4, 9], [5, 6], [5, 9], [6, 6], [6, 7], [7, 7], [7, 8], [8, 8], [8, 9], [9, 9]];

const LESSON_SET_REPEATED = [[2, 3], [3, 2], [3, 5], [4, 3], [4, 5], [5, 2], [5, 4], [6, 3], [8, 2], [9, 4]];

const LESSON_SET_FACTORS = [[2, 3], [2, 6], [2, 8], [2, 9], [3, 8], [3, 9], [4, 2], [4, 7], [5, 5], [5, 6]];

function failLessonSets(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

function lessonSetWhole(string $expression): ?int
{
    try {
        [$value, $divisor] = MathsCalculation::value(MathsCalculation::tree($expression));
    } catch (InvalidArgumentException) {
        return null;
    }

    return $divisor === 1 && $value >= 0 ? $value : null;
}

function lessonSetSum(int $left, int $right): array
{
    $value = $left + $right;

    return ["{$left} + {$right} = ?", $value, [$value - 1, $value + 1, $value - 2, $value + 2, $value - 10, $value + 10]];
}

function lessonSetFirstGrade(): array
{
    $questions = [];

    foreach (LESSON_SET_ADDENDS as [$left, $right]) {
        $questions[] = lessonSetSum($left, $right);

        if ($left !== $right) {
            $questions[] = lessonSetSum($right, $left);
        }
    }

    return $questions;
}

function lessonSetSecondGrade(): array
{
    return [
        ...array_map(fn (array $pair): array => [
            implode(' + ', array_fill(0, $pair[1], $pair[0]))." = {$pair[0]} · ?",
            $pair[1],
            [$pair[0], $pair[1] + 1, $pair[1] - 1, $pair[0] * $pair[1], $pair[1] + 2],
        ], LESSON_SET_REPEATED),
        ...array_map(function (array $pair): array {
            [$left, $right] = $pair;
            $value = $left * $right;

            return ["{$left} · {$right} = ?", $value, [$left + $right, $value + $left, $value - $left, $value + $right, $value - $right, $value + 1, $value - 1]];
        }, LESSON_SET_FACTORS),
    ];
}

function lessonSetFourthGrade(Randomizer $random): array
{
    $forms = [
        ['%d + %d · %d', '(%d + %d) · %d', 5],
        ['%d − %d · %d', '(%d − %d) · %d', 5],
        ['%d + %d : %d', '(%d + %d) : %d', 3],
        ['%d − %d : %d', '(%d − %d) : %d', 3],
        ['(%d + %d) · %d', '%d + %d · %d', 4],
        ['(%d − %d) · %d', '%d − %d · %d', 3],
        ['(%d + %d) : %d', '%d + %d : %d', 2],
        ['(%d − %d) : %d', '%d − %d : %d', 2],
        ['%d − %d + %d', '%d − (%d + %d)', 2],
        ['%d : %d · %d', '%d : (%d · %d)', 1],
    ];
    $questions = [];

    foreach ($forms as [$form, $slip, $count]) {
        for ($attempt = 0, $made = 0; $made < $count; $attempt++) {
            if ($attempt === LESSON_SET_ATTEMPTS) {
                failLessonSets("No question for {$form}");
            }

            $numbers = [$random->getInt(6, 96), $random->getInt(2, 60), $random->getInt(2, 9)];
            $expression = sprintf($form, ...$numbers);
            $value = lessonSetWhole($expression);
            $bracket = preg_match('/\((.+)\)/u', $expression, $inside) === 1 ? lessonSetWhole($inside[1]) : 0;
            $first = str_starts_with($form, '%d : ') ? lessonSetWhole("{$numbers[0]} : {$numbers[1]}") : 0;
            $large = preg_match('/%d(?: ·| :) %d/', str_replace('(', '', $form)) === 1 && str_contains($form, '·') && ! str_contains($form, '(') && $numbers[1] > 9;

            if ($value === null || $value < 2 || $value > 100 || $bracket === null || $bracket > 90 || $first === null || $large || isset($questions[$expression])) {
                continue;
            }

            $wrong = lessonSetWhole(sprintf($slip, ...$numbers));

            if ($wrong === $value) {
                continue;
            }

            $questions[$expression] = [
                "{$expression} = ?",
                $value,
                [$wrong, $value + 10, $value - 10, $value + $numbers[2], $value - $numbers[2], $value + 1, $value - 1, $value + 2],
            ];
            $made++;
        }
    }

    return array_values($questions);
}

function lessonSetArrange(Randomizer $random, array $questions): array
{
    $places = $random->shuffleArray(array_map(fn (int $at): int => $at % 4, array_keys($questions)));
    $questions = $random->shuffleArray($questions);

    return array_map(function (array $question, int $place) use ($random): array {
        [$prompt, $right, $near] = $question;
        $near = array_values(array_unique(array_filter($near, fn (int|string|null $value): bool => $value !== null && $value !== '' && (is_string($value) || $value > 0) && $value !== $right)));

        if (count($near) < 3) {
            failLessonSets("Too few wrong answers: {$prompt}");
        }

        $wrong = $random->shuffleArray([$near[0], ...array_slice($random->shuffleArray(array_slice($near, 1)), 0, 2)]);
        array_splice($wrong, $place, 0, [$right]);

        return ['prompt' => $prompt, 'options' => array_map(strval(...), $wrong), 'correct_option' => $place];
    }, $questions, $places);
}

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$stale = [];

$second = lessonSetsWaveTwo();
$foreign = lessonSetsInLanguages();
$sets = LESSON_SETS + $second + $foreign;

foreach ($sets as $source => $set) {
    $language = $set['language'] ?? LessonNotation::BASE;
    $notation = LessonNotation::of($language);
    $seed = match (true) {
        isset($second[$source]) => LESSON_SET_WAVE_TWO_SEED + array_search($source, array_keys($second), true),
        isset($foreign[$source]) => LESSON_SET_LANGUAGES_SEED + array_search($source, array_keys($foreign), true),
        default => LESSON_SET_SEED + $set['grade'],
    };
    $random = new Randomizer(new Mt19937($seed));
    $questions = match ($source) {
        'lesson-uz-g1-add-cross-ten' => lessonSetFirstGrade(),
        'lesson-uz-g2-multiply-first' => lessonSetSecondGrade(),
        'lesson-uz-g4-order-of-operations' => lessonSetFourthGrade($random),
        default => $set['questions'](),
    };

    if (count($questions) !== $set['count']) {
        failLessonSets("Wrong number of questions: {$source} has ".count($questions));
    }

    $json = json_encode([
        'source' => $source,
        'game_key' => 'tug_of_war',
        'title' => $set['title'],
        'description' => $set['description'],
        'language' => $language,
        'subject_code' => 'matematika',
        'grades' => [$set['grade']],
        'level' => $set['grade'] <= 2 ? 'easy' : 'medium',
        'questions' => array_map(fn (array $question): array => [
            'prompt' => $notation->shown($question['prompt']),
            'options' => array_map($notation->shown(...), $question['options']),
            'correct_option' => $question['correct_option'],
        ], lessonSetArrange($random, $questions)),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $json = preg_replace_callback('/^ +/m', fn (array $indent): string => str_repeat(' ', intdiv(strlen($indent[0]), 2)), $json)."\n";
    $file = "{$root}/database/official-sets/{$language}/{$source}.json";

    if (! $check) {
        file_put_contents($file, $json);
    } elseif (! is_file($file) || file_get_contents($file) !== $json) {
        $stale[] = $source;
    }
}

if ($stale !== []) {
    failLessonSets('Out of date: '.implode(', ', $stale));
}

echo ($check ? 'Checked ' : 'Wrote ').count($sets).' lesson sets.'.PHP_EOL;
