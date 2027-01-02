<?php

declare(strict_types=1);

const LESSON_SET_WAVE_TWO_SEED = 20270101;

function lessonSetsWaveTwo(): array
{
    $sets = [
        'lesson-uz-g1-missing-part' => [1, "noma'lum qism", '7 = 3 + ? kabi tengliklarda yashiringan qismni topishga oid', lessonSetMissingPart(...)],
        'lesson-uz-g1-how-many-more' => [1, "nechta ko'p, nechta kam", "Ikki sonni taqqoslab, nechta ko'p yoki kam ekanini topishga oid", lessonSetHowManyMore(...)],
        'lesson-uz-g1-measure-cm' => [1, "santimetr bilan o'lchash", "Chizg'ichdagi boshi va oxiri bo'yicha kesma uzunligini topishga oid", lessonSetMeasure(...)],
        'lesson-uz-g1-equality' => [1, 'tenglik', '1 + 6 = 4 + ? kabi tengliklarda ikki tomonni tenglashga oid', lessonSetEquality(...)],
        'lesson-uz-g2-share-equally' => [2, "bo'lish", "Teng bo'laklarga bo'lishga oid", lessonSetShare(...)],
        'lesson-uz-g2-times-as-many' => [2, "ta ko'p va marta ko'p", "«2 ta ko'p» va «2 marta ko'p» farqiga oid", lessonSetTimes(...)],
        'lesson-uz-g2-subtract-open-ten' => [2, "o'nlikni ochib ayirish", "Ikki xonali sonlarni o'nlikni ochib ayirishga oid", lessonSetOpenTen(...)],
        'lesson-uz-g2-clock' => [2, 'soat necha', "Soat millarini o'qish va vaqtni hisoblashga oid", lessonSetClock(...)],
        'lesson-uz-g3-kilogram-gram' => [3, 'kilogramm va gramm', 'Kilogramm va grammni grammga aylantirishga oid', lessonSetGrams(...)],
        'lesson-uz-g3-share-of-number' => [3, 'sonning ulushi', 'Sonning bitta ulushini topishga oid', lessonSetPartOf(...)],
        'lesson-uz-g3-area-perimeter' => [3, 'yuz va perimetr', "To'g'ri to'rtburchakning yuzi va perimetrini ajratishga oid", lessonSetRectangle(...)],
        'lesson-uz-g3-zero-in-quotient' => [3, "bo'linmadagi nol", "Bo'linmasining o'rtasida nol bor bo'lish misollariga oid", lessonSetZero(...)],
        'lesson-uz-g4-decimals-compare' => [4, "o'nli kasrlarni taqqoslash", "Eng katta yoki eng kichik o'nli kasrni topishga oid", lessonSetDecimals(...)],
        'lesson-uz-g4-fractions-compare' => [4, 'kasrlarni taqqoslash', 'Surati yoki maxraji teng kasrlarni taqqoslashga oid', lessonSetFractions(...)],
        'lesson-uz-g4-fractions-add' => [4, "kasrlarni qo'shish va ayirish", "Maxraji teng kasrlarni qo'shish va ayirishga oid", lessonSetFractionSums(...)],
        'lesson-uz-g4-rounding' => [4, 'yaxlitlash', "Sonlarni o'nliklargacha va yuzliklargacha yaxlitlashga oid", lessonSetRounding(...)],
    ];

    return array_map(fn (array $set): array => [
        'grade' => $set[0],
        'count' => 20,
        'title' => "{$set[0]}-sinf matematika: {$set[1]}, 20 ta savol",
        'description' => "{$set[2]} 20 ta savol. {$set[0]}-sinf uchun, ikki jamoa bitta ekranda o'ynaydi.",
        'questions' => $set[3],
    ], $sets);
}

