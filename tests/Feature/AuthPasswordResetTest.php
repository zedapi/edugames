<?php

use App\Models\User;
use App\Services\Auth\AuthCodeService;
use App\Services\Security\RecaptchaVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('recovers a password using email only (username is no longer required)', function (): void {
    // Missing email triggers a validation error; supplying only a legacy "username"
    // must not produce a username error since the field was removed.
    $this->from('/uz/forgot-password')
        ->post('/uz/forgot-password', ['username' => 'legacyuser'])
        ->assertSessionHasErrors('email')
        ->assertSessionDoesntHaveErrors('username');
});

function passwordResetGrantSession(User $user, ?int $expiresAt = null, string $nonce = 'test-grant-nonce'): array
{
    return [
        'auth.password_reset_verified_user_id' => $user->id,
        'auth.password_reset_grant' => [
            'nonce' => $nonce,
            'expires_at' => $expiresAt ?? now()->addMinutes(15)->getTimestamp(),
            'account' => hash('sha256', strtolower((string) $user->email).'|'.$user->password),
        ],
    ];
}

it('redirects to the login page (without auto-login) after a self-service reset', function (): void {
    $user = User::factory()->create(['password' => Hash::make('OldPass123')]);

    $this->withSession(passwordResetGrantSession($user))
        ->post('/uz/forgot-password/reset', [
            'password' => 'BrandNew123',
            'password2' => 'BrandNew123',
        ])
        ->assertRedirect('/uz/login');

    // The user is sent to login, not auto-logged-in to the dashboard.
    $this->assertGuest();
    expect(Hash::check('BrandNew123', $user->fresh()->password))->toBeTrue();
});

it('refuses a reset once the verified grant has expired', function (): void {
    $user = User::factory()->create(['password' => Hash::make('OldPass123')]);

    $this->withSession(passwordResetGrantSession($user, now()->subMinute()->getTimestamp()))
        ->post('/uz/forgot-password/reset', [
            'password' => 'BrandNew123',
            'password2' => 'BrandNew123',
        ])
        ->assertRedirect('/uz/forgot-password')
        ->assertSessionHasErrors('password');

    expect(Hash::check('OldPass123', $user->fresh()->password))->toBeTrue();
});

it('refuses a reset without a verified grant even when the session user id is present', function (): void {
    $user = User::factory()->create(['password' => Hash::make('OldPass123')]);

    $this->withSession(['auth.password_reset_verified_user_id' => $user->id])
        ->post('/uz/forgot-password/reset', [
            'password' => 'BrandNew123',
            'password2' => 'BrandNew123',
        ])
        ->assertRedirect('/uz/forgot-password');

    expect(Hash::check('OldPass123', $user->fresh()->password))->toBeTrue();
});

it('rejects a replayed grant nonce after a successful reset', function (): void {
    $user = User::factory()->create(['password' => Hash::make('OldPass123')]);
    $session = passwordResetGrantSession($user, nonce: 'replayed-nonce');

    $this->withSession($session)
        ->post('/uz/forgot-password/reset', [
            'password' => 'BrandNew123',
            'password2' => 'BrandNew123',
        ])
        ->assertRedirect('/uz/login');

    // Re-arming the same nonce (e.g. a hijacked session copy) must fail: the
    // one-time grant was already consumed atomically.
    $this->withSession(passwordResetGrantSession($user->fresh(), nonce: 'replayed-nonce'))
        ->post('/uz/forgot-password/reset', [
            'password' => 'Another456',
            'password2' => 'Another456',
        ])
        ->assertRedirect('/uz/forgot-password');

    expect(Hash::check('BrandNew123', $user->fresh()->password))->toBeTrue()
        ->and(Hash::check('Another456', $user->fresh()->password))->toBeFalse();
});

