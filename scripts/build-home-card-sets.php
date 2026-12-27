<?php

declare(strict_types=1);

use Random\Engine\Mt19937;
use Random\Randomizer;

const CARD_SET_SEED = 20261224;

const CARD_SET_QUESTIONS = 20;

const CARD_SET_ATTEMPTS = 20000;

const CARD_SET_OPERATORS = ['+', '−', '×', '÷'];

const CARD_SET_LIMITS = ['easy' => 100, 'medium' => 999];

const CARD_SET_GRADES = ['easy' => [1, 2, 3, 4], 'medium' => [5, 6, 7]];

const CARD_SET_LEVELS = [1 => 'easy', 2 => 'easy', 3 => 'easy', 4 => 'medium', 5 => 'medium'];

const CARD_BOARD_LEVELS = [1 => 'easy', 2 => 'medium', 3 => 'easy'];

const CARD_BOARD_COUNTS = ['uz' => 3, 'en' => 2, 'ru' => 2, 'de' => 2, 'es' => 2];

const CARD_BOARD_ROWS = [
    'easy' => [
        '+' => [
            ['size' => [11, 18], 'digits' => [1, 1]],
            ['size' => [21, 60], 'digits' => [2, 1], 'carry' => true],
            ['size' => [35, 79], 'digits' => [2, 2], 'carry' => false],
            ['size' => [61, 100], 'digits' => [2, 2], 'carry' => true],
        ],
        '−' => [
            ['size' => [11, 18], 'digits' => [2, 1], 'carry' => true],
            ['size' => [21, 60], 'digits' => [2, 1], 'carry' => true],
            ['size' => [35, 79], 'digits' => [2, 2], 'carry' => false],
            ['size' => [61, 100], 'digits' => [2, 2], 'carry' => true],
        ],
        '×' => [['size' => [6, 18]], ['size' => [20, 35]], ['size' => [36, 48]], ['size' => [49, 81]]],
        '÷' => [['size' => [6, 18]], ['size' => [20, 35]], ['size' => [36, 48]], ['size' => [49, 81]]],
        '?' => [['size' => [11, 20]], ['size' => [21, 40]], ['size' => [24, 48]], ['size' => [36, 81]]],
    ],
    'medium' => [
        '+' => [
            ['size' => [50, 99], 'digits' => [2, 2]],
            ['size' => [110, 180], 'digits' => [2, 2], 'carry' => true],
            ['size' => [200, 500], 'digits' => [3, 2], 'carry' => true],
            ['size' => [501, 999], 'digits' => [3, 3], 'carry' => true],
        ],
        '−' => [
            ['size' => [50, 99], 'digits' => [2, 2]],
            ['size' => [110, 199], 'digits' => [3, 2], 'carry' => true],
            ['size' => [200, 500], 'digits' => [3, 2], 'carry' => true],
            ['size' => [501, 999], 'digits' => [3, 3], 'carry' => true],
        ],
        '×' => [
            ['size' => [36, 99], 'digits' => [2, 1]],
            ['size' => [100, 250], 'digits' => [2, 1]],
            ['size' => [251, 600], 'digits' => [2, 1]],
            ['size' => [601, 999], 'digits' => [3, 1]],
        ],
        '÷' => [['size' => [36, 99]], ['size' => [100, 250]], ['size' => [251, 600]], ['size' => [601, 999]]],
        '?' => [['size' => [100, 199]], ['size' => [200, 400]], ['size' => [200, 600]], ['size' => [300, 999]]],
    ],
];

