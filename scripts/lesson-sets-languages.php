<?php

declare(strict_types=1);

const LESSON_SET_LANGUAGES_SEED = 20270102;

const LESSON_SET_TITLES = [
    'en' => ['Grade %d math: %s, 20 questions', '%s 20 questions for grade %d. Two teams play on one screen.'],
    'ru' => ['Математика, %d класс: %s, 20 вопросов', '%s 20 вопросов для %d класса. Две команды играют на одном экране.'],
    'de' => ['Mathe Klasse %d: %s, 20 Fragen', '%s 20 Fragen für Klasse %d. Zwei Teams spielen an einem Bildschirm.'],
    'es' => ['Matemáticas %d.º grado: %s, 20 preguntas', '%s 20 preguntas para %d.º grado. Dos equipos juegan en una pantalla.'],
];

function lessonSetsInLanguages(): array
{
    $sets = [
        'lesson-en-g1-add-cross-ten' => ['adding past 10', 'Sums like 9 + 2 and 6 + 7 that go past 10.', lessonSetFirstGrade(...)],
        'lesson-en-g2-equal-groups' => ['equal groups', 'Turn repeated addition into multiplication and count equal groups.', fn (): array => lessonSetGroups('en')],
        'lesson-en-g2-clock' => ['telling time', 'Read the hands of a clock and find the time a few minutes later.', fn (): array => lessonSetHours('en')],
        'lesson-en-g2-subtract-open-ten' => ['subtracting with regrouping', 'Subtract two-digit numbers by opening a ten.', lessonSetOpenTen(...)],
        'lesson-en-g4-remainder' => ['division with remainders', 'Find the quotient and the remainder.', lessonSetRemainders(...)],
        'lesson-en-g3-fractions-compare' => ['comparing fractions', 'Find the largest or the smallest of four fractions.', fn (): array => lessonSetFractionsOf('en')],
        'lesson-ru-g1-add-cross-ten' => ['сложение с переходом через десяток', 'Примеры вида 9 + 2 и 6 + 7 с переходом через десяток.', lessonSetFirstGrade(...)],
        'lesson-ru-g2-equal-groups' => ['что такое умножение', 'Заменяем сумму одинаковых слагаемых умножением и считаем равные группы.', fn (): array => lessonSetGroups('ru')],
        'lesson-ru-g2-times-as-many' => ['на сколько больше и во сколько раз больше', 'Различаем «увеличить на 2» и «увеличить в 2 раза».', lessonSetTimesInRussian(...)],
        'lesson-ru-g2-subtract-open-ten' => ['вычитание с переходом через десяток', 'Вычитаем двузначные числа с переходом через десяток.', lessonSetOpenTen(...)],
        'lesson-ru-g3-remainder' => ['деление с остатком', 'Находим частное и остаток.', lessonSetRemainders(...)],
        'lesson-ru-g3-order-of-operations' => ['порядок действий', 'Считаем выражения со скобками и без скобок в пределах 100.', lessonSetOrder(...)],
        'lesson-de-g1-add-cross-ten' => ['Plus über den Zehner', 'Plusaufgaben wie 9 + 2 und 6 + 7, die über den Zehner gehen.', lessonSetFirstGrade(...)],
        'lesson-de-g2-equal-groups' => ['was „mal“ bedeutet', 'Gleiche Zahlen zusammenzählen, als Malaufgabe schreiben und gleich große Gruppen zählen.', fn (): array => lessonSetGroups('de')],
        'lesson-de-g2-clock' => ['die Uhr', 'Zeiger lesen, halbe Stunden und Viertelstunden verstehen, Uhrzeiten berechnen.', fn (): array => lessonSetHours('de')],
        'lesson-de-g2-subtract-open-ten' => ['Minus über den Zehner', 'Zweistellige Zahlen mit Zehnerübergang abziehen.', lessonSetOpenTen(...)],
        'lesson-de-g3-remainder' => ['Teilen mit Rest', 'Das Ergebnis und den Rest finden.', lessonSetRemainders(...)],
        'lesson-de-g4-order-of-operations' => ['Punkt vor Strich', 'Aufgaben mit und ohne Klammern bis 100 in der richtigen Reihenfolge rechnen.', lessonSetOrder(...)],
        'lesson-es-g1-add-cross-ten' => ['sumas que pasan de 10', 'Sumas como 9 + 2 y 6 + 7, que pasan de 10.', lessonSetFirstGrade(...)],
        'lesson-es-g2-equal-groups' => ['qué es multiplicar', 'Escribir sumas de números iguales como multiplicación y contar grupos iguales.', fn (): array => lessonSetGroups('es')],
        'lesson-es-g2-clock' => ['la hora y los minutos', 'Leer las agujas del reloj y calcular qué hora será después.', fn (): array => lessonSetHours('es')],
        'lesson-es-g2-subtract-open-ten' => ['restar desagrupando', 'Restar números de dos cifras desagrupando una decena.', lessonSetOpenTen(...)],
        'lesson-es-g4-remainder' => ['división con residuo', 'Hallar el cociente y el residuo.', lessonSetRemainders(...)],
        'lesson-es-g3-fractions-compare' => ['comparar fracciones', 'Encontrar la fracción mayor o la menor entre cuatro fracciones.', fn (): array => lessonSetFractionsOf('es')],
    ];

    return array_combine(array_keys($sets), array_map(function (string $source, array $set): array {
        [, $language, $grade] = explode('-', $source);
        [$title, $description] = LESSON_SET_TITLES[$language];
        $grade = (int) substr($grade, 1);

        return [
            'grade' => $grade,
            'count' => 20,
            'language' => $language,
            'title' => sprintf($title, $grade, $set[0]),
            'description' => sprintf($description, $set[1], $grade),
            'questions' => $set[2],
        ];
    }, array_keys($sets), $sets));
}

