<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * The read-only state and the once-per-account allowance are only disclosed in
 * the documents (O-99), so the clause reaching the page is the whole disclosure.
 * A section added to the array but unreachable on the rendered page would leave
 * the behaviour shipped and undisclosed.
 */
it('publishes the plan-expiry clause on the offer page in every locale', function (string $locale): void {
    $sections = __('legal.pages.offer.sections', [], $locale);

    expect($sections)->toHaveCount(8);

    $html = $this->get('/'.$locale.'/public-offer')->assertOk()->getContent();

    expect($html)->toContain(e($sections[4]['title']));

    foreach ($sections[4]['items'] as $item) {
        expect($html)->toContain(e($item));
    }
})->with(['en', 'uz', 'ru', 'de', 'es']);

/**
 * Terms section 4 is what lets the content survive the account, and section 5
 * repeats the fallback for a reader who never opens the offer.
 */
it('publishes the content licence and the fallback item on the terms page', function (): void {
    $sections = __('legal.pages.terms.sections', [], 'uz');

    $html = $this->get('/uz/terms')->assertOk()->getContent();

    foreach ($sections[3]['items'] as $item) {
        expect($html)->toContain(e($item));
    }

    expect($html)->toContain(e(end($sections[4]['items'])));
});
