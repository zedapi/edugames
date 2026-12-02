<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'edugames.analytics.enabled' => true,
        'edugames.analytics.google_measurement_id' => 'G-TESTID0001',
        'edugames.analytics.yandex_metrika_id' => '12345678',
    ]);
});

/**
 * The loader runs before the consent banner is read, Metrika is initialised with
 * `location.href` and gtag sends the same URL as `page_location`, so a URL that is itself
 * a credential would leave the site in two analytics payloads. `AdsVisibility` already
 * refuses third-party script on exactly these pages; this is the same answer, once.
 */
it('ships no analytics on a page whose url carries a credential', function (string $url): void {
    $this->get($url)
        ->assertOk()
        ->assertSee('enabled: false', false)
        ->assertDontSee('enabled: true', false);
})->with([
    'query signature' => '/uz/login?signature=3b9d4f1c8a2e5d7f',
    'query token' => '/uz/forgot-password/reset?token=3b9d4f1c8a2e5d7f&email=learner%40example.test',
    'credential route' => '/uz/forgot-password',
]);

it('ships analytics on a page that carries no credential', function (): void {
    $this->get('/uz/login')
        ->assertOk()
        ->assertSee('enabled: true', false)
        ->assertSee('G-TESTID0001', false);
});

/**
 * A queued goal must not be spent by a credential page it can never report from: the
 * payload carries none, and the session keeps what it had.
 */
it('reports no queued goal from a credential page', function (): void {
    $this->withSession(['analytics.goals' => ['register_complete']])
        ->get('/uz/login?signature=3b9d4f1c8a2e5d7f')
        ->assertOk()
        ->assertSee('goals: []', false);
});
