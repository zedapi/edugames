<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders cookie consent and scroll restore markers on the landing page', function (): void {
    $this->get('/uz')
        ->assertOk()
        ->assertSee('id="cookieConsentBanner"', false)
        ->assertSee('data-cookie-consent="accept"', false)
        ->assertSee('data-landing-scroll-restore', false);
});

it('renders cookie consent on the standalone baraban game page', function (): void {
    $this->get('/uz/games/baraban')
        ->assertOk()
        ->assertSee('id="cookieConsentBanner"', false)
        ->assertSee('data-cookie-consent="accept"', false)
        ->assertDontSee('data-cookie-consent="reject"', false);
});

it('offers only an acknowledge control on the cookie notice, never a reject choice (O-155)', function (string $locale): void {
    $html = $this->get("/{$locale}")->assertOk()->getContent();

    expect(preg_match_all('/<button\b[^>]*\bdata-cookie-consent="([^"]*)"/', $html, $controls))->toBe(1)
        ->and($controls[1])->toBe(['accept'])
        ->and($html)->not->toContain('data-cookie-consent="reject"')
        ->and($html)->toContain(e(trans('cookie.consent.accept', [], $locale)))
        ->and(trans()->has('cookie.consent.reject', $locale, false))->toBeFalse();
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('re-prompts on the published cookie version rather than on a constant of its own', function (): void {
    config()->set('legal.versions.cookies', '2099-03-04');

    $this->get('/uz')
        ->assertOk()
        ->assertSee('var consentVersion = "2099-03-04"', false);
});

it('loads analytics on every page view before any consent decision is read (O-155)', function (): void {
    $this->get('/uz')
        ->assertOk()
        ->assertSee("loadAnalytics();\n            var consent = readConsent();", false);
});
