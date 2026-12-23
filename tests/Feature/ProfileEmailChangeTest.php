<?php

use App\Enums\MailSendResult;
use App\Mail\Auth\EmailRebindAlertMail;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Services\Auth\AuthCodeService;
use App\Services\Mail\Auth\EmailRebindAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

function eligibleEmailChangeUser(): User
{
    return User::factory()->create([
        'email' => 'current@example.com',
        'created_at' => now()->subDays(30),
        'email_verified_at' => now()->subDays(30),
    ]);
}

it('allows resending the verification code to the pending email change address', function () {
    $user = eligibleEmailChangeUser();

    $this->mock(AuthCodeService::class, function ($mock) {
        $mock->shouldReceive('issueToRecipient')->once()->andReturn(MailSendResult::Sent);
    });

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->withSession([
            'profile.email_change' => [
                'email' => 'pending@example.com',
                'expires_at' => now()->addMinutes(15)->timestamp,
            ],
        ])
        ->postJson('/api/v1/me/profile/email-change', [
            'email' => 'pending@example.com',
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('code', 'email_change_verification_sent')
        ->assertJsonPath('message_key', 'profile.email_code_sent')
        ->assertJsonPath('data.email_change.status', 'pending_verification')
        ->assertJsonPath('data.email_change.pending_email', 'pending@example.com')
        ->assertJsonPath('data.email_change.remaining_days', 0)
        ->assertJsonMissingPath('data.pendingEmail')
        ->assertJsonMissingPath('data.emailChange')
        ->assertJsonMissingPath('data.profile')
        ->assertSessionHas('profile.email_change.email', 'pending@example.com');
});

it('allows replacing the pending email change address before verification', function () {
    $user = eligibleEmailChangeUser();

    $this->mock(AuthCodeService::class, function ($mock) {
        $mock->shouldReceive('issueToRecipient')->once()->andReturn(MailSendResult::Sent);
    });

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->withSession([
            'profile.email_change' => [
                'email' => 'pending@example.com',
                'expires_at' => now()->addMinutes(15)->timestamp,
            ],
        ])
        ->postJson('/api/v1/me/profile/email-change', [
            'email' => 'changed@example.com',
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.email_change.status', 'pending_verification')
        ->assertJsonPath('data.email_change.pending_email', 'changed@example.com')
        ->assertJsonMissingPath('data.pendingEmail')
        ->assertJsonMissingPath('data.emailChange')
        ->assertJsonMissingPath('data.profile')
        ->assertSessionHas('profile.email_change.email', 'changed@example.com');
});

it('returns a gone response when the email change session is missing', function () {
    $user = eligibleEmailChangeUser();

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/me/profile/email-change/verify', [
            'code' => '123456',
        ])
        ->assertGone()
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'email_change_session_expired')
        ->assertJsonPath('message_key', 'profile.email_change_session_expired');
});

it('returns a validation error when the verification code is invalid', function () {
    $user = eligibleEmailChangeUser();

    $this->mock(AuthCodeService::class, function ($mock) {
        $mock->shouldReceive('consume')->once()->andReturnFalse();
    });

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->withSession([
            'profile.email_change' => [
                'email' => 'pending@example.com',
                'expires_at' => now()->addMinutes(15)->timestamp,
            ],
        ])
        ->postJson('/api/v1/me/profile/email-change/verify', [
            'code' => '123456',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'invalid_or_expired_code')
        ->assertJsonPath('message', __('auth.messages.invalid_or_expired_code'));
});

it('verifies the pending email and returns a minimal email change payload', function () {
    $user = eligibleEmailChangeUser();

    $this->mock(AuthCodeService::class, function ($mock) {
        $mock->shouldReceive('voidRecovery');
        $mock->shouldReceive('consume')->once()->andReturnTrue();
    });

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->withSession([
            'profile.email_change' => [
                'email' => 'verified@example.com',
                'expires_at' => now()->addMinutes(15)->timestamp,
            ],
        ])
        ->postJson('/api/v1/me/profile/email-change/verify', [
            'code' => '123456',
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('code', 'email_change_verified')
        ->assertJsonPath('message_key', 'profile.email_updated')
        ->assertJsonPath('data.email_change.status', 'verified')
        ->assertJsonPath('data.email_change.email', 'verified@example.com')
        ->assertJsonPath('data.email_change.remaining_days', 14)
        ->assertJsonMissingPath('data.email')
        ->assertJsonMissingPath('data.emailChange')
        ->assertJsonMissingPath('data.profile')
        ->assertSessionMissing('profile.email_change');

    expect($user->fresh()->email)->toBe('verified@example.com');
});

it('alerts the previous address once and masks the new one when the account email is rebound', function () {
    Mail::fake();

    $user = eligibleEmailChangeUser();

    $this->mock(AuthCodeService::class, function ($mock) {
        $mock->shouldReceive('voidRecovery');
        $mock->shouldReceive('consume')->once()->andReturnTrue();
    });

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->withSession([
            'profile.email_change' => [
                'email' => 'verified@example.com',
                'expires_at' => now()->addMinutes(15)->timestamp,
            ],
        ])
        ->postJson('/api/v1/me/profile/email-change/verify', [
            'code' => '123456',
        ])
        ->assertOk();

    Mail::assertQueuedCount(1);
    Mail::assertQueued(EmailRebindAlertMail::class, function (EmailRebindAlertMail $mail): bool {
        $rendered = $mail->render();

        return $mail->hasTo('current@example.com')
            && $mail->maskedEmail === 'v***@example.com'
            && str_contains($rendered, 'v***@example.com')
            && ! str_contains($rendered, 'verified@example.com');
    });

    $recipient = NotificationRecipient::query()->where('user_id', $user->getKey())->sole();

    expect($recipient->notification->message_key)->toBe('notifications.account.email_changed_message')
        ->and($recipient->notification->sender_type)->toBe(Notification::SENDER_TYPE_SYSTEM)
        ->and($recipient->notification->sender_id)->toBeNull()
        ->and($recipient->notification->params['email'])->toBe('v***@example.com')
        ->and($recipient->notification->message)->not->toContain('verified@example.com');
});

it('keeps a Unicode address mask valid when raising an email rebind alert', function () {
    Mail::fake();
    $user = eligibleEmailChangeUser();

    app(EmailRebindAlertService::class)->alertPreviousAddress(
        $user,
        'current@example.com',
        'ü@example.com',
    );

    Mail::assertQueued(EmailRebindAlertMail::class, function (EmailRebindAlertMail $mail): bool {
        return $mail->maskedEmail === 'ü***@example.com'
            && mb_check_encoding($mail->maskedEmail, 'UTF-8');
    });

    expect(NotificationRecipient::query()->sole()->notification->params['email'])
        ->toBe('ü***@example.com');
});

it('still rebinds the account email when the alert mail cannot be queued', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('transport down'));

    $user = eligibleEmailChangeUser();

    $this->mock(AuthCodeService::class, function ($mock) {
        $mock->shouldReceive('voidRecovery');
        $mock->shouldReceive('consume')->once()->andReturnTrue();
    });

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->withSession([
            'profile.email_change' => [
                'email' => 'verified@example.com',
                'expires_at' => now()->addMinutes(15)->timestamp,
            ],
        ])
        ->postJson('/api/v1/me/profile/email-change/verify', [
            'code' => '123456',
        ])
        ->assertOk()
        ->assertJsonPath('code', 'email_change_verified');

    expect($user->fresh()->email)->toBe('verified@example.com');
});

it('returns retry_after metadata when the email change request is rate limited', function () {
    $user = eligibleEmailChangeUser();

    $this->mock(AuthCodeService::class, function ($mock) {
        $mock->shouldReceive('issueToRecipient')->times(3)->andReturn(MailSendResult::Sent);
    });

    actingAsRecently($this, $user)->withHeaders(trustedBrowserApiHeaders());

    foreach (range(1, 3) as $attempt) {
        $this->postJson('/api/v1/me/profile/email-change', [
            'email' => "pending{$attempt}@example.com",
        ])->assertOk();
    }

    $response = $this->postJson('/api/v1/me/profile/email-change', [
        'email' => 'pending4@example.com',
    ]);

    $response
        ->assertStatus(429)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'too_many_attempts');

    expect($response->json('retry_after'))->toBeGreaterThan(0);
});

it('standardizes validation errors for invalid email change requests', function () {
    $user = eligibleEmailChangeUser();

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/me/profile/email-change', [
            'email' => 'not-an-email',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('message_key', 'validation.failed')
        ->assertJsonPath('errors.email.0.code', 'email')
        ->assertJsonValidationErrors(['email']);
});

it('refuses to rebind the account address from a session that has not recently authenticated', function (): void {
    $user = User::factory()->create([
        'email' => 'owner@example.com',
        'password_changed_at' => now(),
    ]);

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/me/profile/email-change', ['email' => 'attacker@example.com'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'recent_auth_required');

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/me/profile/email-change/verify', ['code' => '123456'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'recent_auth_required');

    expect($user->fresh()->email)->toBe('owner@example.com');
});
