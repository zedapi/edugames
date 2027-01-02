<?php

use App\Support\MathsCalculation;

it('judges a calculation', function (string $calculation, bool $holds): void {
    expect(MathsCalculation::holds($calculation))->toBe($holds);
})->with([
    ['23 : 7 = 3 (qold. 2)', true],
    ['23 : 7 = 3 (qold. 3)', false],
    ['29 : 7 = 3 (qold. 8)', false],
    ['7 · 3 + 2 = 23', true],
    ['2 · (3 + 4) = 14', true],
    ['1,5 + 2,25 = 3,75', true],
    ['23 : 7 = 3', false],
    ['10 − 6 = 2', false],
    ['2 < 5', true],
    ['5 > 6', false],
    ['64 − 38 = ?', true],
    ['2/11 + 3/11 = 5/11', true],
    ['2/11 + 3/11 = 5/22', false],
    ['1/13 > 1/17', true],
    ['7/11 + 4/11 = 1', true],
    ['13/13 − 5/13 = 8/13', true],
    ['1 : 2/3 = 3/2', true],
    ['0,17 < 0,6', true],
]);

it('refuses text it cannot read', function (string $calculation, string $message): void {
    expect(fn () => MathsCalculation::holds($calculation))->toThrow(InvalidArgumentException::class, $message);
})->with([
    ['5 : 0 = 1', 'division by zero'],
    ['(2 + 3 = 5', 'unclosed bracket'],
    ['2 - 1 = 1', 'unread text'],
    ['a = 1', "unexpected 'a'"],
    ['1/0 = 1', 'division by zero'],
    ['1/2/3 = 1', 'unread text'],
    ['1 / 2 = 1', 'unread text'],
    ['5 · 3 = 15 (qold. 1)', 'a remainder needs a division'],
]);
