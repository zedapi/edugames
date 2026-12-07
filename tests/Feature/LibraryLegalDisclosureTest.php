<?php

use App\Support\LegalDocuments;
use App\Support\Localization;

/**
 * OD-2 requires an account before a book opens, so no published document may describe a
 * guest cookie counting library openings. The account-side reading records still exist and
 * are disclosed where they belong, in the privacy policy's collection list.
 */
$libraryWord = [
    'en' => 'library',
    'uz' => 'kutubxona',
    'ru' => 'библиотек',
    'de' => 'bibliothek',
    'es' => 'biblioteca',
];

it('never tells a visitor that a guest cookie counts a library opening', function (string $locale) use ($libraryWord): void {
    expect(Localization::enabledLocales())->toContain($locale);

    $cookies = trans('legal.pages.cookies.sections', [], $locale);
    $guestItem = trans('legal.pages.privacy.sections', [], $locale)[1]['items'][7] ?? null;

    expect($cookies[0]['title'] ?? '')->toStartWith('1.')
        ->and(mb_strtolower((string) ($cookies[0]['body'] ?? '')))->not->toContain($libraryWord[$locale])
        ->and($guestItem)->toBeString()
        ->and(mb_strtolower((string) $guestItem))->not->toContain($libraryWord[$locale])
        ->and((string) $guestItem)->toContain(':guest_days');
})->with(array_keys($libraryWord));

it('discloses the reading records an account leaves, in every locale', function (string $locale) use ($libraryWord): void {
    $item = trans('legal.pages.privacy.sections', [], $locale)[1]['items'][6] ?? null;

    expect($item)->toBeString()
        ->and(mb_strtolower((string) $item))->toContain($libraryWord[$locale])
        ->and((string) $item)->toContain(':library_event_days');
})->with(array_keys($libraryWord));

it('publishes both edited documents at a version above the one they replace', function (): void {
    expect(LegalDocuments::version('privacy'))->toBe('2026-12-06')
        ->and(strcmp(LegalDocuments::version('privacy'), '2026-10-10'))->toBeGreaterThan(0)
        ->and(LegalDocuments::version('cookies'))->toBe('2026-12-06')
        ->and(strcmp(LegalDocuments::version('cookies'), '2026-08-22'))->toBeGreaterThan(0);
});
