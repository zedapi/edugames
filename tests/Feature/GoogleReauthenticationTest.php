<?php

use App\Models\User;
use App\Support\RecentAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function googleOnlyUser(string $providerId = 'google-owner-1'): User
{
    $user = User::factory()->create([
        'registered_via' => 'google',
        'password_changed_at' => null,
    ]);

    $user->socialAccounts()->create([
        'provider' => 'google',
        'provider_id' => $providerId,
        'email' => $user->email,
    ]);

    return $user;
}

function fakeGoogleProfile(string $providerId, string $email): void
{
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => $providerId,
            'email' => $email,
            'email_verified' => true,
            'name' => 'Google Owner',
        ]),
    ]);
}

it('offers Google re-authentication instead of a password challenge to password-less accounts', function (): void {
    $user = googleOnlyUser();

    $response = $this->actingAs($user)
        ->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
        ->deleteJson('/api/v1/me/devices');

    $response->assertStatus(403)
        ->assertJsonPath('code', 'recent_auth_required')
        ->assertJsonPath('data.password_confirmation_available', false);

    expect((string) $response->json('data.confirm_url'))->toContain('action=reauth');
});

it('stamps recent authentication when the linked Google account confirms', function (): void {
    $user = googleOnlyUser('google-owner-7');
    fakeGoogleProfile('google-owner-7', $user->email);

    $this->actingAs($user)
        ->withCookie('locale', 'uz')
        ->withSession([
            'auth.google_state' => 'reauth-state',
            'auth.google_action' => 'reauth',
            'auth.google_reauth_user_id' => $user->getKey(),
            'auth.google_reauth_intended' => '/uz/profile#sessions',
        ])
        ->get('/auth/google/callback?state=reauth-state&code=google-code')
        ->assertRedirect('/uz/profile#sessions')
        ->assertSessionHas(RecentAuthentication::SESSION_KEY)
        ->assertSessionHas('recent_auth_confirmed', true);
});

it('refuses to stamp recent authentication for a different Google identity', function (): void {
    $user = googleOnlyUser('google-owner-9');
    fakeGoogleProfile('google-attacker-1', 'attacker@example.com');

    $this->actingAs($user)
        ->withCookie('locale', 'uz')
        ->withSession([
            'auth.google_state' => 'reauth-state',
            'auth.google_action' => 'reauth',
            'auth.google_reauth_user_id' => $user->getKey(),
            'auth.google_reauth_intended' => '/uz/profile#sessions',
        ])
        ->get('/auth/google/callback?state=reauth-state&code=google-code')
        ->assertRedirect('/uz/profile')
        ->assertSessionMissing(RecentAuthentication::SESSION_KEY)
        ->assertSessionMissing('recent_auth_confirmed');
});

it('refuses to stamp recent authentication for a session the flow was not started from', function (): void {
    $owner = googleOnlyUser('google-owner-11');
    $other = googleOnlyUser('google-owner-12');
    fakeGoogleProfile('google-owner-12', $other->email);

    $this->actingAs($other)
        ->withCookie('locale', 'uz')
        ->withSession([
            'auth.google_state' => 'reauth-state',
            'auth.google_action' => 'reauth',
            'auth.google_reauth_user_id' => $owner->getKey(),
            'auth.google_reauth_intended' => '/uz/profile#sessions',
        ])
        ->get('/auth/google/callback?state=reauth-state&code=google-code')
        ->assertRedirect('/uz/profile')
        ->assertSessionMissing(RecentAuthentication::SESSION_KEY);
});

function startGoogleReauth(User $user, string $candidate): void
{
    config([
        'edugames.google.client_id' => 'test-google-client-id',
        'edugames.google.redirect_uri' => 'http://localhost/auth/google/callback',
    ]);

    test()->actingAs($user)
        ->withCookie('locale', 'uz')
        ->get('/auth/google/redirect?action=reauth&return='.urlencode($candidate));
}

it('keeps the re-authentication return path on this origin', function (string $candidate): void {
    startGoogleReauth(googleOnlyUser('google-owner-13'), $candidate);

    expect(session('auth.google_reauth_intended'))->toBe('/uz/profile');
})->with([
    'absolute url' => 'https://evil.example/steal',
    'scheme-relative url' => '//evil.example/steal',
    'backslash authority' => '/\\evil.example',
    'leading backslash' => '\\/evil.example',
    'backslash inside the path' => '/uz/profile\\@evil.example',
    'embedded tab' => "/\t/evil.example",
    'embedded newline' => "/\n/evil.example",
    'embedded carriage return' => "/\r/evil.example",
    'null byte' => "/uz/profile\0",
]);

it('accepts a same-origin re-authentication return path', function (): void {
    startGoogleReauth(googleOnlyUser('google-owner-15'), '/uz/profile#sessions');

    expect(session('auth.google_reauth_intended'))->toBe('/uz/profile#sessions');
});