function lessonSetMissingPart(): array
{
    $first = [[10, 2], [9, 1], [7, 3], [6, 5], [8, 7], [10, 9], [9, 4], [7, 1], [8, 6], [6, 3]];
    $second = [[10, 5], [9, 7], [8, 4], [7, 6], [6, 2], [10, 8], [9, 8], [5, 4], [8, 1], [10, 1]];
    $ask = fn (string $form): Closure => function (array $pair) use ($form): array {
        [$whole, $known] = $pair;
        $value = $whole - $known;

        return [sprintf($form, $whole, $known), $value, [$whole + $known, $value + 1, $value - 1, $known, $value + 2]];
    };

    return [...array_map($ask('%d = %d + ?'), $first), ...array_map($ask('? + %2$d = %1$d'), $second)];
}

function lessonSetHowManyMore(): array
{
    $more = [[9, 7], [8, 3], [10, 6], [7, 2], [6, 1], [10, 4], [8, 7], [9, 2], [5, 2], [10, 1]];
    $less = [[8, 6], [9, 1], [7, 3], [10, 5], [6, 4], [8, 2], [9, 8], [10, 2], [7, 6], [5, 1]];
    $ask = fn (string $form): Closure => function (array $pair) use ($form): array {
        [$large, $small] = $pair;
        $value = $large - $small;

        return [sprintf($form, $large, $small), $value, [$large + $small, $value + 1, $value - 1, $small, $value + 2]];
    };

    return [...array_map($ask("%d soni %d dan nechta ko'p?"), $more), ...array_map($ask('%2$d soni %1$d dan nechta kam?'), $less)];
}

function lessonSetMeasure(): array
{
    $pairs = [
        [2, 8], [1, 9], [3, 10], [4, 8], [5, 12], [6, 9], [2, 10], [1, 8], [4, 9], [6, 12],
        [2, 4], [5, 10], [7, 12], [3, 12], [1, 3], [8, 12], [0, 5], [0, 8], [0, 9], [0, 3],
    ];

    return array_map(function (array $pair): array {
        [$from, $to] = $pair;
        $value = $to - $from;

        return ["Kesma {$from} dan {$to} gacha. Necha santimetr?", $value, [$to, $value + 1, $value - 1, $value + 2]];
    }, $pairs);
}

function lessonSetEquality(): array
{
    $sums = [
        [1, 6, 4], [6, 1, 3], [3, 3, 2], [4, 4, 5], [8, 1, 6], [2, 6, 3], [5, 5, 7], [8, 2, 6], [9, 1, 5], [6, 4, 8],
        [3, 6, 4], [7, 3, 9], [5, 3, 1], [6, 5, 7], [8, 4, 9], [9, 2, 5], [7, 5, 6], [9, 4, 8], [8, 6, 9], [7, 8, 10],
    ];

    return array_map(function (array $sum): array {
        [$first, $second, $beside] = $sum;
        $value = $first + $second - $beside;

        return ["{$first} + {$second} = {$beside} + ?", $value, [$first + $second, $value + 1, $value - 1, $second, $value + 2]];
    }, $sums);
}

function lessonSetShare(): array
{
    $pairs = [
        [16, 2], [4, 2], [18, 3], [21, 3], [24, 3], [27, 3], [20, 4], [24, 4], [28, 4], [32, 4],
        [25, 5], [30, 5], [35, 5], [18, 6], [24, 6], [30, 6], [14, 7], [21, 7], [16, 8], [18, 9],
    ];

    return array_map(function (array $pair): array {
        [$total, $parts] = $pair;
        $value = intdiv($total, $parts);

        return ["{$total} : {$parts} = ?", $value, [$total - $parts, $value + 1, $value - 1, $parts, $value + 2]];
    }, $pairs);
}

