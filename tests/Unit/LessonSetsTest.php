<?php

use App\Support\MathsCalculation;

const LESSON_SETS_WAVE_TWO = [
    'lesson-uz-g1-missing-part', 'lesson-uz-g1-how-many-more', 'lesson-uz-g1-measure-cm', 'lesson-uz-g1-equality',
    'lesson-uz-g2-share-equally', 'lesson-uz-g2-times-as-many', 'lesson-uz-g2-subtract-open-ten', 'lesson-uz-g2-clock',
    'lesson-uz-g3-kilogram-gram', 'lesson-uz-g3-share-of-number', 'lesson-uz-g3-area-perimeter', 'lesson-uz-g3-zero-in-quotient',
    'lesson-uz-g4-decimals-compare', 'lesson-uz-g4-fractions-compare', 'lesson-uz-g4-fractions-add', 'lesson-uz-g4-rounding',
];

const LESSON_SETS_IN_LANGUAGES = [
    'lesson-en-g1-add-cross-ten', 'lesson-en-g2-equal-groups', 'lesson-en-g2-clock', 'lesson-en-g2-subtract-open-ten', 'lesson-en-g4-remainder', 'lesson-en-g3-fractions-compare',
    'lesson-ru-g1-add-cross-ten', 'lesson-ru-g2-equal-groups', 'lesson-ru-g2-times-as-many', 'lesson-ru-g2-subtract-open-ten', 'lesson-ru-g3-remainder', 'lesson-ru-g3-order-of-operations',
    'lesson-de-g1-add-cross-ten', 'lesson-de-g2-equal-groups', 'lesson-de-g2-clock', 'lesson-de-g2-subtract-open-ten', 'lesson-de-g3-remainder', 'lesson-de-g4-order-of-operations',
    'lesson-es-g1-add-cross-ten', 'lesson-es-g2-equal-groups', 'lesson-es-g2-clock', 'lesson-es-g2-subtract-open-ten', 'lesson-es-g4-remainder', 'lesson-es-g3-fractions-compare',
];

const LESSON_SET_SPOKEN = [
    'half past 7' => '7:30', 'half past 1' => '1:30', 'quarter past 5' => '5:15', 'quarter past 8' => '8:15', 'quarter to 5' => '4:45', 'quarter to 7' => '6:45',
    'halb acht' => '7:30', 'halb zwei' => '1:30', 'Viertel nach fünf' => '5:15', 'Viertel nach acht' => '8:15', 'Viertel vor fünf' => '4:45', 'Viertel vor sieben' => '6:45',
    'siete y media' => '7:30', 'una y media' => '1:30', 'cinco y cuarto' => '5:15', 'ocho y cuarto' => '8:15', 'minutos para las cinco' => '4:45', 'minutos para las siete' => '6:45',
];

function lessonSetNumber(string $text): float
{
    [$top, $bottom] = array_pad(explode('/', str_replace(',', '.', $text)), 2, '1');

    return round((float) $top / (float) $bottom, 9);
}

function lessonSetMinutes(string $time): int
{
    [$hour, $minute] = array_map(intval(...), explode(':', $time));

    return ($hour * 60 + $minute) % 720;
}