const CARD_SET_TEXTS = [
    'uz' => [
        'levels' => ['easy' => 'Oson', 'medium' => "O'rta"],
        'categories' => ["Qo'shish", 'Ayirish', "Ko'paytirish", "Bo'lish", "Noma'lum son"],
        'result_prompt' => '{expression} nechaga teng?',
        'odd_prompt' => 'Qaysi ifodaning qiymati qolgan uchtasinikidan farq qiladi?',
        'true_false' => [
            'title' => "Matematika: To'g'ri va noto'g'ri tengliklar {number} — {level}",
            'easy' => "Tenglik to'g'rimi? {number}-to'plam: 100 ichida qo'shish, ayirish, ko'paytirish va bo'lishga oid 20 ta misol, 1–4-sinflar uchun.",
            'medium' => "Tenglik to'g'rimi? {number}-to'plam: 1000 ichida qo'shish, ayirish, ko'paytirish va bo'lishga oid 20 ta misol, 5–7-sinflar uchun.",
        ],
        'odd_one_out' => [
            'title' => 'Matematika: Qiymati boshqacha ifoda {number} — {level}',
            'easy' => "{number}-to'plam, 20 ta savol: to'rtta ifodadan uchtasining qiymati bir xil, qiymati boshqacha bo'lgan ifodani toping. 100 ichidagi sonlar, 1–4-sinflar uchun.",
            'medium' => "{number}-to'plam, 20 ta savol: to'rtta ifodadan uchtasining qiymati bir xil, qiymati boshqacha bo'lgan ifodani toping. 1000 ichidagi sonlar, 5–7-sinflar uchun.",
        ],
        'jeopardy' => [
            'title' => "Matematika: To'rt amal va noma'lum son {number} — {level}",
            'easy' => "{number}-doska: 100 ichida qo'shish, ayirish, ko'paytirish, bo'lish va noma'lum sonni topish, 1–4-sinflar uchun.",
            'medium' => "{number}-doska: 1000 ichida qo'shish, ayirish, ko'paytirish, bo'lish va noma'lum sonni topish, 5–7-sinflar uchun.",
        ],
    ],
    'en' => [
        'levels' => ['easy' => 'Easy', 'medium' => 'Medium'],
        'categories' => ['Addition', 'Subtraction', 'Multiplication', 'Division', 'Missing Number'],
        'result_prompt' => 'What is {expression}?',
        'odd_prompt' => 'Which expression has a different value from the other three?',
        'true_false' => [
            'title' => 'Math: True and False Equations {number} — {level}',
            'easy' => 'Is the equation correct? Set {number}: 20 examples of addition, subtraction, multiplication and division with numbers up to 100 for grades 1–4.',
            'medium' => 'Is the equation correct? Set {number}: 20 examples of addition, subtraction, multiplication and division with numbers up to 1000 for grades 5–7.',
        ],
        'odd_one_out' => [
            'title' => 'Math: Expression with a Different Value {number} — {level}',
            'easy' => 'Set {number}, 20 questions: three of the four expressions have the same value. Find the one that is different. Numbers up to 100, for grades 1–4.',
            'medium' => 'Set {number}, 20 questions: three of the four expressions have the same value. Find the one that is different. Numbers up to 1000, for grades 5–7.',
        ],
        'jeopardy' => [
            'title' => 'Math: Four Operations and Missing Numbers {number} — {level}',
            'easy' => 'Board {number}: addition, subtraction, multiplication, division and missing numbers, with numbers up to 100 for grades 1–4.',
            'medium' => 'Board {number}: addition, subtraction, multiplication, division and missing numbers, with numbers up to 1000 for grades 5–7.',
        ],
    ],
    'ru' => [
        'levels' => ['easy' => 'Легко', 'medium' => 'Средне'],
        'categories' => ['Сложение', 'Вычитание', 'Умножение', 'Деление', 'Неизвестное число'],
        'result_prompt' => 'Сколько будет {expression}?',
        'odd_prompt' => 'Значение какого выражения отличается от трёх остальных?',
        'true_false' => [
            'title' => 'Математика: Верные и неверные равенства {number} — {level}',
            'easy' => 'Верно ли равенство? Набор {number}: 20 примеров на сложение, вычитание, умножение и деление в пределах 100 для 1–4 классов.',
            'medium' => 'Верно ли равенство? Набор {number}: 20 примеров на сложение, вычитание, умножение и деление в пределах 1000 для 5–7 классов.',
        ],
        'odd_one_out' => [
            'title' => 'Математика: Выражение с другим значением {number} — {level}',
            'easy' => 'Набор {number}, 20 вопросов: значения трёх выражений из четырёх равны, найдите выражение с другим значением. Числа в пределах 100, для 1–4 классов.',
            'medium' => 'Набор {number}, 20 вопросов: значения трёх выражений из четырёх равны, найдите выражение с другим значением. Числа в пределах 1000, для 5–7 классов.',
        ],
        'jeopardy' => [
            'title' => 'Математика: Четыре действия и неизвестное число {number} — {level}',
            'easy' => 'Доска {number}: сложение, вычитание, умножение, деление и поиск неизвестного числа в пределах 100 для 1–4 классов.',
            'medium' => 'Доска {number}: сложение, вычитание, умножение, деление и поиск неизвестного числа в пределах 1000 для 5–7 классов.',
        ],
    ],
    'de' => [
        'levels' => ['easy' => 'Leicht', 'medium' => 'Mittel'],
        'categories' => ['Addition', 'Subtraktion', 'Multiplikation', 'Division', 'Fehlende Zahl'],
        'result_prompt' => 'Wie viel ist {expression}?',
        'odd_prompt' => 'Welche Aufgabe hat ein anderes Ergebnis als die drei anderen?',
        'true_false' => [
            'title' => 'Mathe: Richtige und falsche Gleichungen {number} — {level}',
            'easy' => 'Stimmt die Gleichung? Set {number}: 20 Aufgaben zu Addition, Subtraktion, Multiplikation und Division mit Zahlen bis 100 für die Klassen 1–4.',
            'medium' => 'Stimmt die Gleichung? Set {number}: 20 Aufgaben zu Addition, Subtraktion, Multiplikation und Division mit Zahlen bis 1000 für die Klassen 5–7.',
        ],
        'odd_one_out' => [
            'title' => 'Mathe: Aufgabe mit anderem Ergebnis {number} — {level}',
            'easy' => 'Set {number} mit 20 Fragen: Drei von vier Aufgaben haben das gleiche Ergebnis. Finde die Aufgabe mit dem anderen Ergebnis. Zahlen bis 100, für die Klassen 1–4.',
            'medium' => 'Set {number} mit 20 Fragen: Drei von vier Aufgaben haben das gleiche Ergebnis. Finde die Aufgabe mit dem anderen Ergebnis. Zahlen bis 1000, für die Klassen 5–7.',
        ],
        'jeopardy' => [
            'title' => 'Mathe: Grundrechenarten und fehlende Zahl {number} — {level}',
            'easy' => 'Spielfeld {number}: Addition, Subtraktion, Multiplikation, Division und fehlende Zahlen im Zahlenraum bis 100 für die Klassen 1–4.',
            'medium' => 'Spielfeld {number}: Addition, Subtraktion, Multiplikation, Division und fehlende Zahlen im Zahlenraum bis 1000 für die Klassen 5–7.',
        ],
    ],
    'es' => [
        'levels' => ['easy' => 'Fácil', 'medium' => 'Medio'],
        'categories' => ['Suma', 'Resta', 'Multiplicación', 'División', 'Número desconocido'],
        'result_prompt' => '¿Cuánto es {expression}?',
        'odd_prompt' => '¿Qué operación da un resultado distinto al de las otras tres?',
        'true_false' => [
            'title' => 'Matemáticas: Igualdades verdaderas y falsas {number} — {level}',
            'easy' => '¿Es correcta la igualdad? Conjunto {number}: 20 sumas, restas, multiplicaciones y divisiones con números hasta el 100 para alumnos de 1.º a 4.º curso.',
            'medium' => '¿Es correcta la igualdad? Conjunto {number}: 20 sumas, restas, multiplicaciones y divisiones con números hasta el 1000 para alumnos de 5.º a 7.º curso.',
        ],
        'odd_one_out' => [
            'title' => 'Matemáticas: Operación con resultado distinto {number} — {level}',
            'easy' => 'Conjunto {number}, 20 preguntas: tres de las cuatro operaciones dan el mismo resultado. Encuentra la que da uno distinto. Números hasta el 100, para alumnos de 1.º a 4.º curso.',
            'medium' => 'Conjunto {number}, 20 preguntas: tres de las cuatro operaciones dan el mismo resultado. Encuentra la que da uno distinto. Números hasta el 1000, para alumnos de 5.º a 7.º curso.',
        ],
        'jeopardy' => [
            'title' => 'Matemáticas: Cuatro operaciones y número desconocido {number} — {level}',
            'easy' => 'Tablero {number}: suma, resta, multiplicación, división y número desconocido, con números hasta el 100 para alumnos de 1.º a 4.º curso.',
            'medium' => 'Tablero {number}: suma, resta, multiplicación, división y número desconocido, con números hasta el 1000 para alumnos de 5.º a 7.º curso.',
        ],
    ],
];

