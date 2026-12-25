<?php

use App\Enums\MailSendResult;
use App\Models\AuthVerificationCode;
use App\Models\User;
use App\Services\Auth\AuthCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function makeVerificationCode(User $user, string $plainCode, array $overrides = []): AuthVerificationCode
{
    return AuthVerificationCode::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'email' => $user->email,
        'purpose' => AuthCodeService::PURPOSE_EMAIL_VERIFICATION,
        'code_hash' => Hash::make($plainCode),
        'attempts' => 0,
        'expires_at' => now()->addMinutes(10),
    ], $overrides));
}

it('rejects an expired verification code', function (): void {
    $user = User::factory()->create();
    makeVerificationCode($user, '123456', ['expires_at' => now()->subMinute()]);

    expect(app(AuthCodeService::class)->consume($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, '123456'))
        ->toBeFalse();
});

it('consumes a valid code once and refuses to replay it', function (): void {
    $user = User::factory()->create();
    $record = makeVerificationCode($user, '654321');
    $service = app(AuthCodeService::class);

    expect($service->consume($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, '654321'))->toBeTrue();
    expect($record->fresh()->consumed_at)->not->toBeNull();

    // A consumed code can never be used again.
    expect($service->consume($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, '654321'))->toBeFalse();
});

it('counts a wrong code as a failed attempt but still accepts the correct one', function (): void {
    $user = User::factory()->create();
    $record = makeVerificationCode($user, '111222');
    $service = app(AuthCodeService::class);

    expect($service->consume($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, '000000'))->toBeFalse();
    expect($record->fresh()->attempts)->toBe(1);
    expect($record->fresh()->consumed_at)->toBeNull();

    expect($service->consume($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, '111222'))->toBeTrue();
    expect($record->fresh()->consumed_at)->not->toBeNull();
});

it('locks a code after the maximum attempts even when the correct code is finally supplied', function (): void {
    config()->set('edugames.auth.verification_code_max_attempts', 3);

    $user = User::factory()->create();
    $record = makeVerificationCode($user, '999888', ['attempts' => 3]);

    expect(app(AuthCodeService::class)->consume($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, '999888'))
        ->toBeFalse();
    expect($record->fresh()->consumed_at)->toBeNull();
});

it('invalidates the previous unconsumed code when a new one is issued for the same purpose', function (): void {
    $user = User::factory()->create();
    $service = app(AuthCodeService::class);

    expect($service->issue($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION))->toBe(MailSendResult::Sent);
    expect($service->issue($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION))->toBe(MailSendResult::Sent);

    $codes = AuthVerificationCode::query()
        ->where('user_id', $user->getKey())
        ->where('purpose', AuthCodeService::PURPOSE_EMAIL_VERIFICATION)
        ->get();

    expect($codes)->toHaveCount(2);
    expect($codes->whereNull('consumed_at'))->toHaveCount(1);
});

it('does not consume a code issued for a different purpose', function (): void {
    $user = User::factory()->create();
    $record = makeVerificationCode($user, '445566', [
        'purpose' => AuthCodeService::PURPOSE_PASSWORD_RESET,
    ]);

    expect(app(AuthCodeService::class)->consume($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, '445566'))
        ->toBeFalse();
    expect($record->fresh()->consumed_at)->toBeNull();
});

it('treats a code sent to a different address as no usable code', function (): void {
    $user = User::factory()->create();
    $record = makeVerificationCode($user, '246810', ['email' => 'teacher@gmail.com']);
    $service = app(AuthCodeService::class);

    AuthVerificationCode::retrieved(function (AuthVerificationCode $found): void {
        $found->setRawAttributes(['email' => 'teacher@gmáil.com'] + $found->getAttributes(), true);
    });
    Hash::shouldReceive('check')->once()->with('246810', 'stand-in-hash')->andReturnFalse();

    expect($service->consume($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, '246810', 'teacher@gmail.com', 'stand-in-hash'))
        ->toBeFalse();

    $stored = AuthVerificationCode::query()->toBase()->find($record->getKey());

    expect((int) $stored->attempts)->toBe(0)
        ->and($stored->consumed_at)->toBeNull();
});

it('consumes a code for the same address and for a caller that names none', function (?string $email): void {
    $user = User::factory()->create();
    makeVerificationCode($user, '135790', ['email' => 'ánna@example.com']);

    expect(app(AuthCodeService::class)->consume($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, '135790', $email))
        ->toBeTrue();
})->with(['same address' => 'ánna@example.com', 'no address' => null, 'empty address' => '']);
