<?php

use App\Exceptions\GoogleAccountRestoreOfferedException;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Auth\UserAuthService;
use App\Services\Legal\ConsentContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

function googleProfileFor(string $email): array
{
    return ['sub' => 'google-teacher-1', 'email' => $email, 'name' => 'Anna Teacher'];
}

function signInWithGoogle(string $email): User
{
    return app(UserAuthService::class)->findOrCreateGoogleUser(
        googleProfileFor($email),
        new ConsentContext('google_notice', 'uz'),
    );
}

function googleRefusal(Closure $signIn): ?string
{
    try {
        $signIn();
    } catch (ValidationException $exception) {
        return $exception->errors()['google'][0] ?? null;
    }

    return null;
}

function lookupReturnsUserWithEmail(string $email): void
{
    User::retrieved(function (User $user) use ($email): void {
        $user->setRawAttributes(['email' => $email] + $user->getAttributes(), true);
    });
}

it('refuses Google sign-in when the found account holds a different address', function (): void {
    $password = Hash::make('owner-password');
    $row = User::factory()->create([
        'email' => 'teacher@gmail.com',
        'registered_via' => 'email',
        'email_verified_at' => now()->subDay(),
        'password' => $password,
    ]);
    $before = User::query()->toBase()->find($row->getKey());
    lookupReturnsUserWithEmail('teacher@gmáil.com');
    Log::spy();

    expect(googleRefusal(fn () => signInWithGoogle('teacher@gmail.com')))->toBe(__('auth.messages.google_failed'))
        ->and(SocialAccount::query()->count())->toBe(0)
        ->and(User::query()->toBase()->count())->toBe(1)
        ->and(User::query()->toBase()->find($row->getKey()))->toEqual($before);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $event, array $context): bool => $event === 'auth.google_address_mismatch'
            && $context === [
                'user_id' => $row->getKey(),
                'provider_id_hash' => hash('sha256', 'google-teacher-1'),
                'email_hash' => hash('sha256', 'teacher@gmail.com'),
            ],
    );
});

it('refuses the sign-in only door when the found account holds a different address', function (): void {
    User::factory()->create(['email' => 'teacher@gmail.com', 'email_verified_at' => now()]);
    lookupReturnsUserWithEmail('teacher@gmáil.com');

    expect(googleRefusal(fn () => app(UserAuthService::class)->findGoogleUserForSignIn(googleProfileFor('teacher@gmail.com'))))
        ->toBe(__('auth.messages.google_failed'))
        ->and(SocialAccount::query()->count())->toBe(0);
});

it('offers the restore of a closed account only for the address it holds', function (bool $sameAddress): void {
    config()->set('edugames.account_deletion.enabled', true);
    $row = User::factory()->create(['email' => 'teacher@gmail.com', 'registered_via' => 'google']);
    $row->forceFill(['self_erased_at' => now()])->save();
    $row->delete();

    if ($sameAddress) {
        expect(fn () => signInWithGoogle('teacher@gmail.com'))->toThrow(GoogleAccountRestoreOfferedException::class)
            ->and(session('auth.pending_restore_user_id'))->toBe($row->getKey());

        return;
    }

    lookupReturnsUserWithEmail('teacher@gmáil.com');

    expect(googleRefusal(fn () => signInWithGoogle('teacher@gmail.com')))->toBe(__('auth.messages.google_failed'))
        ->and(session('auth.pending_restore_user_id'))->toBeNull()
        ->and(session('auth.pending_restore_google'))->toBeNull()
        ->and(User::withTrashed()->toBase()->count())->toBe(1);
})->with(['same address' => true, 'different address' => false]);

it('links the account whose address is identical', function (): void {
    $row = User::factory()->create([
        'email' => 'teacher@gmail.com',
        'registered_via' => 'email',
        'email_verified_at' => now()->subDay(),
    ]);

    expect(signInWithGoogle('Teacher@Gmail.com')->getKey())->toBe($row->getKey())
        ->and(SocialAccount::query()->where('user_id', $row->getKey())->value('provider_id'))->toBe('google-teacher-1');
});

it('refuses a new Google account whose address is not ASCII', function (string $email): void {
    expect(googleRefusal(fn () => signInWithGoogle($email)))->toBe(__('auth.messages.google_profile_invalid'))
        ->and(User::query()->count())->toBe(0)
        ->and(SocialAccount::query()->count())->toBe(0);
})->with(['ánna@example.com', 'anna@exámple.com']);

it('keeps signing in a linked Google account whose address is not ASCII', function (): void {
    $row = User::factory()->create(['email' => 'ánna@example.com', 'email_verified_at' => now()]);
    SocialAccount::query()->create([
        'user_id' => $row->getKey(),
        'provider' => 'google',
        'provider_id' => 'google-teacher-1',
        'email' => 'ánna@example.com',
        'profile' => [],
    ]);

    expect(signInWithGoogle('ánna@example.com')->getKey())->toBe($row->getKey());
});
