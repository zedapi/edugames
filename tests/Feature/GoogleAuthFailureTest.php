<?php

use App\Models\LoginEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('rejects a callback whose state does not match the session and keeps the visitor a guest', function () {
    Http::preventStrayRequests();

    $this->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=tampered&code=google-code')
        ->assertRedirect('/uz/login')
        ->assertSessionHasErrors('google');

    $this->assertGuest();

    expect(LoginEvent::query()
        ->whereNull('user_id')
        ->where('auth_method', 'google_oauth')
        ->where('failure_reason', 'google_state_invalid')
        ->count())->toBe(1);
});

it('treats a cancelled google consent as a neutral notice, not an error', function () {
    Http::preventStrayRequests();

    $this->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&error=access_denied')
        ->assertRedirect('/uz/login')
        ->assertSessionHasNoErrors()
        ->assertSessionHas('info');

    $this->assertGuest();

    expect(LoginEvent::query()
        ->where('auth_method', 'google_oauth')
        ->where('failure_reason', 'google_access_denied')
        ->count())->toBe(1);
});

it('blocks a banned user from completing google sign-in', function () {
    Storage::fake('local');

    $user = User::factory()->create([
        'email' => 'teacher.banned@example.com',
        'registered_via' => 'email',
        'email_verified_at' => now(),
        'is_ban' => true,
    ]);

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-banned-1',
            'email' => 'teacher.banned@example.com',
            'email_verified' => true,
            'name' => 'Banned Teacher',
        ]),
    ]);

    $this->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/login')
        ->assertSessionHasErrors('google');

    $this->assertGuest();

    expect($user->fresh()->is_ban)->toBeTrue();
});

it('audits an invalid google one tap token without storing the credential', function (): void {
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    Http::fake([
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([], 400),
    ]);

    $this->postJson('/auth/google/one-tap', [
        'credential' => 'invalid-google-credential',
        'locale' => 'uz',
    ])->assertUnprocessable();

    $event = LoginEvent::query()
        ->where('auth_method', 'google_one_tap')
        ->where('failure_reason', 'google_token_invalid')
        ->sole();

    expect($event->user_id)->toBeNull()
        ->and($event->email)->toBeNull()
        ->and($event->login_identifier_hash)->toBeNull();
});