function failCardSetBuild(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

function expressionText(array $expression): string
{
    return $expression['left'].' '.$expression['operator'].' '.$expression['right'];
}

function expressionKey(array $expression): string
{
    $operands = [$expression['left'], $expression['right']];

    if (in_array($expression['operator'], ['+', '×'], true)) {
        sort($operands);
    }

    return $operands[0].$expression['operator'].$operands[1];
}

function expression(int $left, string $operator, int $right): array
{
    return [
        'left' => $left,
        'operator' => $operator,
        'right' => $right,
        'value' => match ($operator) {
            '+' => $left + $right,
            '−' => $left - $right,
            '×' => $left * $right,
            default => intdiv($left, $right),
        },
    ];
}

function expressionFits(array $expression, string $level): bool
{
    ['left' => $left, 'operator' => $operator, 'right' => $right, 'value' => $value] = $expression;
    $limit = CARD_SET_LIMITS[$level];

    if (max($left, $right, $value) > $limit || min($left, $right, $value) < 2) {
        return false;
    }

    if ($operator === '÷' && $left % $right !== 0) {
        return false;
    }

    if ($level === 'easy') {
        return match ($operator) {
            '+', '−' => true,
            '×' => $left <= 9 && $right <= 9,
            default => $value <= 9 && $right <= 9,
        };
    }

    return match ($operator) {
        '+' => $left >= 10 && $right >= 10,
        '−' => $left >= 10 && $right >= 10 && $value >= 10,
        '×' => $left >= 11 && $left % 10 !== 0 && $right <= 9,
        default => $value >= 11 && $value % 10 !== 0 && $right <= 9,
    };
}

function randomExpression(Randomizer $random, string $operator, string $level): array
{
    $limit = CARD_SET_LIMITS[$level];

    for ($attempt = 0; $attempt < CARD_SET_ATTEMPTS; $attempt++) {
        if ($level === 'easy') {
            $span = $random->getInt(0, 1) === 0 ? 50 : $limit;
            $expression = match ($operator) {
                '+' => expression($random->getInt(2, $span), $operator, $random->getInt(2, $span)),
                '−' => expression($random->getInt(5, $span), $operator, $random->getInt(2, $span)),
                '×' => expression($random->getInt(2, 9), $operator, $random->getInt(2, 9)),
                default => dividedExpression($random->getInt(2, 9), $random->getInt(2, 9)),
            };
        } else {
            $span = $random->getInt(0, 1) === 0 ? 99 : $limit;
            $expression = match ($operator) {
                '+' => expression($random->getInt(10, $span), $operator, $random->getInt(10, $span)),
                '−' => expression($random->getInt(30, $span), $operator, $random->getInt(10, $span)),
                '×' => expression($random->getInt(11, 199), $operator, $random->getInt(2, 9)),
                default => dividedExpression($random->getInt(11, 199), $random->getInt(2, 9)),
            };
        }

        if (expressionFits($expression, $level)) {
            return $expression;
        }
    }

    failCardSetBuild('No expression for '.$operator.' at '.$level);
}

function dividedExpression(int $quotient, int $divisor): array
{
    return expression($quotient * $divisor, '÷', $divisor);
}

function expressionWithValue(Randomizer $random, string $operator, int $value, string $level): ?array
{
    $limit = CARD_SET_LIMITS[$level];
    $lowest = $level === 'easy' ? 2 : 10;
    $candidates = [];

    if ($operator === '+' || $operator === '−') {
        for ($operand = $lowest; $operand <= $limit; $operand++) {
            $candidates[] = $operator === '+'
                ? expression($value - $operand, $operator, $operand)
                : expression($value + $operand, $operator, $operand);
        }
    } else {
        for ($operand = 2; $operand <= 9; $operand++) {
            if ($operator === '÷') {
                $candidates[] = dividedExpression($value, $operand);
            } elseif ($value % $operand === 0) {
                $candidates[] = expression(intdiv($value, $operand), $operator, $operand);
            }
        }
    }

    $candidates = array_values(array_filter(
        $candidates,
        fn (array $candidate): bool => expressionFits($candidate, $level) && $candidate['value'] === $value,
    ));

    return $candidates === [] ? null : $candidates[$random->getInt(0, count($candidates) - 1)];
}

function longestRun(array $values): int
{
    $longest = 0;
    $run = 0;
    $previous = null;

    foreach ($values as $value) {
        $run = $value === $previous ? $run + 1 : 1;
        $longest = max($longest, $run);
        $previous = $value;
    }

    return $longest;
}

function followsCycle(array $values): bool
{
    foreach (range(1, 8) as $period) {
        $matches = 0;
        $pairs = count($values) - $period;

        for ($index = 0; $index < $pairs; $index++) {
            $matches += $values[$index] === $values[$index + $period] ? 1 : 0;
        }

        if ($matches * 2 > $pairs) {
            return true;
        }
    }

    return false;
}

function shuffledPlan(Randomizer $random, array $values, int $maxRun): array
{
    for ($attempt = 0; $attempt < CARD_SET_ATTEMPTS; $attempt++) {
        $plan = $random->shuffleArray($values);

        if (longestRun($plan) <= $maxRun && ! followsCycle($plan)) {
            return $plan;
        }
    }

    failCardSetBuild('No valid order of values.');
}

function repeatedValues(array $values, int $times): array
{
    return array_merge(...array_fill(0, $times, $values));
}

function wrongResult(Randomizer $random, array $expression, string $level): int
{
    ['left' => $left, 'operator' => $operator, 'right' => $right, 'value' => $value] = $expression;
    $slips = [[$value - 1, $value + 1]];

    if ($value > 20) {
        $slips[] = [$value - 10, $value + 10];
    }

    if ($operator === '×') {
        $neighbours = $right === 9 ? [$right - 1] : ($right === 2 ? [$right + 1] : [$right - 1, $right + 1]);
        $slips[] = array_map(fn (int $factor): int => $left * $factor, $neighbours);
    }

    $slips = array_values(array_filter(array_map(
        fn (array $group): array => array_values(array_filter(
            $group,
            fn (int $slip): bool => $slip >= 1 && $slip <= CARD_SET_LIMITS[$level] && $slip !== $value,
        )),
        $slips,
    )));
    $group = $slips[$random->getInt(0, count($slips) - 1)];

    return $group[$random->getInt(0, count($group) - 1)];
}

function trueFalsePlan(Randomizer $random): array
{
    for ($attempt = 0; $attempt < CARD_SET_ATTEMPTS; $attempt++) {
        $operators = shuffledPlan($random, repeatedValues(CARD_SET_OPERATORS, 5), 2);
        $answers = shuffledPlan($random, repeatedValues([true, false], 10), 3);
        $trueByOperator = array_fill_keys(CARD_SET_OPERATORS, 0);

        foreach ($operators as $index => $operator) {
            $trueByOperator[$operator] += $answers[$index] ? 1 : 0;
        }

        if (min($trueByOperator) >= 2 && max($trueByOperator) <= 3) {
            return [$operators, $answers];
        }
    }

    failCardSetBuild('No balanced true/false plan.');
}

function buildTrueFalseSets(): array
{
    $random = new Randomizer(new Mt19937(CARD_SET_SEED + 1));
    $seen = [];
    $sets = [];

    foreach (CARD_SET_LEVELS as $number => $level) {
        [$operators, $answers] = trueFalsePlan($random);

        foreach ($operators as $index => $operator) {
            for ($attempt = 0; ; $attempt++) {
                if ($attempt === CARD_SET_ATTEMPTS) {
                    failCardSetBuild('No new true/false statement for '.$operator);
                }

                $expression = randomExpression($random, $operator, $level);

                if (! isset($seen[expressionKey($expression)])) {
                    break;
                }
            }

            $seen[expressionKey($expression)] = true;
            $shown = $answers[$index] ? $expression['value'] : wrongResult($random, $expression, $level);
            $sets[$number][] = ['prompt' => expressionText($expression).' = '.$shown, 'correct' => $answers[$index]];
        }
    }

    return $sets;
}

function oddQuestion(Randomizer $random, string $oddOperator, string $level): ?array
{
    $anchor = randomExpression($random, $oddOperator, $level);
    $value = $anchor['value'];
    $distance = $level === 'easy' ? 3 : 10;
    $oddValue = $value + $random->getInt(1, $distance) * ($random->getInt(0, 1) === 0 ? -1 : 1);
    $odd = $oddValue < 2 ? null : expressionWithValue($random, $oddOperator, $oddValue, $level);

    if ($odd === null) {
        return null;
    }

    $others = $random->shuffleArray(array_values(array_diff(CARD_SET_OPERATORS, [$oddOperator])));
    $companions = match ($random->getInt(0, 3)) {
        0, 1 => [$others[0], $others[0]],
        2 => [$others[0], $oddOperator],
        default => [$others[0], $others[1]],
    };
    $equal = [$anchor];

    foreach ($companions as $operator) {
        $candidate = expressionWithValue($random, $operator, $value, $level);

        if ($candidate === null || in_array(expressionKey($candidate), array_map(expressionKey(...), $equal), true)) {
            return null;
        }

        $equal[] = $candidate;
    }

    return ['value' => $value, 'odd' => $odd, 'equal' => $random->shuffleArray($equal)];
}

function buildOddOneOutSets(): array
{
    $random = new Randomizer(new Mt19937(CARD_SET_SEED + 2));
    $seen = [];
    $sets = [];

    foreach (CARD_SET_LEVELS as $number => $level) {
        $positions = shuffledPlan($random, repeatedValues([0, 1, 2, 3], 5), 2);
        $operators = shuffledPlan($random, repeatedValues(CARD_SET_OPERATORS, 5), 2);
        $values = [];
        $used = [];

        foreach ($operators as $index => $operator) {
            for ($attempt = 0; ; $attempt++) {
                if ($attempt === CARD_SET_ATTEMPTS) {
                    failCardSetBuild('No new odd-one-out question for '.$operator);
                }

                $question = oddQuestion($random, $operator, $level);

                if ($question === null || isset($values[$question['value']])) {
                    continue;
                }

                $keys = array_map(expressionKey(...), [$question['odd'], ...$question['equal']]);
                $sorted = $keys;
                sort($sorted);
                $quadruple = implode('|', $sorted);

                if (! isset($seen[$quadruple]) && array_intersect($keys, $used) === []) {
                    break;
                }
            }

            $seen[$quadruple] = true;
            $values[$question['value']] = true;
            $used = [...$used, ...$keys];
            $options = array_map(expressionText(...), $question['equal']);
            array_splice($options, $positions[$index], 0, [expressionText($question['odd'])]);
            $sets[$number][] = ['options' => $options, 'correct_option' => $positions[$index]];
        }
    }

    return $sets;
}

function boardExpression(Randomizer $random, string $operator, string $level, array $rule): ?array
{
    $expression = randomExpression($random, $operator, $level);
    ['left' => $left, 'right' => $right, 'value' => $value] = $expression;
    $size = in_array($operator, ['+', '×'], true) ? $value : $left;
    $carry = $operator === '+' ? $left % 10 + $right % 10 >= 10 : $left % 10 < $right % 10;

    if ($size < $rule['size'][0] || $size > $rule['size'][1]) {
        return null;
    }

    if (isset($rule['digits']) && [strlen((string) $left), strlen((string) $right)] !== $rule['digits']) {
        return null;
    }

    return isset($rule['carry']) && $carry !== $rule['carry'] ? null : $expression;
}

function missingNumberQuestion(array $expression, bool $firstIsMissing): array
{
    return $firstIsMissing
        ? ['prompt' => '? '.$expression['operator'].' '.$expression['right'].' = '.$expression['value'], 'answer' => $expression['left']]
        : ['prompt' => $expression['left'].' '.$expression['operator'].' ? = '.$expression['value'], 'answer' => $expression['right']];
}

function boardQuestion(Randomizer $random, string $kind, int $row, int $number, array $seen, array $answers): ?array
{
    $level = CARD_BOARD_LEVELS[$number];
    $operator = $kind === '?' ? CARD_SET_OPERATORS[$row] : $kind;

    for ($attempt = 0; $attempt < CARD_SET_ATTEMPTS; $attempt++) {
        $expression = boardExpression($random, $operator, $level, CARD_BOARD_ROWS[$level][$kind][$row]);

        if ($expression === null || isset($seen[expressionKey($expression)])) {
            continue;
        }

        $question = $kind === '?'
            ? missingNumberQuestion($expression, $number !== 3)
            : ['expression' => expressionText($expression), 'answer' => $expression['value']];

        if (! isset($answers[$question['answer']])) {
            return ['key' => expressionKey($expression), 'question' => $question];
        }
    }

    return null;
}

function buildBoard(Randomizer $random, int $number, array $seen): ?array
{
    $answers = [];
    $questions = [];

    foreach (array_keys(CARD_BOARD_ROWS[CARD_BOARD_LEVELS[$number]]) as $category => $kind) {
        for ($row = 0; $row < 4; $row++) {
            $picked = boardQuestion($random, $kind, $row, $number, $seen, $answers);

            if ($picked === null) {
                return null;
            }

            $seen[$picked['key']] = true;
            $answers[$picked['question']['answer']] = true;
            $questions[] = ['category' => $category, 'points' => ($row + 1) * 100] + $picked['question'];
        }
    }

    return ['questions' => $questions, 'seen' => $seen];
}

function buildBoards(): array
{
    $random = new Randomizer(new Mt19937(CARD_SET_SEED + 3));
    $seen = [];
    $boards = [];

    foreach (array_keys(CARD_BOARD_LEVELS) as $number) {
        for ($attempt = 0; $attempt < 50 && ! isset($boards[$number]); $attempt++) {
            $board = buildBoard($random, $number, $seen);

            if ($board !== null) {
                $boards[$number] = $board['questions'];
                $seen = $board['seen'];
            }
        }

        if (! isset($boards[$number])) {
            failCardSetBuild('No valid board '.$number);
        }
    }

    return $boards;
}

function cardSetDocument(string $locale, string $game, string $slug, int $number, string $level): array
{
    $texts = CARD_SET_TEXTS[$locale];
    $replace = ['{number}' => (string) $number, '{level}' => $texts['levels'][$level]];

    return [
        'source' => sprintf('math-%s-%s-%02d', $locale, $slug, $number),
        'game_key' => $game,
        'title' => strtr($texts[$game]['title'], $replace),
        'description' => strtr($texts[$game][$level], $replace),
        'language' => $locale,
        'subject_code' => 'matematika',
        'grades' => CARD_SET_GRADES[$level],
        'level' => $level,
        ...($game === 'odd_one_out' ? ['ranked' => false] : []),
        ...($game === 'jeopardy' ? ['cover' => "covers/math-board-operations-{$number}.webp"] : []),
        'indexed' => false,
    ];
}

function cardSetJson(array $document): string
{
    $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    return preg_replace_callback(
        '/^ +/m',
        fn (array $indent): string => str_repeat(' ', intdiv(strlen($indent[0]), 2)),
        $json,
    )."\n";
}

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$trueFalseSets = buildTrueFalseSets();
$oddOneOutSets = buildOddOneOutSets();
$boards = buildBoards();
$documents = [];

foreach (CARD_SET_TEXTS as $locale => $texts) {
    foreach (CARD_SET_LEVELS as $number => $level) {
        $documents[] = cardSetDocument($locale, 'true_false', 'true-false', $number, $level)
            + ['questions' => $trueFalseSets[$number]];
        $documents[] = cardSetDocument($locale, 'odd_one_out', 'odd-one-out', $number, $level)
            + ['questions' => array_map(
                fn (array $question): array => ['prompt' => $texts['odd_prompt']] + $question,
                $oddOneOutSets[$number],
            )];
    }

    foreach (array_slice(CARD_BOARD_LEVELS, 0, CARD_BOARD_COUNTS[$locale], true) as $number => $level) {
        $documents[] = cardSetDocument($locale, 'jeopardy', 'arithmetic-board', $number, $level) + [
            'board_rows' => 4,
            'point_step' => 100,
            'categories' => $texts['categories'],
            'questions' => array_map(fn (array $question): array => [
                'category' => $texts['categories'][$question['category']],
                'points' => $question['points'],
                'prompt' => $question['prompt'] ?? strtr($texts['result_prompt'], ['{expression}' => $question['expression']]),
                'answer' => (string) $question['answer'],
            ], $boards[$number]),
        ];
    }
}

$stale = [];

foreach ($documents as $document) {
    $path = 'database/official-sets/'.$document['language'].'/'.$document['source'].'.json';
    $file = $root.'/'.$path;
    $json = cardSetJson($document);

    if (count($document['questions']) !== CARD_SET_QUESTIONS) {
        failCardSetBuild('Wrong number of questions: '.$path);
    }

    if ($check) {
        if (! is_file($file) || file_get_contents($file) !== $json) {
            $stale[] = $path;
        }

        continue;
    }

    if (file_put_contents($file, $json) === false) {
        failCardSetBuild('Cannot write: '.$path);
    }
}

if ($stale !== []) {
    failCardSetBuild('Out of date: '.implode(', ', $stale));
}

echo ($check ? 'Checked ' : 'Wrote ').count($documents).' home card sets.'.PHP_EOL;
