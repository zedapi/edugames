<?php

// Former cases of this file -> what covers them now:
// 1 sign-in only while flag off -> GoogleOneTapSignInOnlyTest (criterion 7)
// 2 registers after all three documents -> GoogleOneTapDirectRegistrationTest (criteria 1, 2)
// 3 replayed/expired/foreign claim -> deleted: claim hand-off
// 4 second submit under identity lock -> deleted: claim hand-off lock
// 5 linked meanwhile -> kept below
// 6 create path refuses -> GoogleOneTapDirectRegistrationTest (criteria 8, 9, 11 soft-deleted owner)
// 7 document links on consent sheet -> AuthLoginTest (criterion 13)
// 8 stale used claim -> deleted: claim hand-off
// 9 malformed claim -> deleted: claim input
// 10 claim issued before flag off -> deleted: claim hand-off
// 11 verified local e-mail link -> kept below
// 12 banned account -> kept below
// 13 fixed session id -> deleted: two-request session hand-off
// GoogleIdentityMismatchTest completion-step case -> GoogleIdentityMismatchTest:181
// Removed interstitial: GET 404; POST 405 because of the GET /{path} catch-all

use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

function fakeOneTapRegistrationToken(string $providerId, string $email): void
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
            'name' => 'One Tap Newcomer',
            'nonce' => 'one-tap-nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ], 200),
    ]);
}

function postOneTapRegistration(object $test): Illuminate\Testing\TestResponse
{
    return $test->withSession([
        'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
    ])->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', [
            'credential' => 'google-one-tap-id-token',
            'locale' => 'uz',
        ]);
}

it('signs in instead of creating a second account when the identity was linked meanwhile', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-4', 'newcomer4@example.com');

    $existing = User::factory()->create(['email' => 'newcomer4@example.com']);
    SocialAccount::query()->create([
        'user_id' => $existing->getKey(),
        'provider' => 'google',
        'provider_id' => 'one-tap-new-4',
        'email' => 'newcomer4@example.com',
    ]);

    postOneTapRegistration($this)->assertOk();

    $this->assertAuthenticatedAs($existing);
    expect(User::query()->count())->toBe(1)
        ->and(UserConsent::query()->where('accepted_via', 'google_one_tap')->count())->toBe(0);
});

it('links a verified local account with the same e-mail by the existing rules', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-10', 'newcomer10@example.com');

    $local = User::factory()->create(['email' => 'newcomer10@example.com', 'email_verified_at' => now()]);

    postOneTapRegistration($this)->assertOk();

    $this->assertAuthenticatedAs($local);
    expect(User::query()->count())->toBe(1)
        ->and(SocialAccount::query()->where('provider_id', 'one-tap-new-10')->value('user_id'))->toBe($local->getKey());
});

it('does not sign a banned account in through one tap registration', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-11', 'newcomer11@example.com');

    $banned = User::factory()->create(['email' => 'newcomer11@example.com', 'email_verified_at' => now()]);
    $banned->forceFill(['is_ban' => true])->save();

    postOneTapRegistration($this)
        ->assertUnprocessable()
        ->assertJsonPath('errors.google.0.message', __('auth.messages.account_banned'));

    $this->assertGuest();
});

it('serves nothing on either method of the removed interstitial', function (string $method, int $status): void {
    config()->set('edugames.google.one_tap_registration', true);

    $this->call($method, '/uz/register/google-one-tap')->assertStatus($status);
})->with([['GET', 404], ['POST', 405]]);
