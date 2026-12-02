<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('updates authenticated user locale preference', function () {
    $user = User::factory()->create(['locale' => 'uz']);

    $response = $this
        ->actingAs($user)
        ->withHeaders(browserApiHeaders())
        ->patchJson('/api/v1/me/locale', ['locale' => 'ru']);

    $response
        ->assertOk()
        ->assertHeader('Content-Language', 'ru')
        ->assertCookie('locale', 'ru')
        ->assertJsonPath('data.locale', 'ru');

    $user = $user->fresh();

    expect($user->locale)->toBe('ru');
});

it('rejects unsupported locale preferences', function () {
    $user = User::factory()->create(['locale' => 'uz']);

    $this
        ->actingAs($user)
        ->withHeaders(browserApiHeaders())
        ->patchJson('/api/v1/me/locale', ['locale' => 'it'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['locale']);

    expect($user->fresh()->locale)->toBe('uz');
});

it('rejects a locale update that does not come from a trusted browser request', function () {
    $user = User::factory()->create(['locale' => 'uz']);

    $this
        ->actingAs($user)
        ->patchJson('/api/v1/me/locale', ['locale' => 'ru'])
        ->assertForbidden();

    expect($user->fresh()->locale)->toBe('uz');
});

it('stores a guest locale preference in a cookie', function () {
    $this
        ->withHeaders(browserApiHeaders())
        ->patchJson('/api/v1/locale', ['locale' => 'ru'])
        ->assertOk()
        ->assertCookie('locale', 'ru')
        ->assertJsonPath('data.locale', 'ru');
});

it('rejects an unsupported guest locale preference', function () {
    $this
        ->withHeaders(browserApiHeaders())
        ->patchJson('/api/v1/locale', ['locale' => 'it'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['locale']);
});

it('rejects a guest locale preference that does not come from a trusted browser request', function () {
    $this
        ->patchJson('/api/v1/locale', ['locale' => 'ru'])
        ->assertForbidden();
});

it('refuses a non-string guest locale with a validation error, not a server error', function () {
    $this
        ->withHeaders(browserApiHeaders())
        ->patchJson('/api/v1/locale', ['locale' => ['ru']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['locale']);
});
