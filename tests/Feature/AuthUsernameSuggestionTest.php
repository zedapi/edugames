<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function usernameAvailabilityHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/profile',
    ];
}

it('suggests a unique username from the provided email source', function () {
    User::factory()->create([
        'username' => 'qobilbek0611',
    ]);

    $this->getJson('/api/v1/auth/username-suggestion?email=qobilbek0611@gmail.com')
        ->assertOk()
        ->assertJsonPath('data.username', 'qobilbek0611_2');
});

it('falls back to an ed plus five digit username when the source is unusable', function () {
    $response = $this->getJson('/api/v1/auth/username-suggestion?email=%21%21%21@example.com')
        ->assertOk();

    expect($response->json('data.username'))
        ->toMatch('/^ed\d{5}$/');
});

it('rejects usernames that start with a number during registration', function () {
    $this->from('/uz/register')
        ->post('/uz/register', [
            'name' => 'Number Start',
            'username' => '1teacher',
            'email' => 'number-start@example.com',
            'password' => 'secret123',
            'password2' => 'secret123',
            'privacy_consent' => '1',
        ])
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors([
            'username' => trans('auth.validation.username_format', [], 'uz'),
        ]);
});

it('rejects usernames that start with a number on profile updates', function () {
    $user = User::factory()->create([
        'locale' => 'uz',
        'username' => 'teacher_user',
    ]);

    $this->actingAs($user)
        ->withHeaders(usernameAvailabilityHeaders())
        ->patchJson('/api/v1/me/profile', [
            'name' => 'Teacher User',
            'username' => '9teacher',
            'country_id' => null,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['username'])
        ->assertJsonPath('errors.username.0.message', trans('auth.validation.username_format', [], 'uz'));
});

it('rejects reserved usernames during registration and profile updates', function () {
    $reservedMessage = trans('auth.validation.username_reserved', [], 'uz');

    $this->from('/uz/register')
        ->post('/uz/register', [
            'name' => 'Reserved User',
            'username' => 'admin',
            'email' => 'reserved-register@example.com',
            'password' => 'secret123',
            'password2' => 'secret123',
            'privacy_consent' => '1',
        ])
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors([
            'username' => $reservedMessage,
        ]);

    $user = User::factory()->create([
        'locale' => 'uz',
        'username' => 'teacher_user',
    ]);

    $this->actingAs($user)
        ->withHeaders(usernameAvailabilityHeaders())
        ->patchJson('/api/v1/me/profile', [
            'name' => 'Teacher User',
            'username' => 'dashboard',
            'country_id' => null,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['username'])
        ->assertJsonPath('errors.username.0.message', $reservedMessage);

    $this->actingAs($user)
        ->withHeaders(usernameAvailabilityHeaders())
        ->postJson('/api/v1/me/profile/username-availability', ['username' => 'dashboard'])
        ->assertOk()
        ->assertJsonPath('data.available', false)
        ->assertJsonPath('data.reason', 'reserved')
        ->assertJsonPath('data.username', 'dashboard');
});

it('checks username availability for authenticated profile edits with self ignored', function () {
    User::factory()->create([
        'username' => 'band_username',
    ]);
    User::factory()->create([
        'username' => 'band_username_2',
    ]);

    $user = User::factory()->create([
        'username' => 'current_username',
    ]);

    $this->actingAs($user)
        ->withHeaders(usernameAvailabilityHeaders())
        ->postJson('/api/v1/me/profile/username-availability', ['username' => 'current_username'])
        ->assertOk()
        ->assertJsonPath('data.available', true)
        ->assertJsonPath('data.username', 'current_username');

    $this->actingAs($user)
        ->withHeaders(usernameAvailabilityHeaders())
        ->postJson('/api/v1/me/profile/username-availability', ['username' => 'band_username'])
        ->assertOk()
        ->assertJsonPath('data.available', false)
        ->assertJsonPath('data.username', 'band_username')
        ->assertJsonCount(3, 'data.suggestions');

    $suggestions = $this->actingAs($user)
        ->withHeaders(usernameAvailabilityHeaders())
        ->postJson('/api/v1/me/profile/username-availability', ['username' => 'band_username'])
        ->json('data.suggestions');

    expect($suggestions)->toContain('band_username_edu');
    expect($suggestions)->not->toContain('band_username');
    expect($suggestions)->not->toContain('band_username_2');
});

it('rejects direct username availability requests without the trusted browser headers', function () {
    $user = User::factory()->create([
        'username' => 'current_username',
    ]);

    $this->actingAs($user)
        ->postJson('/api/v1/me/profile/username-availability', ['username' => 'current_username'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'browser_context_required');
});

it('rejects the legacy click alias username shape during registration', function () {
    $this->from('/uz/register')
        ->post('/uz/register', [
            'name' => 'Alias Squatter',
            'username' => 'u113',
            'email' => 'alias-squatter@example.com',
            'password' => 'secret123',
            'password2' => 'secret123',
            'privacy_consent' => '1',
        ])
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors([
            'username' => trans('auth.validation.username_reserved', [], 'uz'),
        ]);

    expect(User::query()->where('username', 'u113')->exists())->toBeFalse();
});

it('rejects the legacy click alias username shape on profile updates', function () {
    $user = User::factory()->create([
        'locale' => 'uz',
        'username' => 'teacher_user',
    ]);

    $this->actingAs($user)
        ->withHeaders(usernameAvailabilityHeaders())
        ->patchJson('/api/v1/me/profile', [
            'name' => 'Teacher User',
            'username' => 'U113',
            'country_id' => null,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['username'])
        ->assertJsonPath('errors.username.0.message', trans('auth.validation.username_reserved', [], 'uz'));

    $this->actingAs($user)
        ->withHeaders(usernameAvailabilityHeaders())
        ->postJson('/api/v1/me/profile/username-availability', ['username' => 'u113'])
        ->assertOk()
        ->assertJsonPath('data.available', false)
        ->assertJsonPath('data.reason', 'reserved');
});

it('lets an existing legacy alias holder keep saving their profile', function () {
    $user = User::factory()->create([
        'locale' => 'uz',
        'username' => 'u113',
    ]);

    $this->actingAs($user)
        ->withHeaders(usernameAvailabilityHeaders())
        ->patchJson('/api/v1/me/profile', [
            'name' => 'Grandfathered User',
            'username' => 'u113',
            'country_id' => null,
        ])
        ->assertOk();

    expect($user->refresh()->name)->toBe('Grandfathered User');
});
