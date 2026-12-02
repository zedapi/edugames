<?php

use App\Services\Search\BooleanModeQuery;

const BOOLEAN_MODE_GRAMMAR = '/^(\+[^\s"*()+\-<>~@%]+\*)( \+[^\s"*()+\-<>~@%]+\*)*$/u';

it('builds an InnoDB boolean-mode query the parser accepts', function (string $input, string $expected): void {
    $built = BooleanModeQuery::build($input);

    expect($built)->toBe($expected);

    if ($built !== '') {
        expect(preg_match(BOOLEAN_MODE_GRAMMAR, $built))->toBe(1);
    }
})->with([
    'trailing minus' => ['Adabiyot 6-', '+adabiyot*'],
    'trailing minus on a long number' => ['Adabiyot 10-', '+adabiyot*'],
    'grade prefix' => ['8-sinf', '+sinf*'],
    'leading minus' => ['-sinf', '+sinf*'],
    'operators only' => ['++', ''],
    'language name with plus' => ['C++', ''],
    'ascii apostrophe splits like InnoDB' => ["o'zbek tili", '+zbek* +tili*'],
    'modifier letter stays inside the token' => ['oʻzbek tili', '+oʻzbek* +tili*'],
    'sql comment' => ['search_documents;--', '+search_documents*'],
    'every operator' => ['"x" (y) ~z >a <b @3', ''],
    'cyrillic' => ['Математика 5-класс', '+математика* +класс*'],
    'stopword' => ['the cat', '+cat*'],
    'duplicates' => ['algebra Algebra ALGEBRA', '+algebra*'],
    'percent and quotes' => ['50% "fractions"', '+fractions*'],
]);

it('caps the number of required terms', function (): void {
    $built = BooleanModeQuery::build('alpha bravo charlie delta echo foxtrot golf hotel india juliet');

    expect(explode(' ', $built))->toHaveCount(BooleanModeQuery::MAX_TOKENS)
        ->and(preg_match(BOOLEAN_MODE_GRAMMAR, $built))->toBe(1);
});