it('applies a progressive resend cooldown of 1, 3, 5 then 10 minutes', function (): void {
    $user = User::factory()->create();
    $service = app(AuthCodeService::class);
    $purpose = AuthCodeService::PURPOSE_PASSWORD_RESET;
    $key = "auth_resend:{$purpose}:{$user->id}";

    // Never issued -> ready immediately.
    expect($service->secondsUntilResend($user, $purpose))->toBe(0);

    $put = fn (int $count) => Cache::put($key, ['count' => $count, 'at' => now()->timestamp], now()->addMinutes(30));

    $put(1);
    expect($service->secondsUntilResend($user, $purpose))->toBeGreaterThan(55)->toBeLessThanOrEqual(60);

    $put(2);
    expect($service->secondsUntilResend($user, $purpose))->toBeGreaterThan(175)->toBeLessThanOrEqual(180);

    $put(3);
    expect($service->secondsUntilResend($user, $purpose))->toBeGreaterThan(295)->toBeLessThanOrEqual(300);

    $put(6);
    expect($service->secondsUntilResend($user, $purpose))->toBeGreaterThan(595)->toBeLessThanOrEqual(600);
});

it('does not disclose whether an email is registered (no account enumeration)', function (): void {
    $known = User::factory()->create();

    // Known email: neutral redirect to the verify step, no error, a real session.
    $this->from('/uz/forgot-password')
        ->post('/uz/forgot-password', ['email' => $known->email])
        ->assertRedirect('/uz/forgot-password/verify')
        ->assertSessionHas('status', __('auth.messages.password_reset_code_sent'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('auth.password_reset_user_id', $known->id);

    // Unknown email: byte-for-byte identical redirect + message, but only a decoy
    // session (no user id) — the response never reveals that the email is unknown.
    $this->flushSession();
    $this->from('/uz/forgot-password')
        ->post('/uz/forgot-password', ['email' => 'nobody@example.test'])
        ->assertRedirect('/uz/forgot-password/verify')
        ->assertSessionHas('status', __('auth.messages.password_reset_code_sent'))
        ->assertSessionHasNoErrors()
        ->assertSessionMissing('auth.password_reset_user_id')
        ->assertSessionHas('auth.password_reset_decoy');
});

it('treats a decoy verify attempt like a wrong code, never as a session bounce', function (): void {
    // An unknown-email decoy can enter a code but can never become a verified user,
    // so a password reset is impossible and the outcome matches a real wrong code.
    $this->withSession(['auth.password_reset_decoy' => ['count' => 1, 'at' => now()->timestamp]])
        ->from('/uz/forgot-password/verify')
        ->post('/uz/forgot-password/verify', ['code' => '123456'])
        ->assertRedirect('/uz/forgot-password/verify')
        ->assertSessionHasErrors('code')
        ->assertSessionMissing('auth.password_reset_verified_user_id');
});

it('uses the password-reset recaptcha action on forgot-password resend', function (): void {
    config()->set('edugames.recaptcha.enabled', true);

    $this->mock(RecaptchaVerifier::class, function ($mock) {
        $mock->shouldReceive('verify')
            ->once()
            ->with('recaptcha-token', 'auth_password_request', \Mockery::type(\Illuminate\Http\Request::class))
            ->andReturnTrue();
    });

    $this->withSession([
        'auth.password_reset_decoy' => ['count' => 1, 'at' => now()->subMinutes(2)->timestamp],
    ])->post('/uz/forgot-password/resend', [
        'g-recaptcha-response' => 'recaptcha-token',
    ])->assertRedirect();
});

/**
 * QA-03 of `reports/full-audit/2026-09-24-qa-03.md`: without a verified session the update
 * limiter keys on the address the request names, so one caller spending its bucket behind a
 * shared IP leaves a second address from the same IP unthrottled (retro-12).
 */
it('keeps a second address from the same IP out of a spent reset-link bucket', function (): void {
    foreach (range(1, 5) as $attempt) {
        $this->postJson('/uz/forgot-password/reset', [
            'email' => 'first@example.test',
            'password' => 'NewPassword!2026',
            'password_confirmation' => 'NewPassword!2026',
        ]);
    }

    $this->postJson('/uz/forgot-password/reset', [
        'email' => 'first@example.test',
        'password' => 'NewPassword!2026',
        'password_confirmation' => 'NewPassword!2026',
    ])->assertStatus(429);

    $second = $this->postJson('/uz/forgot-password/reset', [
        'email' => 'second@example.test',
        'password' => 'NewPassword!2026',
        'password_confirmation' => 'NewPassword!2026',
    ]);

    expect($second->status())->not->toBe(429);
});
