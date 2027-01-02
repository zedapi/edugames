<?php

use App\Support\LessonMeasures;
use App\Support\LessonText;
use App\Support\MathsCalculation;

function lessonMeasureHolds(string $calculation): bool
{
    return ! in_array(false, array_map(MathsCalculation::holds(...), LessonMeasures::plain($calculation)), true);
}

it('judges a calculation with units', function (string $calculation, bool $holds): void {
    expect(lessonMeasureHolds($calculation))->toBe($holds);
})->with([
    ['7 kg 43 g = 7043 g', true],
    ['7 kg 43 g = 7430 g', false],
    ['8060 g = 8 kg 60 g', true],
    ['8060 g = 8 kg 6 g', false],
    ['9 kg 20 g = 9020 g', true],
    ['11 kg = 11000 g', true],
    ['11 soat = 660 min', true],
    ['11 soat = 1100 min', false],
    ['1 soat 20 min = 80 min', true],
    ['1/4 soat = 15 min', true],
    ['1,5 kg = 1500 g', true],
    ['2 km 300 m = 2300 m', true],
    ['3 dm² = 300 cm²', true],
    ['2 kun > 47 soat', true],
    ['5 t 2 s = 52 s', true],
    ["500 so'm + 300 so'm = 800 so'm", true],
    ['6 · 4 = 24 m²', true],
    ['6 · 4 = 20 m²', false],
    ['7 − 2 = 5 cm', true],
    ['5 cm = 7 − 2', true],
    ['7 − 2 = 5 cm = 50 mm', true],
    ['1 m = 100 cm = 1000 mm', true],
    ['1 m = 1 cm', false],
    ['3 · 2 kg 500 g = 7 kg 500 g', true],
    ['12 kg : 4 = 3 kg', true],
    ['6 m : 2 m = 3', true],
    ['999999 km = 999999000 m', true],
]);

it('refuses units that do not fit', function (string $calculation): void {
    expect(fn () => lessonMeasureHolds($calculation))->toThrow(InvalidArgumentException::class);
})->with([
    'two kinds' => ['3 kg = 3 m'],
    'length and area' => ['6 cm · 4 cm = 24 cm²'],
    'length times length' => ['6 m · 4 m = 24 m'],
    'a unit added to a bare number' => ['3 kg + 2 = 5 kg'],
    'a bare side and two units' => ['1500 = 1 kg 500 g'],
    'a bare side and a sum' => ['5 = 3 kg + 2 kg'],
    'a number divided by a unit' => ['12 : 3 kg = 4 kg'],
    'units that rise' => ['43 g 7 kg = 7043 g'],
    'one unit twice' => ['2 kg 3 kg = 5 kg'],
    'a unit without a number' => ['kg = 1000 g'],
    'a bare number between two units' => ['1 m = 1 = 1 cm'],
    'bare numbers between two units' => ['1 m = 1 = 1 = 1 cm'],
    'an unknown unit' => ['5 kg = 5 litr'],
]);

it('leaves a calculation without units as it is', function (): void {
    expect(LessonMeasures::plain('23 : 7 = 3 (qold. 2)'))->toBe(['23 : 7 = 3 (qold. 2)']);
});

it('draws fractions, large numbers and calculations', function (string $text, string $html): void {
    expect(LessonText::html($text))->toBe($html);
})->with([
    ['3/4', '<span class="ls-frac"><span>3/4</span><span aria-hidden="true" data-top="3" data-low="4"></span></span>'],
    ['`100/100`', '<b class="ls-calc"><span class="ls-frac"><span>100/100</span><span aria-hidden="true" data-top="100" data-low="100"></span></span></b>'],
    ['36000 va 1234567', "36\u{202F}000 va 1\u{202F}234\u{202F}567"],
    ['9999 va 0,123456', '9999 va 0,123456'],
    ['60 km/soat, 0/4, 3/101, 1/2/3', "60\u{A0}km/soat, 0/4, 3/101, 1/2/3"],
    ['5 cm, 40 min, 5 mushuk', "5\u{A0}cm, 40\u{A0}min, 5 mushuk"],
    ['U — -ning bilan, `-ni` esa', 'U — <span class="ls-nw">-ning</span> bilan, <b class="ls-calc"><span class="ls-nw">-ni</span></b> esa'],
    ['bitta-bitta - va 5-sinf', 'bitta-bitta - va 5-sinf'],
    ["bo'lak <b>", 'bo&#039;lak &lt;b&gt;'],
    ['`23 : 7 = 3 (qold. 2)`', '<b class="ls-calc">23 : 7 = 3 <span class="ls-nw">(qold. 2)</span></b>'],
]);