function lessonSetAnswers(string $prompt): ?Closure
{
    $number = fn (float|int $right): Closure => fn (string $option): bool => abs(lessonSetNumber($option) - $right) < 1e-9;
    $time = fn (int $right): Closure => fn (string $option): bool => lessonSetMinutes($option) === $right % 720;
    $read = function (string $pattern) use ($prompt): ?array {
        return preg_match($pattern, $prompt, $found) === 1 ? array_slice($found, 1) : null;
    };

    if ($given = $read('/^(\d+) soni (\d+) dan nechta (?:ko\'p|kam)\?$/')) {
        return $number(abs($given[0] - $given[1]));
    }

    if ($given = $read('/^Kesma (\d+) dan (\d+) gacha\. Necha santimetr\?$/')) {
        return $number($given[1] - $given[0]);
    }

    if ($given = $read('/^(\d+) dan (\d+) (ta|marta) ko\'p son qaysi\?$/')) {
        return $number($given[2] === 'ta' ? $given[0] + $given[1] : $given[0] * $given[1]);
    }

    if ($given = $read('/^Kichik mil (\d+) bilan (\d+) orasida, katta mil (\d+) da\. Soat necha\?$/')) {
        return (int) $given[1] === $given[0] + 1 ? $time($given[0] * 60 + $given[2] * 5) : null;
    }

    if ($given = $read('/^(\d+:\d\d) dan (\d+) minut keyin soat necha\?$/')) {
        return $time(lessonSetMinutes($given[0]) + $given[1]);
    }

    if ($given = $read('/^(\d+) kg (\d+) g necha gramm\?$/')) {
        return $number($given[0] * 1000 + $given[1]);
    }

    if ($given = $read('/^(\d+) ning 1\/(\d+) qismi nechaga teng\?$/')) {
        return $number($given[0] / $given[1]);
    }

    if ($given = $read('/^Bo\'yi (\d+) m, eni (\d+) m\. (Yuzi necha m²|Perimetri necha m)\?$/u')) {
        return $number($given[2] === 'Perimetri necha m' ? ($given[0] + $given[1]) * 2 : $given[0] * $given[1]);
    }

    if ($given = $read('/^(.+): eng (katta|kichik) (?:o\'nli )?kasr qaysi\?$/')) {
        $numbers = array_map(lessonSetNumber(...), explode('; ', $given[0]));

        return count(array_unique($numbers, SORT_NUMERIC)) === 4 ? $number($given[1] === 'katta' ? max($numbers) : min($numbers)) : null;
    }

    if ($given = $read('/^(\d+) sonini (yuz|o\'n)liklargacha yaxlitlang\.$/')) {
        return $number(round((int) $given[0], $given[1] === 'yuz' ? -2 : -1));
    }

    if ($given = $read('/^(\d+)\/(\d+) ([+−]) (\d+)\/\2 = \?$/u')) {
        return $number(round(($given[2] === '+' ? $given[0] + $given[3] : $given[0] - $given[3]) / $given[1], 9));
    }

    if ($given = $read('/(?:between|zwischen|entre el) (\d+) (?:and|und|y el) (\d+)(?:\. The long hand is on|, der lange auf der|; la larga, en el) (\d+)\. (?:What time is it|Wie spät ist es|¿Qué hora es)\?$/u')) {
        return (int) $given[1] === $given[0] + 1 ? $time($given[0] * 60 + $given[2] * 5) : null;
    }

    if ($given = $read('/^(?:It is|Es ist|Son las) (\d+:\d\d)(?: Uhr)?\. .*(?: in| dentro de) (\d+) (?:minutes|Minuten|minutos)\?$/u')) {
        return $time(lessonSetMinutes($given[0]) + $given[1]);
    }

    if ($given = $read('/('.implode('|', array_keys(LESSON_SET_SPOKEN)).')\. (?:How do we write that|Wie schreiben wir das|¿Cómo lo escribimos)\?$/u')) {
        return $time(lessonSetMinutes(LESSON_SET_SPOKEN[$given[0]]));
    }

    if ($given = $read('/^(?:Hay |In )?(\d+) \S+ (?:hold|liegen je|con) (\d+) .+\?$/u') ?? $read('/^По (\d+) взяли (\d+) раза?\. Сколько получилось\?$/u')) {
        return $number($given[0] * $given[1]);
    }

    if ($given = $read('/^Увеличь (\d+) (на|в) (\d+)(?: раза?)?\. Сколько получится\?$/u')) {
        return $number($given[1] === 'на' ? $given[0] + $given[2] : $given[0] * $given[2]);
    }

    if ($given = $read('/^(?:Which fraction is the|¿Qué fracción es la) (largest|smallest|mayor|menor): (.+)\?$/u')) {
        $numbers = array_map(lessonSetNumber(...), preg_split('/, | or | o /', $given[1]));

        return count(array_unique($numbers, SORT_NUMERIC)) === 4 ? $number(in_array($given[0], ['largest', 'mayor'], true) ? max($numbers) : min($numbers)) : null;
    }

    if ($given = $read('/^(\d+) [:÷] (\d+) = \?$/u')) {
        return function (string $option) use ($given): bool {
            [$made, $rest] = array_pad(preg_split('/\D+/', trim($option, ')')), 2, '0');

            return $made * $given[1] + $rest === (int) $given[0] && $rest < $given[1];
        };
    }

    if (preg_match('/^[\d\s+−·:×÷()?=]+$/u', $prompt) === 1) {
        $prompt = strtr($prompt, ['×' => '·', '÷' => ':']);

        return fn (string $option): bool => MathsCalculation::holds(str_replace('?', $option, $prompt));
    }

    return null;
}

function lessonSets(): array
{
    return array_map(
        fn (string $file): array => json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR),
        glob(dirname(__DIR__, 2).'/database/official-sets/*/lesson-*.json') ?: [],
    );
}

it('keeps the lesson sets equal to what their builder writes', function (): void {
    exec(PHP_BINARY.' '.escapeshellarg(dirname(__DIR__, 2).'/scripts/build-lesson-sets.php').' --check 2>&1', $output, $status);

    expect($status)->toBe(0, implode("\n", $output))
        ->and(array_combine(array_column(lessonSets(), 'source'), array_map(fn (array $set): int => count($set['questions']), lessonSets())))->toEqualCanonicalizing([
            'lesson-uz-g1-add-cross-ten' => 20,
            'lesson-uz-g2-multiply-first' => 20,
            'lesson-uz-g4-order-of-operations' => 30,
            ...array_fill_keys(LESSON_SETS_WAVE_TWO, 20),
            ...array_fill_keys(LESSON_SETS_IN_LANGUAGES, 20),
        ]);
});

