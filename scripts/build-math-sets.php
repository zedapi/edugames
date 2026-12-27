<?php

declare(strict_types=1);

use Random\Engine\Mt19937;
use Random\Randomizer;

const MATH_SET_SEED = 20261227;

const MATH_SET_ATTEMPTS = 20000;

const MATH_SET_FILE_ATTEMPTS = 100;

const MATH_SET_NBSP = "\u{00A0}";

const MATH_SET_PLUS = '+';

const MATH_SET_MINUS = '−';

const MATH_SET_TIMES = '·';

const MATH_SET_DIVIDE = ':';

const MATH_SET_TOPICS = [
    'math-uz-g1-within-10',
    'math-uz-g1-cross-ten',
    'math-uz-g2-times-2-5',
    'math-uz-g2-times-6-9',
    'math-uz-g3-remainder',
    'math-uz-g3-long-division',
];

const MATH_SET_RANKED = [
    'math-uz-g1-mixed' => 36,
    'math-uz-g4-mixed' => 28,
];

const MATH_SET_TEXTS = [
    'math-uz-g1-within-10' => [
        "1-sinf matematika: 10 ichida qo'shish va ayirish, 30 ta savol",
        "10 ichida qo'shish va ayirishga oid 30 ta misol. 1-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'math-uz-g1-cross-ten' => [
        "1-sinf matematika: o'nlikdan o'tish (+ va −), 30 ta savol",
        "20 ichida o'nlikdan o'tib qo'shish va ayirish: 9 + 4, 15 − 7 kabi 30 ta misol. 1-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'math-uz-g2-times-2-5' => [
        '2-sinf matematika: 2 dan 5 gacha karra jadvali, 30 ta savol',
        "2, 3, 4 va 5 ga ko'paytirish hamda bo'lishga oid 30 ta misol. 2-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'math-uz-g2-times-6-9' => [
        '2-sinf matematika: 6 dan 9 gacha karra jadvali, 30 ta savol',
        "6, 7, 8 va 9 ga ko'paytirish hamda bo'lishga oid 30 ta misol. 2-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'math-uz-g3-remainder' => [
        "3-sinf matematika: qoldiqli bo'lish, 30 ta savol",
        "100 ichida qoldiqli bo'lish: bo'linma va qoldiqni topishga oid 30 ta misol. 3-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'math-uz-g3-long-division' => [
        "3-sinf matematika: burchakli bo'lish, 30 ta savol",
        "Ikki va uch xonali sonni bir xonali songa bo'lishga oid 30 ta misol. 3-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'math-uz-g1-mixed' => [
        '1-sinf matematika: aralash mashq, 40 ta savol',
        "100 ichida qo'shish va ayirish, taqqoslash, noma'lum sonni topish: 40 ta savol. 1-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'math-uz-g2-mixed' => [
        '2-sinf matematika: aralash mashq, 40 ta savol',
        "Qo'shish, ayirish, karra jadvali, amallar tartibi va tenglama: 40 ta savol. 2-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'math-uz-g3-mixed' => [
        '3-sinf matematika: aralash mashq, 40 ta savol',
        "Ko'p xonali sonlar, ko'paytirish, bo'lish, perimetr, yuza va tezlik: 40 ta savol. 3-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'math-uz-g4-mixed' => [
        '4-sinf matematika: aralash mashq, 40 ta savol',
        "Bo'linish alomatlari, ko'paytirish, bo'lish, yaxlitlash, kasrlar va o'nli kasr: 40 ta savol. 4-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
    'math-uz-g5-mixed' => [
        '5-sinf matematika: aralash mashq, 40 ta savol',
        "Qavsli ifodalar, yuza, nisbat, o'nli kasr, foiz va o'rtacha qiymat: 40 ta savol. 5-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
    ],
];

const MATH_SET_RESERVED = [
    '8+5', '5+8', '13−6', '64−38', '6·7', '7·6', '6·8', '8·6', '5·7', '7·5',
    '42:7', '17:5', '17:4', '23:4', '29:6', '38:7', '19:3', '45:8', '26:4', '31:5', '50:9', '40:6', '84:3', '612:6', '1224:6',
    '3·5+7·2', '5·3+7·2', '3·5+2·7', '5·3+2·7', '7·2+3·5', '7·2+5·3', '2·7+3·5', '2·7+5·3',
    '3·5+7', '5·3+7', '7+3·5', '7+5·3',
    '24:6·2', '63−x=26', '2/8+3/8', '3/8+2/8', '2/4+5/4', '5/4+2/4', '80ning25foizi',
];

const MATH_SET_RESERVED_SIDES = [[6, 4]];

const MATH_SET_RESERVED_PRODUCTS = [[6, 7], [6, 8], [5, 7]];

function failMathSetBuild(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

function mathSetNumber(int $value): string
{
    return number_format($value, 0, ',', MATH_SET_NBSP);
}

function mathSetGcd(int $left, int $right): int
{
    return $right === 0 ? $left : mathSetGcd($right, $left % $right);
}

function mathSetRatioKey(int $numerator, int $denominator): string
{
    $divisor = max(1, mathSetGcd(abs($numerator), abs($denominator)));

    return intdiv($numerator, $divisor).'/'.intdiv($denominator, $divisor);
}

function mathSetWhole(int $value): ?array
{
    return $value < 0 ? null : ['text' => mathSetNumber($value), 'value' => mathSetRatioKey($value, 1)];
}

function mathSetFraction(int $numerator, int $denominator): ?array
{
    return $numerator < 1 || $denominator < 1
        ? null
        : ['text' => $numerator.'/'.$denominator, 'value' => mathSetRatioKey($numerator, $denominator)];
}

function mathSetDecimal(int $digits, int $places): array
{
    if ($places <= 0) {
        return mathSetWhole($digits * 10 ** -$places);
    }

    $scale = 10 ** $places;
    $tail = rtrim(str_pad((string) ($digits % $scale), $places, '0', STR_PAD_LEFT), '0');

    return [
        'text' => mathSetNumber(intdiv($digits, $scale)).($tail === '' ? '' : ','.$tail),
        'value' => mathSetRatioKey($digits, $scale),
    ];
}

function mathSetRemainder(int $quotient, int $remainder): ?array
{
    return $quotient < 0 || $remainder < 0
        ? null
        : ['text' => $quotient.' (qold. '.$remainder.')', 'value' => $quotient.'|'.$remainder];
}

function mathSetParts(int $left, int $right): ?array
{
    return $left < 1 || $right < 1
        ? null
        : ['text' => $left.' : '.$right, 'value' => mathSetRatioKey($left, $right)];
}

function mathSetCompare(array $left, array $right): int
{
    if (str_contains($left['value'], '|')) {
        return array_map('intval', explode('|', $left['value'])) <=> array_map('intval', explode('|', $right['value']));
    }

    [$a, $b] = array_map('intval', explode('/', $left['value']));
    [$c, $d] = array_map('intval', explode('/', $right['value']));

    return $a * $d <=> $c * $b;
}

function mathSetIsNeighbour(array $candidate, array $correct, int $step): bool
{
    if (str_contains($correct['value'], '|')) {
        return (int) $candidate['value'] === (int) $correct['value'] + $step;
    }

    [$a, $b] = array_map('intval', explode('/', $candidate['value']));
    [$c, $d] = array_map('intval', explode('/', $correct['value']));

    return $a * $d === ($c + $step * $d) * $b;
}

function mathSetPick(array $correct, array $candidates, array $required, int $rank, bool $both, bool $lowerFirst): ?array
{
    $seen = [$correct['value'] => true];
    $sides = [-1 => [], 1 => []];

    foreach ($candidates as $candidate) {
        if ($candidate === null || isset($seen[$candidate['value']])) {
            continue;
        }

        $seen[$candidate['value']] = true;
        $sides[mathSetCompare($candidate, $correct)][] = $candidate;
    }

    $wanted = [-1 => $rank, 1 => 3 - $rank];
    $picked = [];
    $taken = [-1 => false, 1 => false];

    foreach ($lowerFirst || str_contains($correct['value'], '|') ? [-1, 1] : [1, -1] as $side) {
        $count = 0;

        foreach ($sides[$side] as $candidate) {
            if ($count === $wanted[$side]) {
                break;
            }

            $step = match (true) {
                mathSetIsNeighbour($candidate, $correct, -1) => -1,
                mathSetIsNeighbour($candidate, $correct, 1) => 1,
                default => 0,
            };

            if (! $both && $step !== 0 && $taken[-$step]) {
                continue;
            }

            if ($step !== 0) {
                $taken[$step] = true;
            }

            $picked[] = $candidate;
            $count++;
        }

        if ($count < $wanted[$side]) {
            return null;
        }
    }

    $values = array_column($picked, 'value');

    foreach ($required as $candidate) {
        if (! in_array($candidate['value'], $values, true)) {
            return null;
        }
    }

    return $picked;
}

function mathSetQuestion(string $prompt, ?array $correct, array $candidates, bool $exempt = false, array $required = []): ?array
{
    return $correct === null ? null : ['prompt' => $prompt, 'correct' => $correct, 'candidates' => $candidates, 'exempt' => $exempt, 'required' => $required];
}

function mathSetPlain(string $prompt): string
{
    return str_replace([' ', MATH_SET_NBSP], '', mb_strtolower($prompt));
}

function mathSetKey(string $prompt): string
{
    $plain = mathSetPlain($prompt);

    if (preg_match('/^([\d\/,]+)([+·])([\d\/,]+)=\?$/u', $plain, $parts) === 1) {
        $operands = [$parts[1], $parts[3]];
        sort($operands, SORT_STRING);

        return $operands[0].$parts[2].$operands[1].'=?';
    }

    return $plain;
}

function mathSetIsReserved(string $prompt): bool
{
    $plain = mathSetPlain($prompt);

    foreach (MATH_SET_RESERVED as $calculation) {
        $edge = preg_match('/[·:]/u', $calculation) === 1 ? '\d,\/' : '\d,\/·:';

        if (preg_match('~(?<!['.$edge.'])'.preg_quote($calculation, '~').'(?!['.$edge.'])~u', $plain) === 1) {
            return true;
        }
    }

    return false;
}

function mathSetHasPair(array $pairs, int $left, int $right): bool
{
    return in_array([$left, $right], $pairs, true) || in_array([$right, $left], $pairs, true);
}

function mathSetBinary(int $left, string $operator, int $right): string
{
    return mathSetNumber($left).' '.$operator.' '.mathSetNumber($right).' = ?';
}

function mathSetUpTo(array $candidates, int $highest): array
{
    return array_map(
        fn (?array $candidate): ?array => $candidate !== null && (int) $candidate['value'] <= $highest ? $candidate : null,
        $candidates,
    );
}

function mathSetWholes(array $values): array
{
    return array_map(mathSetWhole(...), $values);
}

function mathSetAround(int $value, array $steps): array
{
    $values = [];

    foreach ($steps as $step) {
        $values = [...$values, $value - $step, $value + $step];
    }

    return mathSetWholes($values);
}

function mathSetWithinTenQuestion(string $prompt, int $value, int $otherOperation): ?array
{
    return mathSetQuestion($prompt, mathSetWhole($value), mathSetUpTo(mathSetWholes([
        $value - 1,
        $value + 1,
        $otherOperation,
        $value - 2,
        $value + 2,
        $value - 3,
        $value + 3,
    ]), 10));
}

function mathSetSum(int $left, string $operator, int $right, ?int $highest = null): ?array
{
    $plus = $operator === MATH_SET_PLUS;
    $value = $plus ? $left + $right : $left - $right;
    $other = $plus ? $left - $right : $left + $right;
    $hundreds = max($left, $right) >= 100;
    $candidates = [];

    if (! $plus && $left % 10 < $right % 10) {
        $smallerFromLarger = 0;

        for ($place = 1; $place <= $left; $place *= 10) {
            $smallerFromLarger += abs(intdiv($left, $place) % 10 - intdiv($right, $place) % 10) * $place;
        }

        $candidates = mathSetWholes([$smallerFromLarger, $value + 10]);
    }

    $candidates = [
        ...$candidates,
        ...mathSetAround($value, $hundreds ? [1, 10, 100] : [1, 10]),
        abs($other - $value) <= 20 ? mathSetWhole($other) : null,
        ...mathSetAround($value, $hundreds ? [2, 3, 20, 200] : [2, 3, 20]),
    ];

    return mathSetQuestion(mathSetBinary($left, $operator, $right), mathSetWhole($value), $highest === null ? $candidates : mathSetUpTo($candidates, $highest));
}

function mathSetProduct(int $left, int $right): ?array
{
    $value = $left * $right;

    return mathSetQuestion(mathSetBinary($left, MATH_SET_TIMES, $right), mathSetWhole($value), mathSetWholes([
        $value - $left,
        $value + $left,
        $value - $right,
        $value + $right,
        $left + $right,
        $value - 2 * $left,
        $value + 2 * $left,
        $value - 2 * $right,
        $value + 2 * $right,
    ]));
}

function mathSetQuotient(int $divisor, int $quotient): ?array
{
    return mathSetQuestion(mathSetBinary($divisor * $quotient, MATH_SET_DIVIDE, $divisor), mathSetWhole($quotient), mathSetAround($quotient, [1, 2, 3]));
}

function mathSetDivisionWithRemainder(Randomizer $random): ?array
{
    $divisor = $random->getInt(3, 9);
    $quotient = $random->getInt(2, 9);
    $remainder = $random->getInt(1, $divisor - 1);
    $near = fn (array $offset): ?array => $remainder + $offset[1] >= 0 && $remainder + $offset[1] < $divisor
        ? mathSetRemainder($quotient + $offset[0], $remainder + $offset[1])
        : null;

    return mathSetQuestion(
        mathSetBinary($divisor * $quotient + $remainder, MATH_SET_DIVIDE, $divisor),
        mathSetRemainder($quotient, $remainder),
        [
            mathSetRemainder($quotient - 1, $remainder + $divisor),
            ...array_map($near, [[0, -1], [-1, 0], [0, -2], [-1, -1], [-1, 1], [-2, 0], [1, 0], [0, 1], [1, 1], [1, -1], [0, 2], [0, 3]]),
        ],
    );
}

function mathSetHasInnerZero(int $value): bool
{
    return str_contains(substr((string) $value, 1, -1), '0');
}

function mathSetLongDivision(Randomizer $random, int $digits, bool $innerZero): ?array
{
    $divisor = $random->getInt(2, 9);
    $lowest = max(11, intdiv(10 ** ($digits - 1) + $divisor - 1, $divisor));
    $highest = intdiv(10 ** $digits - 1, $divisor);
    $quotient = $random->getInt($lowest, $highest);

    if (mathSetHasInnerZero($quotient) !== $innerZero) {
        return null;
    }

    $text = (string) $quotient;
    $slip = $innerZero
        ? substr_replace($text, '', strpos($text, '0', 1), 1)
        : substr_replace($text, '0', $random->getInt(1, strlen($text) - 1), 0);

    return mathSetQuestion(mathSetBinary($divisor * $quotient, MATH_SET_DIVIDE, $divisor), mathSetWhole($quotient), [
        mathSetWhole((int) $slip),
        ...mathSetAround($quotient, [1, 10, 2, 3, 20, 100]),
    ]);
}

function mathSetWithin10(Randomizer $random, string $operator): ?array
{
    if ($operator === MATH_SET_PLUS) {
        $left = $random->getInt(1, 9);
        $right = $random->getInt(1, 9);

        return $left + $right <= 10
            ? mathSetWithinTenQuestion(mathSetBinary($left, $operator, $right), $left + $right, $left - $right)
            : null;
    }

    $left = $random->getInt(2, 10);
    $right = $random->getInt(1, $left - 1);

    return mathSetWithinTenQuestion(mathSetBinary($left, $operator, $right), $left - $right, $left + $right);
}

function mathSetCrossTen(Randomizer $random, string $operator): ?array
{
    if ($operator === MATH_SET_PLUS) {
        $left = $random->getInt(2, 9);
        $right = $random->getInt(2, 9);

        return $left + $right >= 11 ? mathSetSum($left, $operator, $right, 20) : null;
    }

    $left = $random->getInt(11, 18);
    $right = $random->getInt(2, 9);

    return $left % 10 < $right ? mathSetSum($left, $operator, $right, 20) : null;
}

function mathSetTwoDigit(Randomizer $random, string $operator, bool $crossing): ?array
{
    $left = $random->getInt(10, 99);
    $right = $random->getInt(10, 99);

    if ($operator === MATH_SET_PLUS) {
        $fits = $left + $right <= 100 && ($left % 10 + $right % 10 >= 10) === $crossing;
    } else {
        $fits = $left > $right && ($left % 10 < $right % 10) === $crossing;
    }

    return $fits ? mathSetSum($left, $operator, $right) : null;
}

function mathSetThreeDigit(Randomizer $random, string $operator): ?array
{
    $left = $random->getInt(100, 999);
    $right = $random->getInt(100, 999);
    $fits = $operator === MATH_SET_PLUS ? $left + $right <= 999 : $left - $right >= 10;

    return $fits ? mathSetSum($left, $operator, $right) : null;
}

function mathSetManyDigit(Randomizer $random, string $operator): ?array
{
    $size = fn (): int => $random->getInt(0, 1) === 0 ? $random->getInt(1000, 9999) : $random->getInt(10000, 99999);
    $left = $size();
    $right = $size();
    $fits = $operator === MATH_SET_PLUS ? $left + $right <= 99999 : $left - $right >= 100;

    return $fits ? mathSetSum($left, $operator, $right) : null;
}

function mathSetPickOne(Randomizer $random, array $values): mixed
{
    return $values[$random->getInt(0, count($values) - 1)];
}

function mathSetExtreme(Randomizer $random, bool $largest): ?array
{
    [$first, $second] = array_slice($random->shuffleArray(range(1, 9)), 0, 2);
    $numbers = $random->shuffleArray([10 * $first + $second, 10 * $second + $first, 11 * $first, 11 * $second]);
    $answer = $largest ? max($numbers) : min($numbers);

    return mathSetQuestion(
        implode(', ', $numbers).': eng '.($largest ? 'katta' : 'kichik').' son qaysi?',
        mathSetWhole($answer),
        mathSetWholes(array_values(array_diff($numbers, [$answer]))),
        true,
    );
}

function mathSetUnknown(Randomizer $random, string $form, string $name, int $lowest, int $highest): ?array
{
    $first = $random->getInt($lowest, $highest);
    $second = $random->getInt($lowest, $highest);

    if ($first <= $second) {
        return null;
    }

    [$prompt, $value, $wrong] = match ($form) {
        'addend' => [$name.' + '.$second.' = '.$first, $first - $second, $first + $second],
        'minuend' => [$name.' − '.$second.' = '.($first - $second), $first, $first - 2 * $second],
        'subtrahend' => [$first.' − '.$name.' = '.$second, $first - $second, $first + $second],
    };

    $prompt .= '. '.$name.' = ?';

    return $name === '□'
        ? mathSetWithinTenQuestion($prompt, $value, $wrong)
        : mathSetQuestion($prompt, mathSetWhole($value), [mathSetWhole($wrong), ...mathSetAround($value, [1, 10, 2, 3, 20])]);
}

function mathSetTwoOperations(Randomizer $random, string $first, string $second): ?array
{
    $a = $random->getInt(2, 60);
    $c = $random->getInt(2, 9);
    $factor = $random->getInt(2, 9);
    $b = $second === MATH_SET_TIMES ? $factor : $factor * $c;
    $step = $second === MATH_SET_TIMES ? $b * $c : $factor;
    $value = $first === MATH_SET_PLUS ? $a + $step : $a - $step;
    $grouped = $first === MATH_SET_PLUS ? $a + $b : $a - $b;

    if ($value < 0 || $value > 100 || $grouped < 0 || ($second === MATH_SET_DIVIDE && $grouped % $c !== 0)) {
        return null;
    }

    $leftToRight = $second === MATH_SET_TIMES ? $grouped * $c : intdiv($grouped, $c);

    return mathSetQuestion(
        $a.' '.$first.' '.$b.' '.$second.' '.$c.' = ?',
        mathSetWhole($value),
        [mathSetWhole($leftToRight), ...mathSetAround($value, [$c, 10, 1, 2, 2 * $c])],
    );
}

function mathSetTimesOneDigit(Randomizer $random, int $digits): ?array
{
    return mathSetProduct($random->getInt(10 ** ($digits - 1) + 1, 10 ** $digits - 1), $random->getInt(2, 9));
}

function mathSetTimesTwoDigit(Randomizer $random): ?array
{
    $left = $random->getInt(12, 60);
    $right = $random->getInt(11, 25);

    if ($left % 10 === 0 || $right % 10 === 0) {
        return null;
    }

    $question = mathSetProduct($left, $right);
    array_unshift($question['candidates'], mathSetWhole($left * intdiv($right, 10) + $left * ($right % 10)));

    return $question;
}

function mathSetDivisionByTwoDigit(Randomizer $random): ?array
{
    $divisor = $random->getInt(11, 25);
    $quotient = $random->getInt(11, 40);

    if ($divisor % 10 === 0 || $quotient % 10 === 0) {
        return null;
    }

    return mathSetQuestion(mathSetBinary($divisor * $quotient, MATH_SET_DIVIDE, $divisor), mathSetWhole($quotient), mathSetAround($quotient, [1, 2, 10, 3, 20]));
}

function mathSetRectangle(Randomizer $random, bool $area): ?array
{
    $a = $random->getInt(3, 15);
    $b = $random->getInt(2, $a - 1);

    if (mathSetHasPair(MATH_SET_RESERVED_SIDES, $a, $b) || ($area && mathSetHasPair(MATH_SET_RESERVED_PRODUCTS, $a, $b))) {
        return null;
    }

    $start = "Tomonlari {$a} cm va {$b} cm bo'lgan to'g'ri to'rtburchakning ";
    $perimeter = 2 * ($a + $b);

    if ($area) {
        return mathSetQuestion($start.'yuzi necha kvadrat santimetr?', mathSetWhole($a * $b), mathSetWholes([
            $perimeter,
            $a + $b,
            ($a - 1) * $b,
            ($a + 1) * $b,
            $a * ($b - 1),
            $a * ($b + 1),
            ($a - 2) * $b,
            ($a + 2) * $b,
            $a * ($b - 2),
            $a * ($b + 2),
        ]));
    }

    return mathSetQuestion($start.'perimetri necha santimetr?', mathSetWhole($perimeter), [
        ...mathSetWholes([$a * $b, $a + $b]),
        ...mathSetAround($perimeter, [2, 4, 1, 10]),
    ]);
}

function mathSetMotion(Randomizer $random, string $vehicle, int $slowest, int $fastest): ?array
{
    $speed = $random->getInt($slowest, $fastest);
    $hours = $random->getInt(2, 5);
    $distance = $speed * $hours;

    return mathSetQuestion(
        "{$vehicle} soatiga {$speed} km tezlik bilan {$hours} soat yurdi. U necha kilometr yo'l bosdi?",
        mathSetWhole($distance),
        [
            mathSetWhole($speed + $hours),
            ...mathSetAround($distance, [$speed]),
            $hours > 2 ? mathSetWhole($distance - 2 * $speed) : null,
            mathSetWhole($distance + 2 * $speed),
            ...mathSetAround($distance, [10, 1]),
        ],
    );
}

function mathSetDivisibilityTrap(int $divisor, int $number): bool
{
    $text = (string) $number;

    return match ($divisor) {
        2 => $number % 2 === 1 && ((int) $text[0]) % 2 === 0,
        3 => in_array($number % 10, [3, 6, 9], true),
        4 => $number % 2 === 0,
        5 => str_contains(substr($text, 0, -1), '5'),
        9 => $number % 3 === 0,
        10 => $number % 10 === 5 || $text[1] === '0',
    };
}

function mathSetDivisibility(Randomizer $random, int $divisor): ?array
{
    $answer = $random->getInt(intdiv(100 + $divisor - 1, $divisor), intdiv(999, $divisor)) * $divisor;
    $wrong = [];

    for ($attempt = 0; $attempt < MATH_SET_ATTEMPTS && count($wrong) < 3; $attempt++) {
        $number = $random->getInt(100, 999);

        if ($number % $divisor !== 0 && mathSetDivisibilityTrap($divisor, $number) && ! in_array($number, $wrong, true)) {
            $wrong[] = $number;
        }
    }

    $numbers = $random->shuffleArray([$answer, ...$wrong]);

    return mathSetQuestion(
        implode(', ', $numbers).': qaysi biri '.$divisor." ga qoldiqsiz bo'linadi?",
        mathSetWhole($answer),
        mathSetWholes($wrong),
        true,
    );
}

function mathSetRounding(Randomizer $random, int $unit): ?array
{
    $number = $random->getInt(1001, 9999);

    if ($number % $unit === 0) {
        return null;
    }

    $rounded = fn (int $place): int => intdiv($number + intdiv($place, 2), $place) * $place;
    $down = fn (int $place): int => intdiv($number, $place) * $place;
    $otherWay = fn (int $place): int => $rounded($place) === $down($place) ? $down($place) + $place : $down($place);
    $positive = fn (int $value): ?array => $value > 0 ? mathSetWhole($value) : null;
    $places = $random->shuffleArray(array_values(array_filter([intdiv($unit, 10), $unit * 10], fn (int $place): bool => $place >= 10)));
    $names = [10 => "o'nliklargacha", 100 => 'yuzliklargacha', 1000 => 'mingliklargacha'];

    return mathSetQuestion(mathSetNumber($number).' sonini '.$names[$unit].' yaxlitlang.', mathSetWhole($rounded($unit)), [
        $positive($otherWay($unit)),
        ...array_map(fn (int $place): ?array => $positive($rounded($place)), $places),
        $positive($down($unit)),
        ...array_map(fn (int $place): ?array => $positive($otherWay($place)), $places),
        ...array_map($positive, [$rounded($unit) - $unit, $rounded($unit) + $unit, $rounded($unit) - 2 * $unit, $rounded($unit) + 2 * $unit]),
    ]);
}

function mathSetFractionSum(Randomizer $random, string $operator): ?array
{
    $denominator = $random->getInt(5, 12);
    $left = $random->getInt(1, $denominator - 1);
    $right = $random->getInt(1, $denominator - 1);
    $result = $operator === MATH_SET_PLUS ? $left + $right : $left - $right;

    if ($result < 2 || $result >= $denominator || mathSetGcd($result, $denominator) !== 1) {
        return null;
    }

    return mathSetQuestion(
        "{$left}/{$denominator} {$operator} {$right}/{$denominator} = ?",
        mathSetFraction($result, $denominator),
        array_map(
            fn (array $parts): ?array => mathSetFraction(...$parts),
            [
                [$result, 2 * $denominator],
                [$result - 1, $denominator],
                [$result + 1, $denominator],
                [$result - 2, $denominator],
                [$result + 2, $denominator],
                [$result - 3, $denominator],
                [$result + 3, $denominator],
            ],
        ),
    );
}

function mathSetFractionCompare(Randomizer $random, bool $sameDenominator): ?array
{
    if ($sameDenominator) {
        $denominator = $random->getInt(5, 12);
        $pairs = array_map(
            fn (int $numerator): array => [$numerator, $denominator],
            array_slice($random->shuffleArray(range(1, $denominator - 1)), 0, 4),
        );
        $largest = max(array_column($pairs, 0));
        $answer = [$largest, $denominator];
    } else {
        $numerator = $random->getInt(1, 7);
        $pairs = array_map(
            fn (int $denominator): array => [$numerator, $denominator],
            array_slice($random->shuffleArray(range($numerator + 1, 12)), 0, 4),
        );
        $answer = [$numerator, min(array_column($pairs, 1))];
    }

    $texts = array_map(fn (array $pair): string => $pair[0].'/'.$pair[1], $pairs);

    return mathSetQuestion(
        implode(', ', $texts).': qaysi kasr eng katta?',
        mathSetFraction(...$answer),
        array_map(fn (array $pair): ?array => mathSetFraction(...$pair), array_values(array_filter($pairs, fn (array $pair): bool => $pair !== $answer))),
        true,
    );
}

function mathSetDecimalWriting(Randomizer $random, int $places): ?array
{
    $denominator = 10 ** $places;
    $numerator = $random->getInt(1, $denominator - 1);

    if ($numerator % 10 === 0) {
        return null;
    }

    $joined = [
        'text' => $numerator.','.$denominator,
        'value' => mathSetDecimal((int) ($numerator.$denominator), strlen((string) $denominator))['value'],
    ];
    $left = fn (int $by): array => mathSetDecimal($numerator, $places + $by);
    $right = mathSetDecimal($numerator, $places - 1);
    $forgotten = mathSetWhole($numerator);

    return mathSetQuestion(
        "{$numerator}/{$denominator} o'nli kasrda qanday yoziladi?",
        mathSetDecimal($numerator, $places),
        [
            $joined,
            $left(1),
            ...($places === 1 ? [$forgotten, $right] : [$right, $forgotten]),
            $left(2),
            mathSetDecimal($numerator, $places - 2),
            $left(3),
        ],
    );
}

function mathSetPercent(Randomizer $random, int $percent): ?array
{
    $base = $random->getInt(2, 90) * 10;

    if ($base * $percent % 100 !== 0) {
        return null;
    }

    $value = intdiv($base * $percent, 100);

    return mathSetQuestion(mathSetNumber($base).' ning '.$percent.' foizi necha?', mathSetWhole($value), [
        mathSetWhole($percent),
        $value % 10 === 0 ? mathSetWhole(intdiv($value, 10)) : null,
        mathSetWhole($value * 10),
        $value % 2 === 0 ? mathSetWhole(intdiv($value, 2)) : null,
        mathSetWhole($value * 2),
        ...mathSetAround($value, [10, 1, 2, 3]),
    ]);
}

function mathSetBrackets(Randomizer $random, int $form): ?array
{
    $a = $random->getInt(2, 20);
    $b = $random->getInt(2, 20);
    $c = $random->getInt(2, 9);
    $d = $random->getInt(2, 20);

    [$prompt, $value, $ignored, $whole] = match ($form) {
        0 => ["({$a} + {$b}) · {$c} − {$d} = ?", ($a + $b) * $c - $d, $a + $b * $c - $d, true],
        1 => ["({$a} − {$b}) · {$c} + {$d} = ?", ($a - $b) * $c + $d, $a - $b * $c + $d, $a > $b],
        2 => ["{$a} · ({$b} + {$c}) − {$d} = ?", $a * ($b + $c) - $d, $a * $b + $c - $d, true],
        3 => ["({$a} + {$b}) : {$c} + {$d} = ?", intdiv($a + $b, $c) + $d, $a + intdiv($b, $c) + $d, ($a + $b) % $c === 0 && $b % $c === 0],
    };

    if (! $whole || $value < 0) {
        return null;
    }

    return mathSetQuestion($prompt, mathSetWhole($value), [mathSetWhole($ignored), ...mathSetAround($value, [$d, 10, 1, 2])]);
}

function mathSetTriangle(Randomizer $random): ?array
{
    $base = $random->getInt(3, 20);
    $height = $random->getInt(2, 15);

    if ($base * $height % 2 !== 0 || mathSetHasPair(MATH_SET_RESERVED_PRODUCTS, $base, $height)) {
        return null;
    }

    $area = intdiv($base * $height, 2);
    $unhalved = mathSetWhole($base * $height);
    $halves = array_map(
        fn (int $factor): ?array => $factor % 2 === 0 ? mathSetWhole(intdiv($factor, 2)) : null,
        $random->shuffleArray([$base, $height]),
    );

    return mathSetQuestion(
        "Uchburchakning asosi {$base} cm, balandligi {$height} cm. Yuzi necha kvadrat santimetr?",
        mathSetWhole($area),
        [$unhalved, mathSetWhole($base + $height), ...$halves, ...mathSetAround($area, [1, 2, 10, 3])],
        required: [$unhalved],
    );
}

function mathSetReduceRatio(Randomizer $random): ?array
{
    $left = $random->getInt(1, 9);
    $right = $random->getInt(1, 9);
    $times = $random->getInt(2, 9);

    if ($left === $right || mathSetGcd($left, $right) !== 1) {
        return null;
    }

    return mathSetQuestion(
        ($left * $times).' : '.($right * $times).' nisbatni qisqartiring.',
        mathSetParts($left, $right),
        array_map(
            fn (array $parts): ?array => mathSetParts(...$parts),
            [
                [$right, $left],
                [$left - 1, $right],
                [$left + 1, $right],
                [$left, $right - 1],
                [$left, $right + 1],
                [$left - 2, $right],
                [$left + 2, $right],
                [$left, $right - 2],
                [$left, $right + 2],
                [$left - 3, $right],
                [$left + 3, $right],
                [$left, $right - 3],
                [$left, $right + 3],
            ],
        ),
    );
}

function mathSetShift(Randomizer $random, string $operator, int $zeros): ?array
{
    $places = $random->getInt(1, 2);
    $digits = $random->getInt(11, 999);

    if ($digits % 10 === 0) {
        return null;
    }

    $sign = $operator === MATH_SET_TIMES ? -1 : 1;
    $shifted = fn (int $by): array => mathSetDecimal($digits, $places + $sign * $by);

    return mathSetQuestion(
        mathSetDecimal($digits, $places)['text'].' '.$operator.' '.mathSetNumber(10 ** $zeros).' = ?',
        $shifted($zeros),
        array_map($shifted, array_values(array_unique([$zeros + 1, $zeros - 1, -$zeros, $zeros + 2, $zeros - 2, -$zeros - 1, $zeros + 3, -$zeros - 2]))),
    );
}

function mathSetMean(Randomizer $random, int $size): ?array
{
    $numbers = array_slice($random->shuffleArray(range(2, 30)), 0, $size);
    $sum = array_sum($numbers);

    if ($sum % $size !== 0) {
        return null;
    }

    $mean = intdiv($sum, $size);
    $sorted = $numbers;
    sort($sorted);
    $last = array_pop($numbers);

    return mathSetQuestion(
        implode(', ', $numbers).' va '.$last." sonlarining o'rtacha qiymati necha?",
        mathSetWhole($mean),
        [mathSetWhole($sum), $size === 3 ? mathSetWhole($sorted[1]) : null, ...mathSetAround($mean, [1, 2, 3, 10])],
    );
}

function mathSetDraw(int $count, string $kind, Closure $draw, array &$used, array &$slots): array
{
    $questions = [];

    for ($attempt = 0; count($questions) < $count; $attempt++) {
        if ($attempt === MATH_SET_ATTEMPTS) {
            throw new RuntimeException('No question of kind '.$kind);
        }

        $question = $draw(count($questions));

        if ($question === null || mathSetIsReserved($question['prompt'])) {
            continue;
        }

        $key = mathSetKey($question['prompt']);

        if (isset($used[$key])) {
            continue;
        }

        $wrong = $question['exempt'] ? $question['candidates'] : null;
        $servable = $question['required'] === [] ? array_slice($slots, 0, 1) : $slots;

        for ($slot = 0; $wrong === null && $slot < count($servable); $slot++) {
            $wrong = mathSetPick($question['correct'], $question['candidates'], $question['required'], ...$servable[$slot]);
        }

        if ($wrong === null || count($wrong) !== 3) {
            continue;
        }

        if (! $question['exempt']) {
            array_splice($slots, $slot - 1, 1);
        }

        $used[$key] = true;
        $questions[] = [
            'prompt' => $question['prompt'],
            'correct' => $question['correct']['text'],
            'wrong' => array_column($wrong, 'text'),
            'kind' => $kind,
        ];
    }

    return $questions;
}

function mathSetSlots(Randomizer $random, int $count, int $rotation): array
{
    $ranks = [];

    for ($index = 0; $index < $count; $index++) {
        $ranks[] = ($rotation + $index) % 4;
    }

    $ranks = $random->shuffleArray($ranks);
    $inner = array_keys(array_filter($ranks, fn (int $rank): bool => $rank === 1 || $rank === 2));
    $both = array_flip(array_slice($random->shuffleArray($inner), 0, intdiv($count, 5)));

    return array_map(
        fn (int $rank, int $index): array => [$rank, isset($both[$index]), $random->getInt(0, 1) === 0],
        $ranks,
        array_keys($ranks),
    );
}

function mathSetRun(array $values): int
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

function mathSetShuffle(Randomizer $random, array $values, Closure $of): array
{
    $single = count(array_unique(array_map($of, $values))) === 1;

    for ($attempt = 0; $attempt < MATH_SET_ATTEMPTS; $attempt++) {
        $shuffled = $random->shuffleArray($values);

        if ($single || mathSetRun(array_map($of, $shuffled)) <= 2) {
            return $shuffled;
        }
    }

    failMathSetBuild('No valid order.');
}

function mathSetArrange(Randomizer $random, array $questions, int $rotation): array
{
    $count = count($questions);
    $positions = [];

    foreach (range(0, 3) as $position) {
        $positions[$position] = intdiv($count, 4);
    }

    for ($extra = 0; $extra < $count % 4; $extra++) {
        $positions[($rotation + $extra) % 4]++;
    }

    $plan = [];

    foreach ($positions as $position => $times) {
        $plan = [...$plan, ...array_fill(0, $times, $position)];
    }

    $plan = mathSetShuffle($random, $plan, fn (int $position): int => $position);
    $questions = mathSetShuffle($random, $questions, fn (array $question): string => $question['kind']);

    return array_map(function (array $question, int $position) use ($random): array {
        $options = $random->shuffleArray($question['wrong']);
        array_splice($options, $position, 0, [$question['correct']]);

        return ['prompt' => $question['prompt'], 'options' => $options, 'correct_option' => $position];
    }, $questions, $plan);
}

function mathSetBoth(int $plus, int $minus, Closure $draw, array &$used, array &$slots, string $kind): array
{
    return [
        ...mathSetDraw($plus, $kind.'-plus', fn (): ?array => $draw(MATH_SET_PLUS), $used, $slots),
        ...mathSetDraw($minus, $kind.'-minus', fn (): ?array => $draw(MATH_SET_MINUS), $used, $slots),
    ];
}

function mathSetTableProducts(Randomizer $random, int $count, array $factors, array $others, array $excluded, array &$used, array &$slots): array
{
    return mathSetDraw($count, 'product', function () use ($random, $factors, $others, $excluded): ?array {
        $pair = [$random->getInt(...$factors), $random->getInt(...$others)];

        if (mathSetHasPair($excluded, ...$pair)) {
            return null;
        }

        return mathSetProduct(...$random->shuffleArray($pair));
    }, $used, $slots);
}

function mathSetTopicQuestions(string $source, Randomizer $random, array $used, array $excluded, array $slots): array
{
    if ($source === 'math-uz-g1-within-10') {
        return mathSetBoth(15, 15, fn (string $operator): ?array => mathSetWithin10($random, $operator), $used, $slots, 'within');
    }

    if ($source === 'math-uz-g1-cross-ten') {
        return mathSetBoth(15, 15, fn (string $operator): ?array => mathSetCrossTen($random, $operator), $used, $slots, 'cross');
    }

    if ($source === 'math-uz-g3-remainder') {
        return mathSetDraw(30, 'remainder', fn (): ?array => mathSetDivisionWithRemainder($random), $used, $slots);
    }

    if ($source === 'math-uz-g3-long-division') {
        return [
            ...mathSetDraw(10, 'digits-2', fn (): ?array => mathSetLongDivision($random, 2, false), $used, $slots),
            ...mathSetDraw(5, 'digits-3-zero', fn (): ?array => mathSetLongDivision($random, 3, true), $used, $slots),
            ...mathSetDraw(15, 'digits-3', fn (): ?array => mathSetLongDivision($random, 3, false), $used, $slots),
        ];
    }

    [$lowest, $highest] = $source === 'math-uz-g2-times-2-5' ? [2, 5] : [6, 9];

    $products = $source === 'math-uz-g2-times-2-5'
        ? [
            ...mathSetTableProducts($random, 10, [2, 5], [2, 5], $excluded, $used, $slots),
            ...mathSetTableProducts($random, 4, [2, 5], [6, 9], $excluded, $used, $slots),
        ]
        : mathSetTableProducts($random, 14, [6, 9], [2, 9], $excluded, $used, $slots);

    return [
        ...$products,
        ...mathSetDraw(16, 'quotient', fn (): ?array => mathSetQuotient($random->getInt($lowest, $highest), $random->getInt(2, 9)), $used, $slots),
    ];
}

function mathSetMixedQuestions(string $source, Randomizer $random, array $used, array $reservedProducts, array $slots): array
{
    if ($source === 'math-uz-g1-mixed') {
        $questions = [
            ...mathSetBoth(5, 5, fn (string $operator): ?array => mathSetWithin10($random, $operator), $used, $slots, 'within'),
            ...mathSetBoth(4, 8, fn (string $operator): ?array => mathSetCrossTen($random, $operator), $used, $slots, 'cross'),
            ...mathSetBoth(5, 5, fn (string $operator): ?array => mathSetTwoDigit($random, $operator, false), $used, $slots, 'tens'),
            ...mathSetDraw(4, 'extreme', fn (int $index): ?array => mathSetExtreme($random, $index % 2 === 0), $used, $slots),
        ];
        $forms = ['addend', 'addend', 'minuend', 'subtrahend'];

        return [
            ...$questions,
            ...mathSetDraw(4, 'unknown', fn (int $index): ?array => mathSetUnknown($random, $forms[$index], '□', 1, 10), $used, $slots),
        ];
    }

    if ($source === 'math-uz-g2-mixed') {
        $questions = [
            ...mathSetBoth(4, 4, fn (string $operator): ?array => mathSetTwoDigit($random, $operator, true), $used, $slots, 'tens'),
            ...mathSetBoth(3, 3, fn (string $operator): ?array => mathSetThreeDigit($random, $operator), $used, $slots, 'hundreds'),
            ...mathSetDraw(4, 'product', fn (int $index): array => $reservedProducts[$index], $used, $slots),
            ...mathSetDraw(8, 'quotient', fn (): ?array => mathSetQuotient($random->getInt(2, 9), $random->getInt(2, 9)), $used, $slots),
        ];

        foreach ([[MATH_SET_PLUS, MATH_SET_TIMES], [MATH_SET_MINUS, MATH_SET_TIMES], [MATH_SET_PLUS, MATH_SET_DIVIDE], [MATH_SET_MINUS, MATH_SET_DIVIDE]] as [$first, $second]) {
            $questions = [...$questions, ...mathSetDraw(2, 'order', fn (): ?array => mathSetTwoOperations($random, $first, $second), $used, $slots)];
        }

        foreach (['addend', 'minuend', 'subtrahend'] as $form) {
            $questions = [...$questions, ...mathSetDraw(2, 'equation', fn (): ?array => mathSetUnknown($random, $form, 'x', 11, 99), $used, $slots)];
        }

        return $questions;
    }

    if ($source === 'math-uz-g3-mixed') {
        $questions = [
            ...mathSetBoth(4, 4, fn (string $operator): ?array => mathSetManyDigit($random, $operator), $used, $slots, 'many'),
            ...mathSetDraw(4, 'times', fn (): ?array => mathSetTimesOneDigit($random, 2), $used, $slots),
            ...mathSetDraw(4, 'times', fn (): ?array => mathSetTimesOneDigit($random, 3), $used, $slots),
            ...mathSetDraw(8, 'remainder', fn (): ?array => mathSetDivisionWithRemainder($random), $used, $slots),
            ...mathSetDraw(3, 'division', fn (): ?array => mathSetLongDivision($random, 3, true), $used, $slots),
            ...mathSetDraw(5, 'division', fn (): ?array => mathSetLongDivision($random, 3, false), $used, $slots),
            ...mathSetDraw(2, 'rectangle', fn (): ?array => mathSetRectangle($random, false), $used, $slots),
            ...mathSetDraw(2, 'rectangle', fn (): ?array => mathSetRectangle($random, true), $used, $slots),
        ];

        foreach ([['Avtobus', 40, 70], ['Poyezd', 60, 90], ['Yengil mashina', 60, 90], ['Velosipedchi', 12, 20]] as [$vehicle, $slowest, $fastest]) {
            $questions = [...$questions, ...mathSetDraw(1, 'motion', fn (): ?array => mathSetMotion($random, $vehicle, $slowest, $fastest), $used, $slots)];
        }

        return $questions;
    }

    if ($source === 'math-uz-g4-mixed') {
        $divisors = [3, 4, 9, 5, 2, 10];
        $units = [10, 10, 10, 100, 100, 100, 1000, 1000];

        return [
            ...mathSetDraw(6, 'divisibility', fn (int $index): ?array => mathSetDivisibility($random, $divisors[$index]), $used, $slots),
            ...mathSetDraw(8, 'rounding', fn (int $index): ?array => mathSetRounding($random, $units[$index]), $used, $slots),
            ...mathSetBoth(4, 4, fn (string $operator): ?array => mathSetFractionSum($random, $operator), $used, $slots, 'fraction'),
            ...mathSetDraw(3, 'compare', fn (): ?array => mathSetFractionCompare($random, true), $used, $slots),
            ...mathSetDraw(3, 'compare', fn (): ?array => mathSetFractionCompare($random, false), $used, $slots),
            ...mathSetDraw(3, 'decimal', fn (): ?array => mathSetDecimalWriting($random, 1), $used, $slots),
            ...mathSetDraw(3, 'decimal', fn (): ?array => mathSetDecimalWriting($random, 2), $used, $slots),
            ...mathSetDraw(3, 'times', fn (): ?array => mathSetTimesTwoDigit($random), $used, $slots),
            ...mathSetDraw(3, 'division', fn (): ?array => mathSetDivisionByTwoDigit($random), $used, $slots),
        ];
    }

    $percents = [5, 15, 20, 30, 40, 75];
    $shifts = [[MATH_SET_TIMES, 1], [MATH_SET_TIMES, 2], [MATH_SET_TIMES, 3], [MATH_SET_TIMES, 2], [MATH_SET_DIVIDE, 1], [MATH_SET_DIVIDE, 2], [MATH_SET_DIVIDE, 3], [MATH_SET_DIVIDE, 1]];

    return [
        ...mathSetDraw(8, 'brackets', fn (int $index): ?array => mathSetBrackets($random, $index % 4), $used, $slots),
        ...mathSetDraw(6, 'triangle', fn (): ?array => mathSetTriangle($random), $used, $slots),
        ...mathSetDraw(6, 'ratio', fn (): ?array => mathSetReduceRatio($random), $used, $slots),
        ...mathSetDraw(8, 'shift', fn (int $index): ?array => mathSetShift($random, ...$shifts[$index]), $used, $slots),
        ...mathSetDraw(6, 'percent', fn (int $index): ?array => mathSetPercent($random, $percents[$index]), $used, $slots),
        ...mathSetDraw(6, 'mean', fn (int $index): ?array => mathSetMean($random, $index % 2 === 0 ? 3 : 4), $used, $slots),
    ];
}

function mathSetDocument(string $source, array $questions): array
{
    [$title, $description] = MATH_SET_TEXTS[$source];
    $grade = (int) substr($source, strlen('math-uz-g'), 1);

    return [
        'source' => $source,
        'game_key' => 'tug_of_war',
        'title' => $title,
        'description' => $description,
        'language' => 'uz',
        'subject_code' => 'matematika',
        'grades' => [$grade],
        'level' => $grade <= 2 ? 'easy' : 'medium',
        ...(str_ends_with($source, '-mixed') ? ['indexed' => false] : []),
        'questions' => $questions,
    ];
}

function mathSetJson(array $document): string
{
    $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    return preg_replace_callback(
        '/^ +/m',
        fn (array $indent): string => str_repeat(' ', intdiv(strlen($indent[0]), 2)),
        $json,
    )."\n";
}

function buildMathSets(): array
{
    $random = new Randomizer(new Mt19937(MATH_SET_SEED));
    $reservedPairs = [];
    $reservedProducts = [];

    while (count($reservedProducts) < 4) {
        $pair = [$random->getInt(2, 5), $random->getInt(6, 9)];

        if (mathSetHasPair($reservedPairs, ...$pair)) {
            continue;
        }

        $question = mathSetProduct(...$random->shuffleArray($pair));

        if ($question !== null && ! mathSetIsReserved($question['prompt'])) {
            $reservedPairs[] = $pair;
            $reservedProducts[] = $question;
        }
    }

    $documents = [];
    $topicKeys = [];

    foreach (array_keys(MATH_SET_TEXTS) as $index => $source) {
        $random = new Randomizer(new Mt19937(MATH_SET_SEED + $index + 1));
        $topic = in_array($source, MATH_SET_TOPICS, true);
        $questions = null;

        for ($attempt = 0; $questions === null; $attempt++) {
            if ($attempt === MATH_SET_FILE_ATTEMPTS) {
                failMathSetBuild('No set meets its targets: '.$source);
            }

            $slots = mathSetSlots($random, MATH_SET_RANKED[$source] ?? ($topic ? 30 : 40), $index % 4);

            try {
                $questions = $topic
                    ? mathSetTopicQuestions($source, $random, $topicKeys, $reservedPairs, $slots)
                    : mathSetMixedQuestions($source, $random, $topicKeys, $reservedProducts, $slots);
            } catch (RuntimeException) {
                $questions = null;
            }
        }

        if ($topic) {
            foreach ($questions as $question) {
                $topicKeys[mathSetKey($question['prompt'])] = true;
            }
        }

        $documents[$source] = mathSetDocument($source, mathSetArrange($random, $questions, $index % 4));
    }

    return $documents;
}

$root = dirname(__DIR__);
$directory = 'database/official-sets/uz/';
$check = in_array('--check', $argv, true);
$documents = buildMathSets();
$stale = [];

foreach ($documents as $source => $document) {
    $path = $directory.$source.'.json';
    $file = $root.'/'.$path;
    $json = mathSetJson($document);

    if (count($document['questions']) !== (in_array($source, MATH_SET_TOPICS, true) ? 30 : 40)) {
        failMathSetBuild('Wrong number of questions: '.$path);
    }

    if ($check) {
        if (! is_file($file)) {
            $stale[] = 'missing '.$path;
        } elseif (file_get_contents($file) !== $json) {
            $stale[] = 'differs '.$path;
        }

        continue;
    }

    if (file_put_contents($file, $json) === false) {
        failMathSetBuild('Cannot write: '.$path);
    }
}

if ($check) {
    foreach (glob($root.'/'.$directory.'math-uz-g[1-5]-*.json') as $file) {
        if (! isset($documents[basename($file, '.json')])) {
            $stale[] = 'extra '.$directory.basename($file);
        }
    }
}

if ($stale !== []) {
    failMathSetBuild('Out of date: '.implode(', ', $stale));
}

echo ($check ? 'Checked ' : 'Wrote ').count($documents).' maths sets.'.PHP_EOL;
