<?php

use App\Models\User;
use App\Support\RecentAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
});

function passwordChallengeGoogleUser(): User
{
    $user = User::factory()->create([
        'registered_via' => 'google',
        'password_changed_at' => null,
    ]);

    $user->socialAccounts()->create([
        'provider' => 'google',
        'provider_id' => 'google-password-owner',
        'email' => $user->email,
    ]);

    return $user;
}

it('refuses a first password on a Google-only account without recent authentication', function (): void {
    $user = passwordChallengeGoogleUser();

    $this->actingAs($user)
        ->putJson('/api/v1/me/profile/password', [
            'current_password' => null,
            'password' => 'TakeoverPass!2026',
            'password2' => 'TakeoverPass!2026',
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'recent_auth_required');

    expect(User::query()->whereKey($user->getKey())->value('password_changed_at'))->toBeNull();
});

it('allows the owner to set the password once authentication is recent', function (): void {
    $user = passwordChallengeGoogleUser();

    $this->actingAs($user);
    $this->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp]);

    $this->putJson('/api/v1/me/profile/password', [
        'current_password' => null,
        'password' => 'OwnerPass!2026',
        'password2' => 'OwnerPass!2026',
    ])->assertOk();

    $user->refresh();

    expect($user->password_changed_at)->not->toBeNull()
        ->and(Hash::check('OwnerPass!2026', $user->password))->toBeTrue();
});

it('still refuses a password change on a password account without recent authentication', function (): void {
    $user = User::factory()->create([
        'registered_via' => 'email',
        'password' => Hash::make('CurrentPass!2026'),
        'password_changed_at' => now()->subYear(),
    ]);

    $this->actingAs($user)
        ->putJson('/api/v1/me/profile/password', [
            'current_password' => 'CurrentPass!2026',
            'password' => 'NextPass!2026',
            'password2' => 'NextPass!2026',
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'recent_auth_required');
});
