<?php

use App\Models\User;
use App\Models\UserConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

/**
 * The notice is the whole disclosure (O-99), and it has to cover both ways in —
 * it used to sit under the Google button only, where the password form never
 * reached it. Since the owner's 2026-09-19 ruling one sentence serves sign-in and
 * registration alike, so each page carries it exactly once.
 */
it('shows one legal notice below the whole sign-in form', function (): void {
    $html = $this->get('/uz/login')->assertOk()->getContent();

    // The partial prints the translation raw so its links render, so the sentence
    // is checked unescaped, by the literal fragments around its placeholders.
    $fragments = array_values(array_filter(
        array_map('trim', preg_split('/:(offer|terms|privacy)/', __('auth.legal_consent', [], 'uz'))),
        fn (string $fragment): bool => mb_strlen($fragment) > 3,
    ));

    expect($fragments)->not->toBeEmpty();

    foreach ($fragments as $fragment) {
        expect($html)->toContain($fragment);
    }

    expect(substr_count($html, $fragments[0]))->toBe(1);
});

/**
 * The registration page asked twice — once under the Google button and once in the
 * checkbox — and the owner ruled one notice in one place, below the submit button and
 * with no tick at all (O-124). The Google button points at it, so a reader reaching
 * that button is still told which documents it is about to bind them to.
 */
it('states the legal notice once on the registration page', function (): void {
    $html = $this->get('/uz/register')->assertOk()->getContent();

    $opening = trim(preg_split('/:(offer|terms|privacy)/', __('auth.legal_consent', [], 'uz'))[0]);

    expect(substr_count($html, $opening))->toBe(1)
        ->and($html)->toContain('id="signup-legal-consent"')
        ->and($html)->toContain('aria-describedby="signup-legal-consent"');
});

/**
 * O-107: the acceptance is taken once, at registration, and imported accounts get
 * theirs from `consents:backfill`. Signing in is not an acceptance event and must
 * not become one — it writes nothing and does not even look, so the hot auth path
 * carries no consent work at all.
 */
it('writes and reads nothing in the consent table when an account signs in', function (): void {
    User::factory()->create([
        'email' => 'returning@example.com',
        'username' => 'returning',
        'password' => Hash::make('secret-password'),
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->post('/uz/login', [
        'username' => 'returning@example.com',
        'password' => 'secret-password',
    ])->assertRedirect('/uz/dashboard');

    $touched = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $sql): bool => str_contains($sql, 'user_consents'))
        ->values()
        ->all();

    DB::disableQueryLog();

    expect($touched)->toBe([])
        ->and(UserConsent::query()->count())->toBe(0);
});
