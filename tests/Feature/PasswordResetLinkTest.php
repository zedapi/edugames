<?php

use App\Models\LoginEvent;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

uses(RefreshDatabase::class);

function passwordBroker()
{
    return Password::broker(config('auth.defaults.passwords'));
}

it('resets the password from a valid link, revokes existing sessions, and signs the user in', function (): void {
    $user = User::factory()->create([
        'email' => 'reset-link@example.com',
        'username' => 'reset_link',
        'password' => Hash::make('OldPass123'),
    ]);

    $existingDevice = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'pre-reset-session',
        'device_name' => 'Stale browser',
        'last_used_at' => now()->subHour(),
    ]);

    $token = passwordBroker()->createToken($user);

    $this->post('/uz/forgot-password/reset', [
        'email' => $user->email,
        'token' => $token,
        'password' => 'BrandNew123',
        'password2' => 'BrandNew123',
    ])->assertRedirect('/uz/dashboard');

    $this->assertAuthenticatedAs($user);
    expect(Hash::check('BrandNew123', $user->fresh()->password))->toBeTrue();
    expect($existingDevice->fresh()->revoked_at)->not->toBeNull();
    expect(LoginEvent::query()->where('user_id', $user->getKey())->sole()->auth_method)->toBe('password_reset_link');

    // The single-use token must not be replayable after a successful reset.
    expect(passwordBroker()->tokenExists($user, $token))->toBeFalse();
});

it('rejects an invalid reset token and leaves the password untouched', function (): void {
    $user = User::factory()->create([
        'email' => 'bad-token@example.com',
        'username' => 'bad_token',
        'password' => Hash::make('OldPass123'),
    ]);

    $this->from('/uz/forgot-password/reset')
        ->post('/uz/forgot-password/reset', [
            'email' => $user->email,
            'token' => 'totally-invalid-token',
            'password' => 'BrandNew123',
            'password2' => 'BrandNew123',
        ])
        ->assertRedirect('/uz/forgot-password/reset')
        ->assertSessionHasErrors(['email']);

    $this->assertGuest();
    expect(Hash::check('OldPass123', $user->fresh()->password))->toBeTrue();
});
