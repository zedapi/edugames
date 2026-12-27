<?php

use App\Support\MathsCalculation;

it('judges a calculation', function (string $calculation, bool $holds): void {
    expect(MathsCalculation::holds($calculation))->toBe($holds);
})->with([
    ['17 : 5 = 3 (qold. 2)', true],
    ['17 : 5 = 3 (qold. 3)', false],
    ['17 : 4 = 3 (qold. 5)', false],
    ['5 · 3 + 2 = 17', true],
    ['2 · (3 + 4) = 14', true],
    ['1,5 + 2,25 = 3,75', true],
    ['17 : 5 = 3', false],
    ['10 − 6 = 2', false],
    ['2 < 5', true],
    ['5 > 6', false],
    ['64 − 38 = ?', true],
]);

it('refuses text it cannot read', function (string $calculation, string $message): void {
    expect(fn () => MathsCalculation::holds($calculation))->toThrow(InvalidArgumentException::class, $message);
})->with([
    ['5 : 0 = 1', 'division by zero'],
    ['(2 + 3 = 5', 'unclosed bracket'],
    ['2 - 1 = 1', 'unread text'],
    ['a = 1', "unexpected 'a'"],
    ['5 · 3 = 15 (qold. 1)', 'a remainder needs a division'],
]);
