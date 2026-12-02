<?php

use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Auth\UserAuthService;
use App\Services\Auth\UsernameService;
use App\Services\Legal\ConsentContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

it('refuses a Google sign-in for a deleted account instead of failing on the unique index', function (): void {
    $user = User::factory()->create([
        'email' => 'deleted-owner@example.com',
        'username' => 'deleted_owner',
        'registered_via' => 'google',
    ]);
    $user->delete();

    expect(fn () => app(UserAuthService::class)->findOrCreateGoogleUser([
        'sub' => 'google-deleted-owner',
        'email' => 'deleted-owner@example.com',
        'name' => 'Deleted Owner',
    ], new ConsentContext('google_notice', 'uz')))->toThrow(ValidationException::class, __('auth.messages.google_account_deleted'));

    expect(User::query()->where('email', 'deleted-owner@example.com')->exists())->toBeFalse();
});

it('answers instead of fataling when a social account outlives its soft-deleted owner', function (): void {
    $user = User::factory()->create([
        'email' => 'orphan-owner@example.com',
        'username' => 'orphan_owner',
        'registered_via' => 'google',
    ]);

    SocialAccount::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'google',
        'provider_id' => 'google-orphan-owner',
        'email' => $user->email,
    ]);

    $user->delete();

    expect(SocialAccount::query()->where('provider_id', 'google-orphan-owner')->exists())->toBeTrue();

    expect(fn () => app(UserAuthService::class)->findOrCreateGoogleUser([
        'sub' => 'google-orphan-owner',
        'email' => 'orphan-owner@example.com',
        'name' => 'Orphan Owner',
    ], new ConsentContext('google_notice', 'uz')))->toThrow(ValidationException::class, __('auth.messages.google_account_deleted'));
});

it('does not offer a deleted account username as available', function (): void {
    $user = User::factory()->create(['username' => 'taken_by_deleted']);
    $user->delete();

    expect(app(UsernameService::class)->isAvailable('taken_by_deleted'))->toBeFalse();
});