function lessonSetTimes(): array
{
    $times = [[7, 2], [2, 5], [5, 3], [6, 4], [9, 2], [3, 5], [4, 4], [2, 7], [10, 3], [8, 3]];
    $plus = [[7, 2], [2, 5], [5, 3], [6, 4], [9, 2], [3, 5], [4, 4], [12, 2], [10, 3], [8, 3]];

    return [
        ...array_map(fn (array $pair): array => [
            "{$pair[0]} dan {$pair[1]} marta ko'p son qaysi?",
            $pair[0] * $pair[1],
            [$pair[0] + $pair[1], $pair[0] * $pair[1] + 1, $pair[0] * ($pair[1] - 1), $pair[0] * ($pair[1] + 1)],
        ], $times),
        ...array_map(fn (array $pair): array => [
            "{$pair[0]} dan {$pair[1]} ta ko'p son qaysi?",
            $pair[0] + $pair[1],
            [$pair[0] * $pair[1], $pair[0] + $pair[1] + 1, $pair[0] + $pair[1] - 1, $pair[0] + $pair[1] + 2],
        ], $plus),
    ];
}

function lessonSetOpenTen(): array
{
    $pairs = [
        [41, 17], [62, 38], [83, 25], [54, 29], [75, 48], [91, 36], [33, 14], [46, 28], [70, 23], [82, 57],
        [65, 39], [94, 46], [51, 18], [37, 19], [63, 27], [84, 66], [60, 42], [73, 35], [42, 26], [95, 58],
    ];

    return array_map(function (array $pair): array {
        [$from, $take] = $pair;
        $value = $from - $take;
        $turned = (intdiv($from, 10) - intdiv($take, 10)) * 10 + $take % 10 - $from % 10;

        return ["{$from} − {$take} = ?", $value, [$turned, $value + 10, $value - 10, $value + 1, $value - 1]];
    }, $pairs);
}

function lessonSetTime(int $minutes): string
{
    return sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
}

function lessonSetClock(): array
{
    $hands = [[4, 2], [7, 5], [2, 8], [9, 4], [5, 10], [1, 7], [11, 1], [8, 11], [3, 9], [10, 7]];
    $later = [[8, 20, 15], [7, 10, 30], [2, 15, 20], [5, 40, 20], [9, 50, 15], [1, 35, 25], [4, 5, 45], [11, 25, 10], [6, 45, 30], [3, 55, 10]];

    return [
        ...array_map(function (array $pair): array {
            [$hour, $long] = $pair;
            $time = $hour * 60 + $long * 5;

            return [
                "Kichik mil {$hour} bilan ".($hour + 1)." orasida, katta mil {$long} da. Soat necha?",
                lessonSetTime($time),
                [lessonSetTime($time % 60 + ($hour === 11 ? 12 : $hour + 1) * 60), lessonSetTime($long * 60 + $hour * 5), lessonSetTime($hour * 60 + $long), lessonSetTime($time + ($long === 11 ? -5 : 5))],
            ];
        }, $hands),
        ...array_map(function (array $given): array {
            [$hour, $minute, $after] = $given;
            $time = $hour * 60 + $minute + $after;
            $shift = intdiv($minute + $after, 60) === 0 ? 60 : -60;

            return [
                lessonSetTime($hour * 60 + $minute)." dan {$after} minut keyin soat necha?",
                lessonSetTime($time),
                [lessonSetTime($time + $shift), lessonSetTime($time + 5), lessonSetTime($time - 5), lessonSetTime($time + 10)],
            ];
        }, $later),
    ];
}

function lessonSetGrams(): array
{
    $masses = [
        [2, 60], [3, 5], [5, 40], [7, 80], [4, 25], [6, 3], [8, 15], [9, 90], [1, 50], [2, 7],
        [3, 300], [5, 250], [4, 600], [6, 45], [7, 125], [8, 30], [1, 9], [9, 4], [2, 350], [5, 70],
    ];

    return array_map(function (array $mass): array {
        [$large, $small] = $mass;
        $value = $large * 1000 + $small;

        return [
            "{$large} kg {$small} g necha gramm?",
            $value,
            [(int) ($large.$small), $large * 100 + $small, $large * 1000 + ($small < 100 ? $small * 10 : intdiv($small, 10)), $large * 10000 + $small, $value + 1000],
        ];
    }, $masses);
}

