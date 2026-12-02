<?php

use App\Models\AuthVerificationCode;
use App\Models\LoginEvent;
use App\Models\User;
use App\Services\Auth\AuthCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

it('rejects a wrong password, stays a guest, and audits the failure against the account', function (): void {
    $user = User::factory()->create([
        'email' => 'wrongpass@example.com',
        'username' => 'wrongpass',
        'password' => Hash::make('correct-password'),
    ]);

    $this->from('/uz/login')
        ->post('/uz/login', [
            'username' => 'wrongpass@example.com',
            'password' => 'not-the-password',
        ])
        ->assertRedirect('/uz/login')
        ->assertSessionHasErrors(['username']);

    $this->assertGuest();

    expect(
        LoginEvent::query()
            ->where('user_id', $user->getKey())
            ->where('successful', false)
            ->where('failure_reason', 'invalid_credentials')
            ->exists()
    )->toBeTrue();
});

it('audits a login attempt for an unknown account without leaking a user id', function (): void {
    $this->from('/uz/login')
        ->post('/uz/login', [
            'username' => 'ghost@example.com',
            'password' => 'whatever-password',
        ])
        ->assertRedirect('/uz/login')
        ->assertSessionHasErrors(['username']);

    $this->assertGuest();

    expect(
        LoginEvent::query()
            ->whereNull('user_id')
            ->where('successful', false)
            ->where('failure_reason', 'invalid_credentials')
            ->whereNull('email')
            ->where('login_identifier_hash', hash('sha256', 'ghost@example.com'))
            ->exists()
    )->toBeTrue();
});

it('hashes an unknown username login identifier without storing it raw', function (): void {
    $this->from('/uz/login')
        ->post('/uz/login', [
            'username' => 'ghost_teacher',
            'password' => 'whatever-password',
        ])
        ->assertRedirect('/uz/login')
        ->assertSessionHasErrors(['username']);

    expect(LoginEvent::query()
        ->whereNull('user_id')
        ->whereNull('email')
        ->where('login_identifier_hash', hash('sha256', 'ghost_teacher'))
        ->where('failure_reason', 'invalid_credentials')
        ->exists())->toBeTrue();
});

it('routes an unverified account to email verification instead of signing it in', function (): void {
    $user = User::factory()->unverified()->create([
        'email' => 'unverified@example.com',
        'username' => 'unverified',
        'password' => Hash::make('secret-password'),
    ]);

    $this->post('/uz/login', [
        'username' => 'unverified@example.com',
        'password' => 'secret-password',
    ])
        ->assertRedirect('/uz/register/verify')
        ->assertSessionHas('auth.pending_verification_user_id', $user->getKey());

    $this->assertGuest();

    expect(
        AuthVerificationCode::query()
            ->where('user_id', $user->getKey())
            ->where('purpose', AuthCodeService::PURPOSE_EMAIL_VERIFICATION)
            ->whereNull('consumed_at')
            ->exists()
    )->toBeTrue();

    expect(
        LoginEvent::query()
            ->where('user_id', $user->getKey())
            ->where('successful', false)
            ->where('failure_reason', 'email_not_verified')
            ->exists()
    )->toBeTrue();
});

it('does not mail a second verification code when an unverified account logs in again within the resend cool-down', function (): void {
    expect(config('cache.default'))->toBe('array');

    $user = User::factory()->unverified()->create([
        'email' => 'cooldown@example.com',
        'username' => 'cooldown_user',
        'password' => Hash::make('secret-password'),
    ]);

    foreach (['verification_code_sent', 'resend_cooldown'] as $status) {
        $this->post('/uz/login', [
            'username' => 'cooldown@example.com',
            'password' => 'secret-password',
        ])
            ->assertRedirect('/uz/register/verify')
            ->assertSessionHas('auth.pending_verification_user_id', $user->getKey())
            ->assertSessionHas('status', __('auth.messages.'.$status));
    }

    $this->assertGuest();

    expect(
        AuthVerificationCode::query()
            ->where('user_id', $user->getKey())
            ->where('purpose', AuthCodeService::PURPOSE_EMAIL_VERIFICATION)
            ->count()
    )->toBe(1);

    expect(
        LoginEvent::query()
            ->where('user_id', $user->getKey())
            ->where('failure_reason', 'email_not_verified')
            ->count()
    )->toBe(2);
});

it('records a successful login event and stamps the last login time', function (): void {
    $user = User::factory()->create([
        'email' => 'success@example.com',
        'username' => 'success_user',
        'password' => Hash::make('secret-password'),
        'last_login_at' => null,
    ]);

    $this->post('/uz/login', [
        'username' => 'success@example.com',
        'password' => 'secret-password',
    ])->assertRedirect('/uz/dashboard');

    $this->assertAuthenticatedAs($user);

    expect(
        LoginEvent::query()
            ->where('user_id', $user->getKey())
            ->where('successful', true)
            ->whereNull('failure_reason')
            ->count()
    )->toBe(1);

    expect($user->fresh()->last_login_at)->not->toBeNull();
});

it('does not let registration mass-assign privileged account flags', function (): void {
    $this->post('/uz/register', [
        'name' => 'Escalation Attempt',
        'username' => 'escalation_user',
        'email' => 'escalation@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
        'privacy_consent' => '1',
        // Attacker-supplied fields that must never be honoured on sign up.
        'is_ban' => '0',
        'is_verified' => '1',
        'email_verified_at' => now()->subYear()->toDateTimeString(),
        'registered_via' => 'google',
    ])->assertRedirect('/uz/register/verify');

    $user = User::query()->where('email', 'escalation@example.com')->firstOrFail();

    expect($user->is_verified)->toBeFalse()
        ->and($user->is_ban)->toBeFalse()
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->registered_via)->toBe('email');
});