function lessonSetGroups(string $language): array
{
    $sums = [[2, 3], [3, 3], [2, 5], [4, 4], [5, 5], [10, 3], [4, 2]];
    $products = [[2, 9], [5, 6], [4, 7], [5, 8], [2, 10], [4, 9], [2, 6]];
    $groups = [[4, 8], [5, 7], [4, 10], [5, 9], [5, 10], [6, 5]];
    $ask = [
        'en' => '%d bags hold %d apples each. How many apples are there?',
        'ru' => 'По %2$d взяли %1$d %3$s. Сколько получилось?',
        'de' => 'In %d Körben liegen je %d Äpfel. Wie viele Äpfel sind es?',
        'es' => 'Hay %d bolsas con %d manzanas cada una. ¿Cuántas manzanas hay?',
    ][$language];
    $near = fn (int $times, int $size): array => [$times + $size, $times * $size + $size, $times * $size - $size, $times * $size + 1, $times * $size - 1];

    return [
        ...array_map(fn (array $pair): array => [
            implode(' + ', array_fill(0, $pair[1], $pair[0])).' = '.($language === 'ru' ? "{$pair[0]} · ?" : "? · {$pair[0]}"),
            $pair[1],
            [$pair[0], $pair[1] + 1, $pair[1] - 1, $pair[0] * $pair[1], $pair[1] + 2],
        ], $sums),
        ...array_map(fn (array $pair): array => [
            implode(' · ', $language === 'ru' ? array_reverse($pair) : $pair).' = ?',
            $pair[0] * $pair[1],
            $near(...$pair),
        ], $products),
        ...array_map(fn (array $pair): array => [
            sprintf($ask, ...[...$pair, $pair[0] < 5 ? 'раза' : 'раз']),
            $pair[0] * $pair[1],
            $near(...$pair),
        ], $groups),
    ];
}

function lessonSetTimesInRussian(): array
{
    $times = [[7, 2], [2, 5], [5, 3], [6, 4], [9, 2], [3, 5], [4, 4], [2, 7], [10, 3], [8, 3]];
    $plus = [[7, 2], [2, 5], [5, 3], [6, 4], [9, 2], [3, 5], [4, 4], [12, 2], [10, 3], [8, 3]];

    return [
        ...array_map(fn (array $pair): array => [
            "Увеличь {$pair[0]} в {$pair[1]} ".($pair[1] < 5 ? 'раза' : 'раз').'. Сколько получится?',
            $pair[0] * $pair[1],
            [$pair[0] + $pair[1], $pair[0] * $pair[1] + 1, $pair[0] * ($pair[1] - 1), $pair[0] * ($pair[1] + 1)],
        ], $times),
        ...array_map(fn (array $pair): array => [
            "Увеличь {$pair[0]} на {$pair[1]}. Сколько получится?",
            $pair[0] + $pair[1],
            [$pair[0] * $pair[1], $pair[0] + $pair[1] + 1, $pair[0] + $pair[1] - 1, $pair[0] + $pair[1] + 2],
        ], $plus),
    ];
}