function lessonSetPartOf(): array
{
    $pairs = [
        [28, 4], [15, 3], [40, 8], [35, 5], [54, 9], [14, 2], [42, 6], [27, 3], [32, 4], [56, 7],
        [25, 5], [48, 6], [63, 9], [18, 2], [21, 7], [45, 5], [72, 8], [36, 6], [30, 3], [49, 7],
    ];

    return array_map(function (array $pair): array {
        [$total, $parts] = $pair;
        $value = intdiv($total, $parts);

        return ["{$total} ning 1/{$parts} qismi nechaga teng?", $value, [$total - $parts, $parts, $value + 1, $value - 1, $value + 2]];
    }, $pairs);
}

function lessonSetRectangle(): array
{
    $areas = [[7, 3], [8, 2], [9, 4], [6, 5], [10, 3], [5, 2], [8, 6], [7, 5], [9, 6], [10, 7]];
    $borders = [[7, 2], [9, 5], [7, 6], [10, 4], [8, 7], [5, 4], [12, 3], [11, 6], [9, 7], [8, 3]];

    return [
        ...array_map(fn (array $sides): array => [
            "Bo'yi {$sides[0]} m, eni {$sides[1]} m. Yuzi necha m²?",
            $sides[0] * $sides[1],
            [2 * ($sides[0] + $sides[1]), $sides[0] + $sides[1], $sides[0] * $sides[1] + $sides[0], $sides[0] * $sides[1] - $sides[1]],
        ], $areas),
        ...array_map(fn (array $sides): array => [
            "Bo'yi {$sides[0]} m, eni {$sides[1]} m. Perimetri necha m?",
            2 * ($sides[0] + $sides[1]),
            [$sides[0] * $sides[1], $sides[0] + $sides[1], 2 * $sides[0] + $sides[1], 2 * ($sides[0] + $sides[1]) + 2],
        ], $borders),
    ];
}

function lessonSetZero(): array
{
    $pairs = [
        [102, 4], [104, 3], [105, 6], [106, 2], [107, 4], [108, 5], [109, 3], [102, 8], [103, 7], [201, 3],
        [205, 4], [203, 2], [206, 3], [304, 2], [301, 3], [302, 3], [405, 2], [106, 9], [107, 6], [104, 7],
    ];

    return array_map(function (array $pair): array {
        [$value, $parts] = $pair;
        $lost = intdiv($value, 100) * 10 + $value % 10;

        return [$value * $parts." : {$parts} = ?", $value, [$lost, $lost * 10, $value + 1, $value - 1, $value + 10]];
    }, $pairs);
}

function lessonSetExtremes(array $largest, array $smallest, string $noun, string $mark): array
{
    $ask = fn (string $word): Closure => function (array $numbers, int $index) use ($word, $noun, $mark): array {
        $turned = [...array_slice($numbers, $index % 3 + 1), ...array_slice($numbers, 0, $index % 3 + 1)];

        return [implode("{$mark} ", $turned).": eng {$word} {$noun} qaysi?", $numbers[0], array_slice($numbers, 1)];
    };

    return [
        ...array_map($ask('katta'), $largest, array_keys($largest)),
        ...array_map($ask('kichik'), $smallest, array_keys($smallest)),
    ];
}

function lessonSetDecimals(): array
{
    return lessonSetExtremes([
        ['0,6', '0,58', '0,07', '0,49'], ['0,3', '0,29', '0,08', '0,19'], ['0,9', '0,89', '0,75', '0,09'], ['0,41', '0,39', '0,4', '0,04'],
        ['0,8', '0,77', '0,08', '0,7'], ['1,2', '1,19', '1,02', '0,99'], ['0,51', '0,49', '0,5', '0,05'], ['2,4', '2,39', '2,04', '2,34'],
        ['0,65', '0,56', '0,6', '0,06'], ['3,1', '3,09', '3,01', '2,98'],
    ], [
        ['0,05', '0,5', '0,45', '0,15'], ['0,19', '0,2', '0,9', '0,91'], ['0,08', '0,1', '0,18', '0,8'], ['0,3', '0,4', '0,31', '0,33'],
        ['0,27', '0,3', '0,7', '0,72'], ['1,05', '1,5', '1,45', '1,1'], ['0,6', '0,7', '0,61', '0,66'], ['0,02', '0,2', '0,12', '0,21'],
        ['2,09', '2,1', '2,9', '2,19'], ['0,4', '0,5', '0,45', '0,54'],
    ], "o'nli kasr", ';');
}

