<?php

const MATH_SET_EXPECTED_TEXTS = [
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

const MATH_SET_TOPIC_SOURCES = [
    'math-uz-g1-within-10',
    'math-uz-g1-cross-ten',
    'math-uz-g2-times-2-5',
    'math-uz-g2-times-6-9',
    'math-uz-g3-remainder',
    'math-uz-g3-long-division',
];

function mathSetDocuments(): array
{
    $documents = [];

    foreach (array_keys(MATH_SET_EXPECTED_TEXTS) as $source) {
        $documents[$source] = json_decode((string) file_get_contents(base_path("database/official-sets/uz/{$source}.json")), true, 32, JSON_THROW_ON_ERROR);
    }

    return $documents;
}

function mathSetBare(string $text): string
{
    return str_replace("\u{00A0}", '', $text);
}

function mathSetReduce(int $numerator, int $denominator): array
{
    [$left, $right] = [abs($numerator), abs($denominator)];

    while ($right !== 0) {
        [$left, $right] = [$right, $left % $right];
    }

    $divisor = max(1, $left) * ($denominator < 0 ? -1 : 1);

    return [intdiv($numerator, $divisor), intdiv($denominator, $divisor)];
}

function mathSetOperand(string $token): array
{
    if (preg_match('/^(\d+),(\d+)$/', $token, $parts) === 1) {
        return mathSetReduce((int) ($parts[1].$parts[2]), 10 ** strlen($parts[2]));
    }

    if (preg_match('/^(\d+)\/(\d+)$/', $token, $parts) === 1) {
        return mathSetReduce((int) $parts[1], (int) $parts[2]);
    }

    return [(int) $token, 1];
}

function mathSetApply(array $left, string $operator, array $right): array
{
    return match ($operator) {
        '+' => mathSetReduce($left[0] * $right[1] + $right[0] * $left[1], $left[1] * $right[1]),
        '−' => mathSetReduce($left[0] * $right[1] - $right[0] * $left[1], $left[1] * $right[1]),
        '·' => mathSetReduce($left[0] * $right[0], $left[1] * $right[1]),
        ':' => mathSetReduce($left[0] * $right[1], $left[1] * $right[0]),
    };
}

function mathSetEvaluate(string $expression): ?array
{
    $plain = str_replace(' ', '', mathSetBare($expression));

    if (preg_match('/^(?:\d+(?:[,\/]\d+)?|[+−·:()])+$/u', $plain) !== 1) {
        return null;
    }

    preg_match_all('/\d+(?:[,\/]\d+)?|[+−·:()]/u', $plain, $matches);
    $values = [];
    $operators = [];
    $rank = ['(' => 0, '+' => 1, '−' => 1, '·' => 2, ':' => 2];
    $reduce = function () use (&$values, &$operators): void {
        $right = array_pop($values);
        $left = array_pop($values);
        $values[] = mathSetApply($left, array_pop($operators), $right);
    };

    foreach ($matches[0] as $token) {
        if ($token === '(') {
            $operators[] = $token;
        } elseif ($token === ')') {
            while (end($operators) !== '(') {
                $reduce();
            }

            array_pop($operators);
        } elseif (isset($rank[$token])) {
            while ($operators !== [] && $rank[end($operators)] >= $rank[$token]) {
                $reduce();
            }

            $operators[] = $token;
        } else {
            $values[] = mathSetOperand($token);
        }
    }

    while ($operators !== []) {
        $reduce();
    }

    return count($values) === 1 ? $values[0] : null;
}

function mathSetOptionValue(string $option): array
{
    $plain = mathSetBare($option);

    if (preg_match('/^(\d+) \(qold\. (\d+)\)$/', $plain, $parts) === 1) {
        return ['remainder', (int) $parts[1], (int) $parts[2]];
    }

    if (preg_match('/^(\d+) : (\d+)$/', $plain, $parts) === 1) {
        return ['number', ...mathSetReduce((int) $parts[1], (int) $parts[2])];
    }

    expect($plain)->toMatch('/^\d+(?:[,\/]\d+)?$/', 'Unreadable option: '.$option);

    return ['number', ...mathSetOperand($plain)];
}

function mathSetNumbers(string $list): array
{
    return array_map('intval', preg_split('/, | va /', $list));
}

function mathSetExpected(string $prompt, array $options): array
{
    $text = mathSetBare($prompt);
    $number = fn (int $numerator, int $denominator = 1): array => ['number', ...mathSetReduce($numerator, $denominator)];

    if (preg_match('/^(\d+) : (\d+) = \?$/', $text, $parts) === 1 && str_contains($options[0], 'qold.')) {
        return ['remainder', (int) $parts[1], (int) $parts[2]];
    }

    if (preg_match('/^(.+) = \?$/u', $text, $parts) === 1) {
        $value = mathSetEvaluate($parts[1]);

        if ($value !== null) {
            return ['number', ...$value];
        }
    }

    if (preg_match('/^(□|x) ([+−]) (\d+) = (\d+)\. \1 = \?$/u', $text, $parts) === 1) {
        return $number($parts[2] === '+' ? $parts[4] - $parts[3] : $parts[4] + $parts[3]);
    }

    if (preg_match('/^(\d+) − (□|x) = (\d+)\. \2 = \?$/u', $text, $parts) === 1) {
        return $number($parts[1] - $parts[3]);
    }

    if (preg_match('/^(\d+, \d+, \d+, \d+): eng (katta|kichik) son qaysi\?$/', $text, $parts) === 1) {
        $numbers = mathSetNumbers($parts[1]);
        expect(array_map('intval', $options))->toEqualCanonicalizing($numbers, $text);

        return $number($parts[2] === 'katta' ? max($numbers) : min($numbers));
    }

    if (preg_match('/^(\d+\/\d+(?:, \d+\/\d+){3}): qaysi kasr eng katta\?$/', $text, $parts) === 1) {
        $fractions = explode(', ', $parts[1]);
        expect($options)->toEqualCanonicalizing($fractions, $text);
        $best = [0, 1];

        foreach (array_map('mathSetOperand', $fractions) as $fraction) {
            $best = $fraction[0] * $best[1] > $best[0] * $fraction[1] ? $fraction : $best;
        }

        return ['number', ...$best];
    }

    if (preg_match("/^(\d+, \d+, \d+, \d+): qaysi biri (\d+) ga qoldiqsiz bo'linadi\?$/", $text, $parts) === 1) {
        $numbers = mathSetNumbers($parts[1]);
        expect(array_map('intval', $options))->toEqualCanonicalizing($numbers, $text);
        $divisible = array_values(array_filter($numbers, fn (int $value): bool => $value % (int) $parts[2] === 0));
        expect($divisible)->toHaveCount(1, $text);

        return $number($divisible[0]);
    }

    if (preg_match("/^(\d+) sonini (o'nliklargacha|yuzliklargacha|mingliklargacha) yaxlitlang\.$/", $text, $parts) === 1) {
        $unit = ["o'nliklargacha" => 10, 'yuzliklargacha' => 100, 'mingliklargacha' => 1000][$parts[2]];

        return $number(intdiv((int) $parts[1] + intdiv($unit, 2), $unit) * $unit);
    }

    if (preg_match("/^(\d+)\/(10|100) o'nli kasrda qanday yoziladi\?$/", $text, $parts) === 1) {
        return $number((int) $parts[1], (int) $parts[2]);
    }

    if (preg_match('/^(\d+) ning (\d+) foizi necha\?$/', $text, $parts) === 1) {
        return $number($parts[1] * $parts[2], 100);
    }

    if (preg_match("/^Tomonlari (\d+) cm va (\d+) cm bo'lgan to'g'ri to'rtburchakning (perimetri necha santimetr|yuzi necha kvadrat santimetr)\?$/", $text, $parts) === 1) {
        return $number(str_starts_with($parts[3], 'perimetri') ? 2 * ($parts[1] + $parts[2]) : $parts[1] * $parts[2]);
    }

    if (preg_match('/^Uchburchakning asosi (\d+) cm, balandligi (\d+) cm\. Yuzi necha kvadrat santimetr\?$/', $text, $parts) === 1) {
        return $number($parts[1] * $parts[2], 2);
    }

    if (preg_match("/^(?:Avtobus|Poyezd|Yengil mashina|Velosipedchi) soatiga (\d+) km tezlik bilan (\d+) soat yurdi\. U necha kilometr yo'l bosdi\?$/", $text, $parts) === 1) {
        return $number($parts[1] * $parts[2]);
    }

    if (preg_match('/^(\d+) : (\d+) nisbatni qisqartiring\.$/', $text, $parts) === 1) {
        return ['ratio', ...mathSetReduce((int) $parts[1], (int) $parts[2])];
    }

    if (preg_match("/^(\d+(?:, \d+){1,2} va \d+) sonlarining o'rtacha qiymati necha\?$/", $text, $parts) === 1) {
        $numbers = mathSetNumbers($parts[1]);

        return $number(array_sum($numbers), count($numbers));
    }

    throw new PHPUnit\Framework\AssertionFailedError('No pattern knows this prompt: '.$prompt);
}

function mathSetIsRight(array $expected, string $option): bool
{
    $value = mathSetOptionValue($option);

    if ($expected[0] === 'remainder') {
        return $value[0] === 'remainder'
            && $expected[1] === $expected[2] * $value[1] + $value[2]
            && $value[2] >= 0
            && $value[2] < $expected[2];
    }

    if ($expected[0] === 'ratio') {
        return $value === ['number', $expected[1], $expected[2]]
            && mathSetBare($option) === $expected[1].' : '.$expected[2];
    }

    return $value === $expected;
}

function mathSetSame(string $prompt): string
{
    $plain = str_replace([' ', "\u{00A0}"], '', mb_strtolower($prompt));

    if (preg_match('/^([\d\/,]+)([+·])([\d\/,]+)=\?$/u', $plain, $parts) === 1) {
        $operands = [$parts[1], $parts[3]];
        sort($operands, SORT_STRING);

        return $operands[0].$parts[2].$operands[1].'=?';
    }

    return $plain;
}

it('ships exactly the eleven maths sets', function (): void {
    $files = array_map(fn (string $file): string => basename($file, '.json'), glob(base_path('database/official-sets/uz/math-uz-g[1-5]-*.json')));

    expect($files)->toEqualCanonicalizing(array_keys(MATH_SET_EXPECTED_TEXTS));
});

it('keeps the agreed titles, descriptions and set fields', function (): void {
    foreach (mathSetDocuments() as $source => $set) {
        $grade = (int) substr($source, strlen('math-uz-g'), 1);
        $mixed = str_ends_with($source, '-mixed');

        expect([$set['title'], $set['description']])->toBe(MATH_SET_EXPECTED_TEXTS[$source], $source)
            ->and([$set['source'], $set['game_key'], $set['language'], $set['subject_code'], $set['grades'], $set['level']])
            ->toBe([$source, 'tug_of_war', 'uz', 'matematika', [$grade], $grade <= 2 ? 'easy' : 'medium'], $source)
            ->and(array_key_exists('indexed', $set))->toBe($mixed, $source)
            ->and($set['indexed'] ?? null)->toBe($mixed ? false : null, $source)
            ->and(array_intersect(['cover', 'ranked'], array_keys($set)))->toBe([], $source)
            ->and(array_column($set['questions'], 'image'))->toBe([], $source);
    }
});

it('marks exactly the calculated answer as correct in every question', function (): void {
    $checked = 0;

    foreach (mathSetDocuments() as $source => $set) {
        foreach ($set['questions'] as $question) {
            $where = $source.': '.$question['prompt'].' ['.implode(' | ', $question['options']).']';
            $expected = mathSetExpected($question['prompt'], $question['options']);
            $right = array_keys(array_filter($question['options'], fn (string $option): bool => mathSetIsRight($expected, $option)));
            $values = array_map(fn (string $option): string => implode(':', mathSetOptionValue($option)), $question['options']);

            expect($question['options'])->toHaveCount(4, $where)
                ->and($right)->toBe([$question['correct_option']], $where)
                ->and(array_unique($values))->toHaveCount(4, $where);
            $checked++;
        }
    }

    expect($checked)->toBe(380);
});

it('balances the question counts and the correct positions', function (): void {
    foreach (mathSetDocuments() as $source => $set) {
        $topic = in_array($source, MATH_SET_TOPIC_SOURCES, true);
        $positions = array_column($set['questions'], 'correct_option');
        $counts = array_values(array_count_values($positions));
        sort($counts);

        expect($set['questions'])->toHaveCount($topic ? 30 : 40, $source)
            ->and($counts)->toBe($topic ? [7, 7, 8, 8] : [10, 10, 10, 10], $source);

        foreach (array_keys($positions) as $index) {
            if ($index >= 2) {
                expect($positions[$index] === $positions[$index - 1] && $positions[$index] === $positions[$index - 2])->toBeFalse($source.' repeats a position three times at '.$index);
            }
        }
    }
});

it('never repeats a calculation inside a file or from a topic file in a mixed one', function (): void {
    $documents = mathSetDocuments();
    $topicPrompts = [];

    foreach (MATH_SET_TOPIC_SOURCES as $source) {
        foreach ($documents[$source]['questions'] as $question) {
            $topicPrompts[mathSetSame($question['prompt'])] = $source;
        }
    }

    foreach ($documents as $source => $set) {
        $prompts = array_map(fn (array $question): string => mathSetSame($question['prompt']), $set['questions']);

        expect($prompts)->toBe(array_unique($prompts), $source.' repeats a calculation');

        if (! in_array($source, MATH_SET_TOPIC_SOURCES, true)) {
            expect(array_values(array_intersect($prompts, array_keys($topicPrompts))))->toBe([], $source.' repeats a topic calculation');
        }
    }
});

it('contains none of the calculations reserved for the lesson pages', function (): void {
    $sums = ['8+5', '5+8', '13−6', '64−38', '63−x=26', '2/8+3/8', '3/8+2/8', '2/4+5/4', '5/4+2/4',
        '3·5+7·2', '5·3+7·2', '3·5+2·7', '5·3+2·7', '7·2+3·5', '7·2+5·3', '2·7+3·5', '2·7+5·3',
        '3·5+7', '5·3+7', '7+3·5', '7+5·3', '80ning25foizi'];
    $products = ['6·7', '7·6', '6·8', '8·6', '5·7', '7·5', '42:7', '17:5', '17:4', '23:4', '29:6', '38:7', '19:3', '45:8', '26:4', '31:5', '50:9', '40:6', '84:3', '612:6', '1224:6', '24:6·2'];
    $rules = [
        ...array_map(fn (string $text): string => '~(?<![\d,/·:])'.preg_quote($text, '~').'(?![\d,/·:])~u', $sums),
        ...array_map(fn (string $text): string => '~(?<![\d,/])'.preg_quote($text, '~').'(?![\d,/])~u', $products),
        '~^tomonlari(6cmva4|4cmva6)cm~u',
        '~^tomonlari(6cmva7|7cmva6|6cmva8|8cmva6|5cmva7|7cmva5)cm.*yuzi~u',
        '~^uchburchakningasosi(6cm,balandligi7|7cm,balandligi6|6cm,balandligi8|8cm,balandligi6|5cm,balandligi7|7cm,balandligi5)cm~u',
    ];

    foreach (mathSetDocuments() as $source => $set) {
        foreach ($set['questions'] as $question) {
            $plain = str_replace([' ', "\u{00A0}"], '', mb_strtolower($question['prompt']));

            foreach ($rules as $rule) {
                expect(preg_match($rule, $plain))->toBe(0, $source.' holds a reserved calculation: '.$question['prompt']);
            }
        }
    }
});

function mathSetFirstGradeKind(string $prompt): ?string
{
    if (str_contains($prompt, '□')) {
        return 'unknown';
    }

    if (preg_match('/^(\d+) ([+−]) (\d+) = \?$/u', $prompt, $parts) !== 1) {
        return null;
    }

    [$left, $right] = [(int) $parts[1], (int) $parts[3]];
    $plus = $parts[2] === '+';

    if ($plus ? $left + $right <= 10 : $left <= 10) {
        return 'within-ten';
    }

    $crossing = $plus
        ? $left <= 9 && $right <= 9
        : $left <= 18 && $right <= 9 && $left % 10 < $right;

    return $crossing ? 'crossing-ten' : null;
}

it('offers a first grader only numbers already learnt', function (): void {
    $limits = [
        'math-uz-g1-within-10' => ['within-ten' => [10, 30]],
        'math-uz-g1-cross-ten' => ['crossing-ten' => [20, 30]],
        'math-uz-g1-mixed' => ['within-ten' => [10, 10], 'unknown' => [10, 4], 'crossing-ten' => [20, 12]],
    ];
    $documents = mathSetDocuments();

    foreach ($limits as $source => $kinds) {
        $seen = array_fill_keys(array_keys($kinds), 0);

        foreach ($documents[$source]['questions'] as $question) {
            $kind = mathSetFirstGradeKind($question['prompt']);

            if (! isset($kinds[$kind])) {
                continue;
            }

            $seen[$kind]++;

            foreach ($question['options'] as $option) {
                $where = $source.': '.$question['prompt'].' offers '.$option;

                expect($option)->toMatch('/^\d+$/', $where)
                    ->and((int) $option)->toBeLessThanOrEqual($kinds[$kind][0], $where);
            }
        }

        expect($seen)->toBe(array_map(fn (array $kind): int => $kind[1], $kinds), $source);
    }
});

function mathSetOrder(array $left, array $right): int
{
    return $left[0] === 'remainder'
        ? [$left[1], $left[2]] <=> [$right[1], $right[2]]
        : $left[1] * $right[2] <=> $right[1] * $left[2];
}

function mathSetIsNeighbour(array $option, array $answer, int $step): bool
{
    return $answer[0] === 'remainder'
        ? $option[1] === $answer[1] + $step
        : $option[1] * $answer[2] === ($answer[1] + $step * $answer[2]) * $option[2];
}

it('spreads the answer over every place by size', function (): void {
    $measured = [
        'math-uz-g1-within-10' => 30,
        'math-uz-g1-cross-ten' => 30,
        'math-uz-g2-times-2-5' => 30,
        'math-uz-g2-times-6-9' => 30,
        'math-uz-g3-remainder' => 30,
        'math-uz-g3-long-division' => 30,
        'math-uz-g1-mixed' => 36,
        'math-uz-g2-mixed' => 40,
        'math-uz-g3-mixed' => 40,
        'math-uz-g4-mixed' => 28,
        'math-uz-g5-mixed' => 40,
    ];
    $failures = [];

    foreach (mathSetDocuments() as $source => $set) {
        $ranks = [0, 0, 0, 0];
        $both = 0;

        foreach ($set['questions'] as $question) {
            if (preg_match("/: (eng (katta|kichik) son qaysi|qaysi kasr eng katta)\\?$|qaysi biri \\d+ ga qoldiqsiz bo'linadi\\?$/u", $question['prompt']) === 1) {
                continue;
            }

            $values = array_map(fn (string $option): array => mathSetOptionValue($option), $question['options']);
            $answer = $values[$question['correct_option']];
            $ranks[count(array_filter($values, fn (array $value): bool => mathSetOrder($value, $answer) < 0))]++;
            $has = fn (int $step): bool => array_filter($values, fn (array $value): bool => mathSetIsNeighbour($value, $answer, $step)) !== [];
            $both += $has(-1) && $has(1) ? 1 : 0;
        }

        $total = array_sum($ranks);

        expect($total)->toBe($measured[$source], $source);

        if (min($ranks) * 100 < 20 * $total || max($ranks) * 100 > 30 * $total || $both * 100 > 30 * $total) {
            $failures[] = $source.' ranks '.implode('/', $ranks).', both neighbours '.$both.' of '.$total;
        }
    }

    expect($failures)->toBe([]);
});

it('lets only the borrowed quotient carry a remainder as large as the divisor', function (): void {
    $checked = 0;

    foreach (mathSetDocuments() as $source => $set) {
        foreach ($set['questions'] as $question) {
            if (! str_contains($question['options'][0], 'qold.')) {
                continue;
            }

            $where = $source.': '.$question['prompt'].' ['.implode(' | ', $question['options']).']';
            expect(preg_match('/^(\\d+) : (\\d+) = \\?$/', $question['prompt'], $parts))->toBe(1, $where);
            [$dividend, $divisor] = [(int) $parts[1], (int) $parts[2]];
            [$quotient, $remainder] = [intdiv($dividend, $divisor), $dividend % $divisor];
            $values = array_map(fn (string $option): array => mathSetOptionValue($option), $question['options']);
            $answer = $values[$question['correct_option']];
            $oversized = array_values(array_filter($values, fn (array $value): bool => $value[2] >= $divisor));
            $answerIsSmallest = array_filter($values, fn (array $value): bool => mathSetOrder($value, $answer) < 0) === [];

            expect($oversized)->toBe($answerIsSmallest ? [] : [['remainder', $quotient - 1, $remainder + $divisor]], $where);
            $checked++;
        }
    }

    expect($checked)->toBe(38);
});

it('writes the agreed notation', function (): void {
    foreach (mathSetDocuments() as $source => $set) {
        foreach ([$set['title'], $set['description']] as $text) {
            expect(preg_match('/[×÷’‘ʻ]/u', $text))->toBe(0, $source.': '.$text);
        }

        foreach ($set['questions'] as $question) {
            foreach ([$question['prompt'], ...$question['options']] as $text) {
                expect(preg_match('/[×÷’‘ʻ\-]|\d\.\d/u', $text))->toBe(0, $source.': '.$text)
                    ->and(preg_match('/(?<![\d,])\d{4}|(?<![\d,])\d \d{3}(?!\d)/u', $text))->toBe(0, $source.' groups thousands wrongly: '.$text);
            }
        }
    }
});

function mathSetExactPrompts(array $set, string $pattern): array
{
    $found = [];

    foreach ($set['questions'] as $question) {
        if (preg_match($pattern, mathSetBare($question['prompt']), $parts) === 1) {
            $found[] = $parts;
        }
    }

    return $found;
}

it('keeps the third grade long division within three digits', function (): void {
    $documents = mathSetDocuments();
    $topic = mathSetExactPrompts($documents['math-uz-g3-long-division'], '/^(\d+) : (\d) = \?$/');
    $mixed = mathSetExactPrompts($documents['math-uz-g3-mixed'], '/^(\d+) : (\d) = \?$/');

    foreach ([...$topic, ...$mixed] as [$prompt, $dividend]) {
        expect(strlen($dividend))->toBeLessThanOrEqual(3, $prompt);
    }

    $digits = array_count_values(array_map(fn (array $parts): int => strlen($parts[1]), $topic));
    ksort($digits);

    expect($digits)->toBe([2 => 10, 3 => 20]);

    foreach ($topic as [$prompt, $dividend, $divisor]) {
        expect(intdiv((int) $dividend, (int) $divisor))->toBeGreaterThanOrEqual(11, $prompt);
    }
});

it('asks a fourth grader two digit products and divisions instead of percentages', function (): void {
    $set = mathSetDocuments()['math-uz-g4-mixed'];

    expect(mathSetExactPrompts($set, '/foiz/u'))->toBe([])
        ->and(mathSetExactPrompts($set, '/^\d{2} · \d{2} = \?$/u'))->toHaveCount(3)
        ->and(mathSetExactPrompts($set, '/^\d+ : \d{2} = \?$/'))->toHaveCount(3);
});

it('always offers the triangle area that was not halved', function (): void {
    $triangles = mathSetDocuments()['math-uz-g5-mixed']['questions'];
    $checked = 0;

    foreach ($triangles as $question) {
        if (preg_match('/^Uchburchakning asosi (\d+) cm, balandligi (\d+) cm\./', $question['prompt'], $parts) !== 1) {
            continue;
        }

        expect($question['options'])->toContain((string) ($parts[1] * $parts[2]));
        $checked++;
    }

    expect($checked)->toBe(6);
});

it('shares no multiplication fact between the two times table sets', function (): void {
    $documents = mathSetDocuments();
    $facts = fn (string $source): array => array_map(
        fn (array $parts): string => min($parts[1], $parts[2]).'·'.max($parts[1], $parts[2]),
        mathSetExactPrompts($documents[$source], '/^(\d+) · (\d+) = \?$/u'),
    );
    $low = $facts('math-uz-g2-times-2-5');
    $high = $facts('math-uz-g2-times-6-9');

    expect(array_values(array_intersect($low, $high)))->toBe([])
        ->and($low)->toHaveCount(14)
        ->and($high)->toHaveCount(14)
        ->and(array_filter($low, fn (string $fact): bool => (int) explode('·', $fact)[1] > 5))->toHaveCount(4);
});
