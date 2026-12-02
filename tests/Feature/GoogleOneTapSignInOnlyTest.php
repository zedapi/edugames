<?php

use App\Models\LoginEvent;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserConsent;
use App\Support\LegalDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

function fakeSignInOnlyOneTapToken(string $providerId, string $email): void
{
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    Http::fake([
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([], 200),
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => $providerId,
            'email' => $email,
            'email_verified' => 'true',
            'name' => 'One Tap Visitor',
            'nonce' => 'one-tap-nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ], 200),
    ]);
}

/**
 * O-110: the One Tap card carries at most a privacy and a terms link, so an account registered
 * through it could only ever record two of the three documents. The unknown identity is refused
 * and sent to the registration form, where all three are presented.
 */
it('refuses an unknown google identity through one tap and sends it to registration', function (): void {
    fakeSignInOnlyOneTapToken('one-tap-stranger-1', 'one-tap-stranger@example.com');

    $this->withSession([
        'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
    ])->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', [
            'credential' => 'google-one-tap-id-token',
            'locale' => 'uz',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'registration_required')
        ->assertJsonPath('redirect', '/uz/register');

    $this->assertGuest();

    expect(User::withTrashed()->count())->toBe(0)
        ->and(UserConsent::query()->count())->toBe(0)
        ->and(SocialAccount::query()->count())->toBe(0);

    $event = LoginEvent::query()->where('auth_method', 'google_one_tap')->sole();

    expect($event->failure_reason)->toBe('registration_required')
        ->and($event->successful)->toBeFalse()
        ->and($event->user_id)->toBeNull();
});

it('signs a linked account in through one tap without recording a consent', function (): void {
    $existing = User::factory()->create(['email' => 'one-tap-linked@example.com']);
    SocialAccount::query()->create([
        'user_id' => $existing->getKey(),
        'provider' => 'google',
        'provider_id' => 'one-tap-linked-1',
        'email' => $existing->email,
        'profile' => [],
    ]);

    fakeSignInOnlyOneTapToken('one-tap-linked-1', $existing->email);

    $this->withSession([
        'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
    ])->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', [
            'credential' => 'google-one-tap-id-token',
            'locale' => 'uz',
        ])
        ->assertOk()
        ->assertJsonPath('redirect', '/uz/dashboard');

    $this->assertAuthenticatedAs($existing);

    expect(UserConsent::query()->count())->toBe(0);
});

it('links google to an account matched by email and signs it in without recording a consent', function (): void {
    $existing = User::factory()->create(['email' => 'one-tap-match@example.com', 'registered_via' => 'email']);

    fakeSignInOnlyOneTapToken('one-tap-match-1', $existing->email);

    $this->withSession([
        'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
    ])->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', [
            'credential' => 'google-one-tap-id-token',
            'locale' => 'uz',
        ])
        ->assertOk()
        ->assertJsonPath('redirect', '/uz/dashboard');

    $this->assertAuthenticatedAs($existing);

    expect(User::query()->count())->toBe(1)
        ->and(SocialAccount::query()->where('provider_id', 'one-tap-match-1')->exists())->toBeTrue()
        ->and(UserConsent::query()->count())->toBe(0);
});

/**
 * The sibling path One Tap must not take down with it: the full-redirect button presents every
 * consent document on the Google notice, so it still registers and still records the acceptance.
 */
it('still registers a new account through the full redirect google button', function (): void {
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-redirect-new-1',
            'email' => 'google-redirect-new@example.com',
            'email_verified' => true,
            'name' => 'Redirect Newcomer',
        ]),
    ]);

    $this->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/dashboard');

    $created = User::query()->where('email', 'google-redirect-new@example.com')->sole();
    $consents = UserConsent::query()->where('user_id', $created->getKey())->get();
    $versions = LegalDocuments::consentVersions();

    expect($created->registered_via)->toBe('google')
        ->and($versions)->not->toBeEmpty()
        ->and($consents)->toHaveCount(count($versions))
        ->and($consents->pluck('accepted_via')->unique()->all())->toBe(['google_notice']);

    foreach ($versions as $document => $version) {
        expect($consents->firstWhere('document', $document)?->version)->toBe($version);
    }
});