function lessonSetFractions(): array
{
    return lessonSetExtremes([
        ['1/3', '1/8', '1/5', '1/6'], ['1/2', '1/9', '1/7', '1/4'], ['2/5', '2/11', '2/9', '2/7'], ['3/4', '3/10', '3/8', '3/5'],
        ['5/6', '5/12', '5/8', '5/9'], ['4/5', '4/11', '4/9', '4/6'], ['7/9', '3/9', '5/9', '4/9'], ['6/7', '2/7', '3/7', '4/7'],
        ['11/12', '5/12', '7/12', '1/12'], ['7/8', '1/8', '3/8', '4/8'],
    ], [
        ['1/10', '1/3', '1/4', '1/6'], ['1/12', '1/2', '1/5', '1/11'], ['2/9', '2/3', '2/5', '2/7'], ['3/11', '3/4', '3/7', '3/5'],
        ['5/12', '5/6', '5/7', '5/11'], ['4/9', '4/5', '4/7', '4/8'], ['1/6', '5/6', '4/6', '3/6'], ['2/9', '8/9', '5/9', '4/9'],
        ['3/10', '9/10', '7/10', '5/10'], ['2/11', '10/11', '4/11', '9/11'],
    ], 'kasr', ';');
}

function lessonSetFractionSums(): array
{
    $sums = [[8, 1, 4], [7, 1, 4], [9, 2, 5], [10, 3, 4], [11, 5, 3], [12, 4, 7], [6, 2, 3], [5, 1, 3], [10, 1, 6], [13, 6, 5]];
    $rests = [[8, 7, 2], [9, 8, 3], [10, 9, 2], [11, 10, 6], [12, 9, 4], [7, 6, 2], [6, 5, 1], [5, 4, 2], [13, 12, 5], [9, 7, 6]];
    $over = fn (int $top, int $bottom): string => $top > 0 ? "{$top}/{$bottom}" : '';

    return [
        ...array_map(fn (array $sum): array => [
            "{$sum[1]}/{$sum[0]} + {$sum[2]}/{$sum[0]} = ?",
            $over($sum[1] + $sum[2], $sum[0]),
            [$over($sum[1] + $sum[2], 2 * $sum[0]), $over($sum[1] + $sum[2] + 1, $sum[0]), $over($sum[1] + $sum[2] - 1, $sum[0])],
        ], $sums),
        ...array_map(fn (array $rest): array => [
            "{$rest[1]}/{$rest[0]} − {$rest[2]}/{$rest[0]} = ?",
            $over($rest[1] - $rest[2], $rest[0]),
            [$over($rest[1] - $rest[2], 2 * $rest[0]), $over($rest[1] - $rest[2] + 1, $rest[0]), $over($rest[1] - $rest[2] - 1, $rest[0]), $over($rest[1] - $rest[2] + 2, $rest[0])],
        ], $rests),
    ];
}

function lessonSetRounding(): array
{
    $ask = fn (int $place, string $word): Closure => function (int $number) use ($place, $word): array {
        $value = intdiv($number + intdiv($place, 2), $place) * $place;
        $other = $value > $number ? $value - $place : $value + $place;

        return [
            "{$number} sonini {$word} yaxlitlang.",
            $value,
            [$other, $place === 100 ? intdiv($number + 5, 10) * 10 : intdiv($number + 50, 100) * 100, $value + 2 * $place, $value + ($value > $number ? $place : -$place)],
        ];
    };

    return [
        ...array_map($ask(100, 'yuzliklargacha'), [347, 582, 129, 761, 450, 238, 895, 614, 950, 373, 506, 849]),
        ...array_map($ask(10, "o'nliklargacha"), [43, 86, 125, 564, 97, 372, 205, 651]),
    ];
}