it('writes the set of a lesson in the language, the grade and the signs of the lesson', function (): void {
    $foreign = ['uz' => '/[×÷]|\p{Cyrillic}/u', 'en' => '/·|\d : \d|qold|\p{Cyrillic}/u', 'ru' => '/[×÷]|qold|[a-z]/iu', 'de' => '/[×÷]|qold|\p{Cyrillic}/u', 'es' => '/·|\d : \d|qold|\p{Cyrillic}/u'];
    $rest = ['en' => '/^\d+ R \d+$/', 'ru' => '/^\d+ \(ост\. \d+\)$/u', 'de' => '/^\d+ Rest \d+$/', 'es' => '/^\d+ \(residuo \d+\)$/'];

    foreach (lessonSets() as $set) {
        expect($set['source'])->toStartWith("lesson-{$set['language']}-g{$set['grades'][0]}-");

        foreach ($set['questions'] as $question) {
            foreach ([$question['prompt'], ...$question['options']] as $text) {
                expect($text)->not->toMatch($foreign[$set['language']], $set['source']);
            }

            if (str_ends_with($set['source'], '-remainder')) {
                expect($question['options'])->each->toMatch($rest[$set['language']]);
            }
        }
    }
});

it('counts groups in the order of the language', function (): void {
    foreach (['en' => '/^\? × 4$/u', 'ru' => '/^4 · \?$/u', 'de' => '/^\? · 4$/u', 'es' => '/^\? × 4$/u'] as $language => $written) {
        $set = collect(lessonSets())->firstWhere('source', "lesson-{$language}-g2-equal-groups");
        $question = collect($set['questions'])->first(fn (array $question): bool => str_starts_with($question['prompt'], '4 + 4 + 4 + 4 = '));

        expect(explode(' = ', $question['prompt'])[1])->toMatch($written);
    }
});

it('asks only for fractions that the grade knows', function (): void {
    foreach (['en' => [2, 3, 4, 6, 8], 'es' => [2, 3, 4, 5, 6, 8, 10]] as $language => $known) {
        $set = collect(lessonSets())->firstWhere('source', "lesson-{$language}-g3-fractions-compare");
        preg_match_all('/\/(\d+)/', implode(' ', array_merge(...array_column($set['questions'], 'options'))), $found);

        expect(array_diff(array_map(intval(...), $found[1]), $known))->toBe([]);
    }
});

it('has exactly one right option in every question', function (): void {
    foreach (lessonSets() as $set) {
        foreach ($set['questions'] as $question) {
            $answers = lessonSetAnswers($question['prompt']);
            expect($answers)->not->toBeNull($set['source'].': '.$question['prompt']);
            $true = array_keys(array_filter($question['options'], $answers));

            expect($true)->toBe([$question['correct_option']], $set['source'].': '.$question['prompt'])
                ->and(array_unique($question['options']))->toHaveCount(4);
        }
    }
});

it('asks nothing twice and spreads the right places', function (): void {
    foreach (lessonSets() as $set) {
        $places = array_count_values(array_column($set['questions'], 'correct_option'));

        expect(array_unique(array_column($set['questions'], 'prompt')))->toHaveCount(count($set['questions']))
            ->and($places)->toHaveCount(4)
            ->and(max($places) - min($places))->toBeLessThanOrEqual(1);
    }
});

it('offers the answer of the wrong order in the order of operations set', function (): void {
    $set = collect(lessonSets())->firstWhere('source', 'lesson-uz-g4-order-of-operations');
    $offered = 0;

    foreach ($set['questions'] as $question) {
        if (preg_match('/^(\d+) ([+−]) (\d+) ([·:]) (\d+) = \?$/u', $question['prompt'], $part) !== 1) {
            continue;
        }

        [$value, $divisor] = MathsCalculation::value(MathsCalculation::tree("({$part[1]} {$part[2]} {$part[3]}) {$part[4]} {$part[5]}"));

        if ($divisor === 1) {
            $offered++;
            expect($question['options'])->toContain((string) $value);
        }
    }

    expect($offered)->toBeGreaterThanOrEqual(8);
});

it('offers the usual mistake in the sets of the second wave', function (): void {
    $slips = [
        'lesson-uz-g1-equality' => fn (array $n): string => (string) ($n[0] + $n[1]),
        'lesson-uz-g2-subtract-open-ten' => fn (array $n): string => (string) ((intdiv($n[0], 10) - intdiv($n[1], 10)) * 10 + $n[1] % 10 - $n[0] % 10),
        'lesson-uz-g3-share-of-number' => fn (array $n): string => (string) ($n[0] - $n[2]),
        'lesson-uz-g3-area-perimeter' => fn (array $n, string $prompt): string => (string) (str_contains($prompt, 'Yuzi') ? 2 * ($n[0] + $n[1]) : $n[0] * $n[1]),
    ];

    foreach ($slips as $source => $slip) {
        foreach (collect(lessonSets())->firstWhere('source', $source)['questions'] as $question) {
            preg_match_all('/\d+/', $question['prompt'], $numbers);
            expect($question['options'])->toContain($slip(array_map(intval(...), $numbers[0]), $question['prompt']));
        }
    }
});
