<?php

use App\Support\SearchText;

it('folds apostrophes before unicode normalization', function (string $text): void {
    expect(SearchText::query($text))->toBe('ozbek tili');
})->with(["O'zbek tili", 'Oʻzbek tili', 'Oʼzbek tili', 'O‘zbek tili', 'O’zbek tili', 'O`zbek tili', 'O´zbek tili', 'O＇zbek tili', 'Oʹzbek tili', 'O′zbek tili']);

it('normalizes grades with zero padded facets', function (string $text, string $expected): void {
    expect(SearchText::query($text))->toBe($expected);
})->with([
    ['1-sinf', 'sinf01'], ['7 sinf', 'sinf07'], ['7 класс', 'sinf07'],
    ['grade 11', 'sinf11'], ['11-klass', 'sinf11'],
]);

it('indexes both transliteration conventions and the accepted apostrophe collisions', function (): void {
    $blob = SearchText::index("Ўзбек Жўраев she'r o'tish ma'no");
    expect($blob)->toContain('ozbek joraev sher otish mano')
        ->toContain('ozbek zhoraev sher otish mano')
        ->and(SearchText::query('Ўзбек тили'))->toBe('ozbek tili');
});
