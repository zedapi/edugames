<?php

use App\Models\AuthVerificationCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function makePrunableVerificationCode(User $user, Carbon $expiresAt): AuthVerificationCode
{
    return AuthVerificationCode::query()->create([
        'user_id' => $user->getKey(),
        'email' => $user->email,
        'purpose' => 'email_verification',
        'code_hash' => hash('sha256', 'secret-code'),
        'attempts' => 0,
        'expires_at' => $expiresAt,
    ]);
}

it('prunes only verification codes expired more than seven days ago', function (): void {
    Carbon::setTestNow('2026-07-12 12:00:00');

    $user = User::factory()->create();

    $staleA = makePrunableVerificationCode($user, now()->subDays(8));
    $staleB = makePrunableVerificationCode($user, now()->subDays(30));
    $recent = makePrunableVerificationCode($user, now()->subDays(3));
    $future = makePrunableVerificationCode($user, now()->addDay());

    $this->artisan('auth:prune-verification-codes')
        ->expectsOutputToContain('Pruned 2 expired verification codes.')
        ->assertSuccessful();

    expect(AuthVerificationCode::query()->whereKey($staleA->getKey())->exists())->toBeFalse()
        ->and(AuthVerificationCode::query()->whereKey($staleB->getKey())->exists())->toBeFalse()
        ->and(AuthVerificationCode::query()->whereKey($recent->getKey())->exists())->toBeTrue()
        ->and(AuthVerificationCode::query()->whereKey($future->getKey())->exists())->toBeTrue();

    Carbon::setTestNow();
});

it('is idempotent and prunes nothing on a repeated run', function (): void {
    Carbon::setTestNow('2026-07-12 12:00:00');

    $user = User::factory()->create();
    makePrunableVerificationCode($user, now()->subDays(10));
    makePrunableVerificationCode($user, now()->subDays(2));

    $this->artisan('auth:prune-verification-codes')
        ->expectsOutputToContain('Pruned 1 expired verification codes.')
        ->assertSuccessful();

    $this->artisan('auth:prune-verification-codes')
        ->expectsOutputToContain('Pruned 0 expired verification codes.')
        ->assertSuccessful();

    expect(AuthVerificationCode::query()->count())->toBe(1);

    Carbon::setTestNow();
});
