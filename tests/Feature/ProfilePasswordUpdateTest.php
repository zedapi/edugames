<?php

use App\Models\User;
use App\Support\RecentAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function recentlyAuthenticated(): array
{
    return [RecentAuthentication::SESSION_KEY => now()->timestamp];
}

it('renders the password update controls on the profile page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/profile')
        ->assertOk()
        ->assertSee(__('profile.security_title'))
        ->assertSee(__('profile.password_change_action'))
        ->assertDontSee(__('profile.password_card_summary'))
        ->assertSee('@submit.prevent="updatePassword"', false)
        ->assertSee('autocomplete="username"', false)
        ->assertSee('name="current_password"', false)
        ->assertSee('x-show="passwordModalOpen"', false)
        ->assertSee('@click="openPasswordModal"', false)
        ->assertSee('autocomplete="current-password"', false)
        ->assertSee('autocomplete="new-password"', false);
});

it('updates the password through the profile api and keeps the response localized', function () {
    $user = User::factory()->create([
        'password' => Hash::make('oldpass123'),
        'password_changed_at' => now()->subMonth(),
    ]);

    $this->actingAs($user)
        ->withSession(recentlyAuthenticated())
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'uz']))
        ->putJson('/api/v1/me/profile/password', [
            'current_password' => 'oldpass123',
            'password' => 'newpass123',
            'password2' => 'newpass123',
        ])
        ->assertOk()
        ->assertJsonPath('message', __('profile.password_updated'))
        ->assertJsonPath('data.devices.others', []);

    $freshUser = $user->fresh();

    expect(Hash::check('newpass123', $freshUser->password))->toBeTrue()
        ->and($freshUser->password_changed_at)->not->toBeNull();
});

it('rejects profile password updates when the current password is incorrect', function () {
    $user = User::factory()->create([
        'password' => Hash::make('oldpass123'),
        'password_changed_at' => now()->subMonth(),
    ]);

    $this->actingAs($user)
        ->withSession(recentlyAuthenticated())
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'uz']))
        ->putJson('/api/v1/me/profile/password', [
            'current_password' => 'wrongpass123',
            'password' => 'newpass123',
            'password2' => 'newpass123',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['current_password'])
        ->assertJsonPath('errors.current_password.0.message', __('profile.password_current_invalid'));

    expect(Hash::check('oldpass123', $user->fresh()->password))->toBeTrue();
});

it('accepts the standard password_confirmation field for profile password updates', function () {
    $user = User::factory()->create([
        'password' => Hash::make('oldpass123'),
        'password_changed_at' => now()->subMonth(),
    ]);

    $this->actingAs($user)
        ->withSession(recentlyAuthenticated())
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'uz']))
        ->putJson('/api/v1/me/profile/password', [
            'current_password' => 'oldpass123',
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ])
        ->assertOk()
        ->assertJsonPath('message', __('profile.password_updated'));

    expect(Hash::check('newpass123', $user->fresh()->password))->toBeTrue();
});