function lessonSetHours(string $language): array
{
    $words = [
        'en' => [
            'hands' => 'The short hand is between %d and %d. The long hand is on %d. What time is it?',
            'later' => 'It is %s. What time will it be in %d minutes?',
            'spoken' => 'It is %s. How do we write that?',
            'names' => ['half past 7', 'half past 1', 'quarter past 5', 'quarter past 8', 'quarter to 5', 'quarter to 7'],
            'time' => '%s',
        ],
        'de' => [
            'hands' => 'Der kurze Zeiger ist zwischen %d und %d, der lange auf der %d. Wie spät ist es?',
            'later' => 'Es ist %s. Wie spät ist es in %d Minuten?',
            'spoken' => 'Es ist %s. Wie schreiben wir das?',
            'names' => ['halb acht', 'halb zwei', 'Viertel nach fünf', 'Viertel nach acht', 'Viertel vor fünf', 'Viertel vor sieben'],
            'time' => '%s Uhr',
        ],
        'es' => [
            'hands' => 'La aguja corta está entre el %d y el %d; la larga, en el %d. ¿Qué hora es?',
            'later' => 'Son las %s. ¿Qué hora será dentro de %d minutos?',
            'spoken' => '%s. ¿Cómo lo escribimos?',
            'names' => ['Son las siete y media', 'Es la una y media', 'Son las cinco y cuarto', 'Son las ocho y cuarto', 'Faltan 15 minutos para las cinco', 'Faltan 15 minutos para las siete'],
            'time' => '%s',
        ],
    ][$language];
    $time = fn (int $minutes): string => sprintf($words['time'], lessonSetTime(($minutes + 660) % 720 + 60));
    $spoken = [450, 90, 315, 495, 285, 405];

    return [
        ...array_map(function (array $pair) use ($words, $time): array {
            [$hour, $long] = $pair;
            $right = $hour * 60 + $long * 5;

            return [
                sprintf($words['hands'], $hour, $hour + 1, $long),
                $time($right),
                [$time($right + 60), $time($long * 60 + $hour * 5), $time($hour * 60 + $long), $time($right + ($long === 11 ? -5 : 5))],
            ];
        }, [[4, 2], [7, 5], [2, 8], [9, 4], [5, 10], [1, 7], [11, 1], [8, 11]]),
        ...array_map(fn (int $right, string $name): array => [
            sprintf($words['spoken'], $name),
            $time($right),
            [$time($right + 60), $time($right - 60), $time($right + 15), $time($right - 15)],
        ], $spoken, $words['names']),
        ...array_map(function (array $given) use ($words, $time): array {
            [$hour, $minute, $after] = $given;
            $right = $hour * 60 + $minute + $after;

            return [
                sprintf($words['later'], $time($hour * 60 + $minute), $after),
                $time($right),
                [$time($right + ($minute + $after < 60 ? 60 : -60)), $time($right + 5), $time($right - 5), $time($right + 10)],
            ];
        }, [[8, 20, 15], [7, 10, 30], [5, 40, 20], [9, 50, 15], [10, 35, 25], [3, 55, 10]]),
    ];
}

function lessonSetRemainders(): array
{
    $pairs = [
        [26, 5], [51, 6], [13, 4], [37, 7], [37, 6], [22, 9], [34, 7], [30, 8], [29, 4], [11, 2],
        [14, 3], [43, 5], [58, 8], [65, 9], [27, 4], [47, 6], [22, 3], [73, 8], [60, 7], [33, 5],
    ];

    return array_map(function (array $pair): array {
        [$total, $size] = $pair;
        [$made, $left] = [intdiv($total, $size), $total % $size];
        $write = fn (int $groups, int $over): string => "{$groups} (qold. {$over})";

        return [
            "{$total} : {$size} = ?",
            $write($made, $left),
            [$write($made - 1, $left + $size), $write($made, $left + 1 < $size ? $left + 1 : $left - 1), $write($made + 1, $left), $write($made - 1, $left)],
        ];
    }, $pairs);
}

