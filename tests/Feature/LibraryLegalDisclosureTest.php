<?php

use App\Support\LegalDocuments;
use App\Support\Localization;

/**
 * A guest now opens a bounded preview of a free book, so the long-lived guest cookie
 * carries a second purpose and a second retention window. WP-6 publishes both: the
 * cookie document names the library purpose, and the privacy policy's guest item names
 * the openings it records and how long they are kept.
 */
$libraryWord = [
    'en' => 'library',
    'uz' => 'kutubxona',
    'ru' => 'библиотек',
    'de' => 'bibliothek',
    'es' => 'biblioteca',
];

it('tells a visitor that the guest cookie also identifies a library opening', function (string $locale) use ($libraryWord): void {
    expect(Localization::enabledLocales())->toContain($locale);

    $cookies = trans('legal.pages.cookies.sections', [], $locale);
    $body = (string) ($cookies[0]['body'] ?? '');

    expect($cookies[0]['title'] ?? '')->toStartWith('1.')
        ->and(mb_strtolower($body))->toContain($libraryWord[$locale])
        ->and($body)->toContain(':guest_days')
        ->and($body)->toContain(':library_event_days');
})->with(array_keys($libraryWord));

it('discloses the guest library openings and both retention windows, in every locale', function (string $locale) use ($libraryWord): void {
    $guestItem = trans('legal.pages.privacy.sections', [], $locale)[1]['items'][7] ?? null;

    expect($guestItem)->toBeString()
        ->and(mb_strtolower((string) $guestItem))->toContain($libraryWord[$locale])
        ->and((string) $guestItem)->toContain(':guest_days')
        ->and((string) $guestItem)->toContain(':library_event_days');
})->with(array_keys($libraryWord));

it('discloses the reading records an account leaves, in every locale', function (string $locale) use ($libraryWord): void {
    $item = trans('legal.pages.privacy.sections', [], $locale)[1]['items'][6] ?? null;

    expect($item)->toBeString()
        ->and(mb_strtolower((string) $item))->toContain($libraryWord[$locale])
        ->and((string) $item)->toContain(':library_event_days');
})->with(array_keys($libraryWord));

it('publishes both edited documents at a version above the one they replace', function (): void {
    expect(LegalDocuments::version('privacy'))->toBe('2026-12-11')
        ->and(strcmp(LegalDocuments::version('privacy'), '2026-12-06'))->toBeGreaterThan(0)
        ->and(strcmp(LegalDocuments::version('cookies'), '2026-12-11'))->toBeGreaterThanOrEqual(0)
        ->and(strcmp(LegalDocuments::version('cookies'), '2026-12-06'))->toBeGreaterThan(0);
});
