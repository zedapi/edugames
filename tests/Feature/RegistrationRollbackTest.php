<?php

use App\Enums\MailSendResult;
use App\Models\AuthVerificationCode;
use App\Models\User;
use App\Services\Auth\AuthCodeMailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

function registrationPayload(): array
{
    return [
        'name' => 'Rollback Owner',
        'username' => 'rollback_owner',
        'email' => 'rollback-owner@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
        'privacy_consent' => '1',
    ];
}

it('keeps the account and its address when the verification mail cannot be sent', function (): void {
    $this->mock(AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->once()
        ->andReturn(MailSendResult::Failed);

    $this->post('/uz/register', registrationPayload())
        ->assertRedirect('/uz/register/verify')
        ->assertSessionHasErrors('code');

    expect(User::query()->where('email', 'rollback-owner@example.com')->whereNull('email_verified_at')->exists())->toBeTrue();
});

it('lets the owner get a code from the verify page after a mail failure', function (): void {
    $this->mock(AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->twice()
        ->andReturnValues([MailSendResult::Failed, MailSendResult::Sent]);

    $this->post('/uz/register', registrationPayload())
        ->assertSessionHasErrors('code');

    $this->from('/uz/register/verify')->post('/uz/register/verify/resend')
        ->assertRedirect('/uz/register/verify')
        ->assertSessionHasNoErrors();

    expect(User::query()->where('email', 'rollback-owner@example.com')->count())->toBe(1);
});

it('keeps the delivered code usable when a resend fails', function (): void {
    $user = User::factory()->unverified()->create([
        'email' => 'resend-owner@example.com',
        'username' => 'resend_owner',
    ]);

    AuthVerificationCode::query()->create([
        'user_id' => $user->getKey(),
        'email' => $user->email,
        'purpose' => 'email_verification',
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(10),
    ]);

    $this->mock(AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->once()
        ->andReturn(MailSendResult::Failed);

    expect(app(App\Services\Auth\AuthCodeService::class)->issue($user, 'email_verification'))->toBe(MailSendResult::Failed);

    $delivered = AuthVerificationCode::query()
        ->where('user_id', $user->getKey())
        ->whereNull('consumed_at')
        ->get();

    expect($delivered)->toHaveCount(1)
        ->and(Hash::check('123456', (string) $delivered->first()->code_hash))->toBeTrue();
});