function lessonSetFractionsOf(string $language): array
{
    [$question, $largest, $smallest, $or] = [
        'en' => ['Which fraction is the %s: %s, %s, %s %s %s?', 'largest', 'smallest', 'or'],
        'es' => ['¿Qué fracción es la %s: %s, %s, %s %s %s?', 'mayor', 'menor', 'o'],
    ][$language];
    $sets = [
        'en' => [[
            ['1/3', '1/4', '1/6', '1/8'], ['1/2', '1/3', '1/6', '1/8'], ['1/2', '1/4', '1/6', '1/8'], ['2/3', '2/4', '2/6', '2/8'],
            ['5/6', '1/6', '2/6', '4/6'], ['4/6', '1/6', '2/6', '3/6'], ['7/8', '1/8', '3/8', '5/8'], ['6/8', '2/8', '4/8', '5/8'],
            ['5/8', '1/8', '2/8', '4/8'], ['4/8', '1/8', '2/8', '3/8'],
        ], [
            ['1/8', '1/2', '1/3', '1/4'], ['1/6', '1/2', '1/3', '1/4'], ['1/8', '1/3', '1/4', '1/6'], ['2/8', '2/3', '2/4', '2/6'],
            ['2/6', '3/6', '4/6', '5/6'], ['1/6', '3/6', '4/6', '5/6'], ['3/8', '5/8', '6/8', '7/8'], ['2/8', '4/8', '5/8', '7/8'],
            ['1/8', '3/8', '6/8', '7/8'], ['4/8', '5/8', '6/8', '7/8'],
        ]],
        'es' => [[
            ['1/3', '1/10', '1/5', '1/6'], ['1/2', '1/8', '1/5', '1/3'], ['2/3', '2/10', '2/8', '2/5'], ['3/4', '3/10', '3/8', '3/5'],
            ['4/5', '4/10', '4/8', '4/6'], ['5/6', '1/6', '3/6', '2/6'], ['9/10', '3/10', '7/10', '1/10'], ['4/5', '1/5', '2/5', '3/5'],
            ['7/8', '1/8', '3/8', '4/8'], ['6/10', '2/10', '5/10', '4/10'],
        ], [
            ['1/10', '1/3', '1/4', '1/6'], ['1/8', '1/2', '1/4', '1/5'], ['2/10', '2/3', '2/6', '2/5'], ['3/10', '3/4', '3/5', '3/8'],
            ['4/10', '4/5', '4/6', '4/8'], ['1/6', '5/6', '4/6', '3/6'], ['2/8', '7/8', '5/8', '3/8'], ['3/10', '9/10', '7/10', '5/10'],
            ['2/10', '8/10', '6/10', '4/10'], ['1/5', '2/5', '4/5', '3/5'],
        ]],
    ][$language];
    $ask = fn (string $word): Closure => function (array $numbers, int $index) use ($question, $word, $or): array {
        $turned = [...array_slice($numbers, $index % 3 + 1), ...array_slice($numbers, 0, $index % 3 + 1)];
        $last = array_pop($turned);

        return [sprintf($question, $word, ...[...$turned, $or, $last]), $numbers[0], array_slice($numbers, 1)];
    };

    return [
        ...array_map($ask($largest), $sets[0], array_keys($sets[0])),
        ...array_map($ask($smallest), $sets[1], array_keys($sets[1])),
    ];
}

function lessonSetOrder(): array
{
    $pairs = [
        ['6 + 4 · 7', '(6 + 4) · 7'], ['20 − 2 · 8', '(20 − 2) · 8'], ['30 + 6 · 5', '(30 + 6) · 5'], ['52 − 4 · 9', '(52 − 4) · 9'],
        ['5 · 9 − 6', '5 · (9 − 6)'], ['27 + 9 : 3', '(27 + 9) : 3'], ['40 − 16 : 4', '(40 − 16) : 4'], ['64 : 8 + 24', '64 : (8 + 24)'],
        ['54 : 9 − 3', '54 : (9 − 3)'], ['(7 + 2) · 6', '7 + 2 · 6'], ['(9 − 2) · 4', '9 − 2 · 4'], ['5 · (4 + 3)', '5 · 4 + 3'],
        ['(28 + 14) : 7', '28 + 14 : 7'], ['(60 − 12) : 6', '60 − 12 : 6'], ['72 : (3 + 6)', '72 : 3 + 6'], ['50 − (20 + 7)', '50 − 20 + 7'],
        ['50 − 20 + 7', '50 − (20 + 7)'], ['18 : 3 · 2', '18 : (3 · 2)'], ['35 − 20 : 5', '(35 − 20) : 5'], ['8 · 7 + 14', '8 · (7 + 14)'],
    ];

    return array_map(function (array $pair): array {
        [$value, $wrong] = array_map(lessonSetWhole(...), $pair);

        return ["{$pair[0]} = ?", $value, [$wrong, $value + 10, $value - 10, $value + 1, $value - 1, $value + 2]];
    }, $pairs);
}
