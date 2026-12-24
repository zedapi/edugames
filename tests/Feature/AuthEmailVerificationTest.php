<?php

use App\Models\AuthVerificationCode;
use App\Models\LoginEvent;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserKnownDevice;
use App\Services\Auth\AuthCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('verifies email with a valid code, signs the user in, and marks the email verified', function (): void {
    $user = User::factory()->unverified()->create([
        'email' => 'verify-me@example.com',
        'username' => 'verify_me',
    ]);

    AuthVerificationCode::query()->create([
        'user_id' => $user->getKey(),
        'email' => $user->email,
        'purpose' => AuthCodeService::PURPOSE_EMAIL_VERIFICATION,
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(10),
    ]);

    $this->withSession(['auth.pending_verification_user_id' => $user->getKey()])
        ->post('/uz/register/verify', ['code' => '123456'])
        ->assertRedirect('/uz/dashboard')
        ->assertSessionMissing('auth.pending_verification_user_id');

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->email_verified_at)->not->toBeNull()
        ->and(UserDevice::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(UserKnownDevice::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(LoginEvent::query()->where('user_id', $user->getKey())->sole()->auth_method)->toBe('registration')
        ->and(Notification::query()->count())->toBe(0);
});

it('keeps the account unverified and unauthenticated when the code is wrong', function (): void {
    $user = User::factory()->unverified()->create([
        'email' => 'still-unverified@example.com',
        'username' => 'still_unverified',
    ]);

    AuthVerificationCode::query()->create([
        'user_id' => $user->getKey(),
        'email' => $user->email,
        'purpose' => AuthCodeService::PURPOSE_EMAIL_VERIFICATION,
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(10),
    ]);

    $this->withSession(['auth.pending_verification_user_id' => $user->getKey()])
        ->from('/uz/register/verify')
        ->post('/uz/register/verify', ['code' => '000000'])
        ->assertRedirect('/uz/register/verify')
        ->assertSessionHasErrors(['code']);

    $this->assertGuest();
    expect($user->fresh()->email_verified_at)->toBeNull();
});

it('bounces email verification back to registration when there is no pending session', function (): void {
    $this->from('/uz/register/verify')
        ->post('/uz/register/verify', ['code' => '123456'])
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors(['code']);

    $this->assertGuest();
});

it('tells a pending sign-up what to do when its address cannot receive mail', function (bool $viaGoogle, string $messageKey): void {
    $user = User::factory()->unverified()->create(['email' => 'teacher@gamil.com']);

    $this->withSession([
        'auth.pending_verification_user_id' => $user->getKey(),
        'auth.pending_verification_via_google' => $viaGoogle,
    ])->from('/uz/register/verify')
        ->post('/uz/register/verify/resend')
        ->assertRedirect('/uz/register/verify')
        ->assertSessionHasErrors(['email' => __($messageKey)]);

    $page = $this->get('/uz/register/verify')->assertOk();

    if ($viaGoogle) {
        $page->assertSeeInOrder(['role="alert" data-verify-email-error', e(__($messageKey)), 'id="code"'], false)
            ->assertDontSee('id="change-email"', false);
    } else {
        $page->assertSee('id="change-email"', false)
            ->assertDontSee('data-verify-email-error', false);
    }
})->with([
    'google' => [true, 'auth.messages.email_cannot_receive_mail_google'],
    'email' => [false, 'auth.messages.email_cannot_receive_mail'],
]);
