<?php

use App\Enums\MailSendResult;
use App\Jobs\SendPasswordResetCodeJob;
use App\Models\AuthVerificationCode;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Auth\AuthCodeMailService;
use App\Services\Auth\AuthCodeService;
use App\Services\Auth\UserAuthService;
use App\Services\Legal\ConsentContext;
use App\Support\RecentAuthentication;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();

    $this->sentCodes = new ArrayObject;
    $codes = $this->sentCodes;

    $this->mock(AuthCodeMailService::class, function ($mock) use ($codes): void {
        $mock->shouldReceive('sendTo')->andReturnUsing(function (...$args) use ($codes): MailSendResult {
            $codes[] = $args[3];

            return MailSendResult::Sent;
        });
    });
});

function recoveryArtifacts(User $user): array
{
    AuthVerificationCode::query()->create([
        'user_id' => $user->id,
        'email' => $user->email,
        'purpose' => AuthCodeService::PURPOSE_PASSWORD_RESET,
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(15),
    ]);

    return ['email' => $user->email, 'token' => Password::broker()->createToken($user)];
}

function liveRecoveryCodes(User $user): int
{
    return AuthVerificationCode::query()->where('user_id', $user->id)->whereNull('consumed_at')->count();
}

function resetTokenRows(string $email): int
{
    return DB::table('password_reset_tokens')->where('email', $email)->count();
}

function recoveryAdmin(): User
{
    Role::findOrCreate('superadmin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole('superadmin');

    return $admin;
}

function databaseSignIn(object $test, User $user, string $password): string
{
    $response = $test->post('/uz/login', ['username' => $user->email, 'password' => $password]);

    return (string) $response->getCookie((string) config('session.cookie'))->getValue();
}

function forgetRequestState(): void
{
    app('auth')->forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
}

it('ends the previous id of the current session on a password change', function (): void {
    config()->set('session.driver', 'database');
    $user = User::factory()->create(['password' => Hash::make('OldPass123')]);
    $old = databaseSignIn($this, $user, 'OldPass123');
    expect(DB::table('sessions')->where('id', $old)->exists())->toBeTrue();
    forgetRequestState();

    $response = $this->withCredentials()
        ->withCookie((string) config('session.cookie'), $old)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->withHeaders(trustedBrowserApiHeaders())
        ->putJson('/api/v1/me/profile/password', [
            'current_password' => 'OldPass123',
            'password' => 'BrandNew123',
            'password2' => 'BrandNew123',
        ])
        ->assertOk();

    $new = (string) $response->getCookie((string) config('session.cookie'))->getValue();

    expect($new)->not->toBe($old)
        ->and(DB::table('sessions')->where('id', $old)->exists())->toBeFalse()
        ->and((int) DB::table('sessions')->where('id', $new)->value('user_id'))->toBe($user->id);
});

it('refuses a code and a link issued before a password change', function (): void {
    $user = User::factory()->create(['password' => Hash::make('OldPass123')]);
    $link = recoveryArtifacts($user);

    app(UserAuthService::class)->updatePassword($user, 'Changed1234');

    $this->withSession(['auth.password_reset_user_id' => $user->id])
        ->post('/uz/forgot-password/verify', ['code' => '123456'])
        ->assertSessionHasErrors('code')
        ->assertSessionMissing('auth.password_reset_verified_user_id');

    $this->post('/uz/forgot-password/reset', $link + ['password' => 'Stale12345', 'password2' => 'Stale12345'])
        ->assertSessionHasErrors('email');

    expect(Hash::check('Changed1234', $user->fresh()->password))->toBeTrue();
});

it('refuses a verified grant issued before the account changed', function (string $change): void {
    $user = User::factory()->create(['password' => Hash::make('OldPass123')]);
    recoveryArtifacts($user);

    $this->withSession(['auth.password_reset_user_id' => $user->id])
        ->post('/uz/forgot-password/verify', ['code' => '123456'])
        ->assertSessionHas('auth.password_reset_verified_user_id', $user->id);

    $change === 'password'
        ? app(UserAuthService::class)->updatePassword($user->fresh(), 'Changed1234')
        : $user->fresh()->forceFill(['email' => 'moved@example.test'])->save();

    $this->post('/uz/forgot-password/reset', ['password' => 'Stale12345', 'password2' => 'Stale12345'])
        ->assertRedirect('/uz/forgot-password');

    expect(Hash::check('Stale12345', $user->fresh()->password))->toBeFalse();
})->with(['password', 'email']);

it('binds a reset code to the address it was sent to', function (): void {
    $user = User::factory()->create();
    recoveryArtifacts($user);
    $user->forceFill(['email' => 'moved@example.test'])->save();

    $this->withSession(['auth.password_reset_user_id' => $user->id])
        ->post('/uz/forgot-password/verify', ['code' => '123456'])
        ->assertSessionHasErrors('code');
});

it('voids recovery on an administrator e-mail change', function (): void {
    $user = User::factory()->create();
    $old = $user->email;
    recoveryArtifacts($user);

    app(AdminUserManagementService::class)->updateAccountDetails(recoveryAdmin(), $user, ['email' => 'moved@example.test']);

    expect(resetTokenRows($old))->toBe(0)
        ->and(liveRecoveryCodes($user))->toBe(0);
});

it('voids recovery on an administrator password change', function (): void {
    $user = User::factory()->create();
    recoveryArtifacts($user);

    app(AdminUserManagementService::class)->changePassword(recoveryAdmin(), $user, 'Changed1234');

    expect(resetTokenRows($user->email))->toBe(0)
        ->and(liveRecoveryCodes($user))->toBe(0);
});

it('voids recovery on a panel password reset', function (): void {
    $user = User::factory()->create();
    recoveryArtifacts($user);

    event(new PasswordReset($user));

    expect(resetTokenRows($user->email))->toBe(0)
        ->and(liveRecoveryCodes($user))->toBe(0);
});

it('voids recovery on a profile e-mail change', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()->subMonth()]);
    $old = $user->email;
    recoveryArtifacts($user);
    AuthVerificationCode::query()->create([
        'user_id' => $user->id,
        'email' => 'moved@example.test',
        'purpose' => AuthCodeService::PURPOSE_EMAIL_CHANGE,
        'code_hash' => Hash::make('654321'),
        'expires_at' => now()->addMinutes(15),
    ]);

    $this->actingAs($user)
        ->withSession([
            RecentAuthentication::SESSION_KEY => now()->timestamp,
            'profile.email_change' => ['email' => 'moved@example.test', 'expires_at' => now()->addMinutes(15)->timestamp],
        ])
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/me/profile/email-change/verify', ['code' => '654321'])
        ->assertOk();

    expect(resetTokenRows($old))->toBe(0)
        ->and(liveRecoveryCodes($user))->toBe(0);
});

it('leaves an address unverified on a signed-in password change', function (): void {
    $user = User::factory()->unverified()->create();

    app(UserAuthService::class)->updatePassword($user, 'Changed1234');

    expect($user->fresh()->email_verified_at)->toBeNull();
});

function linkedGoogleUser(array $attributes): User
{
    $user = User::factory()->create($attributes);
    SocialAccount::query()->create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'linked-sub',
        'email' => 'proved@example.test',
        'profile' => [],
    ]);

    return $user;
}

function googleCallback(object $test): object
{
    Queue::fake();
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'token', 'expires_in' => 3600]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'linked-sub',
            'email' => 'proved@example.test',
            'email_verified' => true,
            'name' => 'Linked Person',
        ]),
    ]);

    return $test->withSession(['auth.google_state' => 'state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=state&code=code');
}

function googleOneTap(object $test): object
{
    config()->set('edugames.google.client_id', 'client.apps.googleusercontent.com');
    Queue::fake();
    Http::fake([
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([]),
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'client.apps.googleusercontent.com',
            'sub' => 'linked-sub',
            'email' => 'proved@example.test',
            'email_verified' => 'true',
            'name' => 'Linked Person',
            'nonce' => 'nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ]),
    ]);

    return $test->withSession(['auth.google_one_tap_nonces' => ['nonce' => now()->addMinutes(10)->timestamp]])
        ->postJson('/auth/google/one-tap', ['credential' => 'id-token', 'locale' => 'uz']);
}

it('verifies and signs in an unverified account whose address Google proved', function (): void {
    $user = linkedGoogleUser(['email' => 'proved@example.test', 'email_verified_at' => null]);

    googleCallback($this);

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

it('sends an unverified account with another address to verification without a session', function (string $door): void {
    $user = linkedGoogleUser(['email' => 'other@example.test', 'email_verified_at' => null]);

    $door === 'callback'
        ? googleCallback($this)->assertRedirect('/uz/register/verify')
        : googleOneTap($this)->assertForbidden()
            ->assertJsonPath('code', 'email_not_verified')
            ->assertJsonPath('redirect', '/uz/register/verify');

    $this->assertGuest();
    expect(session('auth.pending_verification_user_id'))->toBe($user->id)
        ->and($user->fresh()->email_verified_at)->toBeNull()
        ->and($this->sentCodes)->toHaveCount(1)
        ->and(AuthVerificationCode::query()->where('user_id', $user->id)->value('email'))->toBe('other@example.test');
})->with(['callback', 'one tap']);

it('signs in a verified account with another address', function (string $door): void {
    $user = linkedGoogleUser(['email' => 'other@example.test']);

    $door === 'callback' ? googleCallback($this) : googleOneTap($this)->assertOk();

    $this->assertAuthenticatedAs($user);
})->with(['callback', 'one tap']);

it('signs in a placeholder account and leaves it unverified', function (string $door): void {
    $user = linkedGoogleUser(['email' => 'imported-user-7@users.edugames.invalid', 'email_verified_at' => null]);

    $door === 'callback' ? googleCallback($this) : googleOneTap($this)->assertOk();

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->email_verified_at)->toBeNull()
        ->and($this->sentCodes)->toHaveCount(0);
})->with(['callback', 'one tap']);

it('voids recovery when a pending registration moves to another address', function (): void {
    $user = User::factory()->unverified()->create();
    $old = $user->email;
    recoveryArtifacts($user);
    AuthVerificationCode::query()->create([
        'user_id' => $user->id,
        'email' => 'moved@example.test',
        'purpose' => AuthCodeService::PURPOSE_EMAIL_VERIFICATION,
        'code_hash' => Hash::make('654321'),
        'expires_at' => now()->addMinutes(15),
    ]);

    $this->withSession([
        'auth.pending_verification_user_id' => $user->id,
        'auth.pending_email_candidate' => ['user_id' => $user->id, 'email' => 'moved@example.test'],
    ])->post('/uz/register/verify', ['code' => '654321']);

    expect($user->fresh()->email)->toBe('moved@example.test')
        ->and(resetTokenRows($old))->toBe(0)
        ->and(liveRecoveryCodes($user))->toBe(0);
});

it('voids recovery when Google promotes an unverified registration', function (): void {
    $user = User::factory()->unverified()->create(['email' => 'proved@example.test']);
    recoveryArtifacts($user);

    googleCallback($this);

    expect($user->fresh()->email_verified_at)->not->toBeNull()
        ->and(resetTokenRows($user->email))->toBe(0)
        ->and(liveRecoveryCodes($user))->toBe(0);
});

it('keeps the first reset code when a second request follows inside the cooldown', function (): void {
    $user = User::factory()->create();

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->post('/uz/forgot-password', ['email' => $user->email]);
    $this->flushSession();
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->post('/uz/forgot-password', ['email' => $user->email]);

    expect(AuthVerificationCode::query()->where('user_id', $user->id)->count())->toBe(1);

    $this->post('/uz/forgot-password/verify', ['code' => $this->sentCodes[0]])
        ->assertSessionHas('auth.password_reset_verified_user_id', $user->id);
});

it('queues the reset code mail', function (): void {
    Queue::fake();
    $user = User::factory()->create();

    $this->post('/uz/forgot-password', ['email' => $user->email]);
    $this->post('/uz/forgot-password', ['email' => $user->email]);

    Queue::assertPushed(SendPasswordResetCodeJob::class, 1);
    expect($this->sentCodes)->toHaveCount(0);
});

it('issues the second code after the countdown when the first send was slow', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();
    $codes = $this->sentCodes;
    $this->mock(AuthCodeMailService::class, function ($mock) use ($codes): void {
        $mock->shouldReceive('sendTo')->andReturnUsing(function (...$args) use ($codes): MailSendResult {
            $codes[] = $args[3];
            $this->travel(5)->seconds();

            return MailSendResult::Sent;
        });
    });

    $this->post('/uz/forgot-password', ['email' => $user->email]);
    $this->travel(56)->seconds();
    $this->post('/uz/forgot-password/resend')->assertSessionHasNoErrors();

    expect($codes)->toHaveCount(2);
});

it('shows the same countdown for a registered and an unknown address', function (bool $registered): void {
    $this->freezeTime();
    $email = 'countdown@example.test';

    if ($registered) {
        User::factory()->create(['email' => $email]);
    }

    $this->post('/uz/forgot-password', ['email' => $email]);
    $this->travel(61)->seconds();
    $this->flushSession();
    $this->post('/uz/forgot-password', ['email' => $email]);

    $view = $this->get('/uz/forgot-password/verify')->assertOk();

    expect($view->viewData('resendAvailableAt') - now()->timestamp)->toBe(180);

    $this->post('/uz/forgot-password/resend')
        ->assertSessionHasErrors(['code' => __('auth.messages.resend_cooldown')]);
})->with([true, false]);

it('keys the code-check limit on the submitted address', function (): void {
    $this->post('/uz/forgot-password', ['email' => 'first@example.test']);
    foreach (range(1, 3) as $attempt) {
        $this->postJson('/uz/forgot-password/verify', ['code' => '000000']);
    }
    $this->postJson('/uz/forgot-password/verify', ['code' => '000000'])->assertStatus(429);

    $this->post('/uz/forgot-password', ['email' => 'second@example.test']);

    expect($this->postJson('/uz/forgot-password/verify', ['code' => '000000'])->status())->not->toBe(429);
});

it('checks one password hash for an unknown sign-in name', function (): void {
    Hash::shouldReceive('make')->andReturn('stand-in-hash');
    Hash::shouldReceive('check')->once()->with('Guess12345', 'stand-in-hash')->andReturnFalse();

    $this->post('/uz/login', ['username' => 'nobody@example.test', 'password' => 'Guess12345'])
        ->assertSessionHasErrors('username');
});

it('writes one audit row when an account is closed through Google', function (): void {
    $user = User::factory()->create(['email' => 'closing@example.test', 'registered_via' => 'google']);
    $user->socialAccounts()->create(['provider' => 'google', 'provider_id' => 'closing-sub', 'email' => $user->email]);
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'token', 'expires_in' => 3600]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'closing-sub',
            'email' => $user->email,
            'email_verified' => true,
        ]),
    ]);

    $this->actingAs($user)
        ->withSession([
            'auth.google_state' => 'state',
            'auth.google_action' => 'account_delete',
            'auth.google_delete_user_id' => $user->id,
        ])
        ->get('/auth/google/callback?state=state&code=code');

    expect($user->fresh()->trashed())->toBeTrue()
        ->and(UserAuditLog::query()->where('user_id', $user->id)->where('action', 'profile.account.deleted')->count())->toBe(1);
});

function pendingAddressChange(User $user, string $code): array
{
    AuthVerificationCode::query()->create([
        'user_id' => $user->id,
        'email' => 'moved@example.test',
        'purpose' => AuthCodeService::PURPOSE_EMAIL_VERIFICATION,
        'code_hash' => Hash::make($code),
        'expires_at' => now()->addMinutes(15),
    ]);

    return [
        'auth.pending_verification_user_id' => $user->id,
        'auth.pending_email_candidate' => ['user_id' => $user->id, 'email' => 'moved@example.test'],
    ];
}

function promoteAccount(User $user, string $door): void
{
    match ($door) {
        'google' => app(UserAuthService::class)->findOrCreateGoogleUser(
            ['sub' => 'linked-sub', 'email' => $user->email],
            ConsentContext::fromRequest(request(), 'google_notice'),
        ),
        'linked google' => app(UserAuthService::class)->findGoogleUserForSignIn(['sub' => 'linked-sub', 'email' => $user->email]),
        'reset' => app(UserAuthService::class)->updatePassword($user, 'Changed1234', provesAddress: true),
        'panel reset' => event(new PasswordReset($user)),
    };
}

it('voids open verification codes when an account is promoted', function (string $door): void {
    $user = $door === 'linked google'
        ? linkedGoogleUser(['email' => 'proved@example.test', 'email_verified_at' => null])
        : User::factory()->unverified()->create(['email' => 'proved@example.test']);
    $session = pendingAddressChange($user, '654321');

    promoteAccount($user, $door);

    expect($user->fresh()->email_verified_at)->not->toBeNull()
        ->and(liveRecoveryCodes($user))->toBe(0);

    $this->withSession($session)->post('/uz/register/verify', ['code' => '654321']);

    $this->assertGuest();
    expect($user->fresh()->email)->toBe('proved@example.test');
})->with(['google', 'linked google', 'reset', 'panel reset']);

it('refuses a verification code for an account that is already verified', function (): void {
    $user = User::factory()->create();
    $email = $user->email;
    $session = pendingAddressChange($user, '654321');

    $this->withSession($session)
        ->post('/uz/register/verify', ['code' => '654321'])
        ->assertRedirect('/uz/register');

    $this->assertGuest();
    expect($user->fresh()->email)->toBe($email)
        ->and(liveRecoveryCodes($user))->toBe(1);
});

it('keeps the attempt counted when a verification code is wrong', function (): void {
    $user = User::factory()->unverified()->create();

    $this->withSession(pendingAddressChange($user, '654321'))
        ->post('/uz/register/verify', ['code' => '000000'])
        ->assertSessionHasErrors('code');

    expect((int) AuthVerificationCode::query()->where('user_id', $user->id)->value('attempts'))->toBe(1);
});

it('gives a password reset code its own attempt cap', function (int $wrong, bool $accepted): void {
    $user = User::factory()->create();
    recoveryArtifacts($user);
    $codes = app(AuthCodeService::class);

    foreach (range(1, $wrong) as $attempt) {
        $codes->consume($user, AuthCodeService::PURPOSE_PASSWORD_RESET, '000000');
    }

    expect($codes->consume($user, AuthCodeService::PURPOSE_PASSWORD_RESET, '123456'))->toBe($accepted);
})->with([[5, true], [19, true], [20, false]]);

it('keeps the address on file for a verification started with Google', function (string $door): void {
    $user = linkedGoogleUser(['email' => 'other@example.test', 'email_verified_at' => null]);
    $door === 'callback' ? googleCallback($this) : googleOneTap($this);
    $this->travel(61)->seconds();

    $this->get('/uz/register/verify')->assertOk()->assertDontSee('id="change-email"', false);
    $this->post('/uz/register/verify/email', ['email' => 'moved@example.test'])
        ->assertSessionHasErrors(['email' => __('auth.messages.change_email_google')]);

    expect(session('auth.pending_email_candidate'))->toBeNull()
        ->and(AuthVerificationCode::query()->where('email', 'moved@example.test')->exists())->toBeFalse();
})->with(['callback', 'one tap']);

it('sends a Google sign-up whose address cannot receive mail back to sign-up', function (string $door): void {
    $this->mock(AuthCodeMailService::class, fn ($mock) => $mock->shouldReceive('sendTo')->andReturn(MailSendResult::Blocked));
    linkedGoogleUser(['email' => 'other@example.test', 'email_verified_at' => null]);
    $response = $door === 'callback' ? googleCallback($this) : googleOneTap($this);

    $response->assertSessionHasErrors(['email' => __('auth.messages.email_cannot_receive_mail_google')]);
})->with(['callback', 'one tap']);

it('offers the address change again after a password sign-in', function (): void {
    $user = User::factory()->unverified()->create(['password' => Hash::make('Secret12345')]);

    $this->withSession(['auth.pending_verification_via_google' => true])
        ->post('/uz/login', ['username' => $user->email, 'password' => 'Secret12345'])
        ->assertRedirect('/uz/register/verify')
        ->assertSessionMissing('auth.pending_verification_via_google');

    $this->get('/uz/register/verify')->assertOk()->assertSee('id="change-email"', false);
});

it('checks one password hash on a reset code for an unknown address', function (): void {
    Hash::shouldReceive('make')->andReturn('stand-in-hash');
    Hash::shouldReceive('check')->once()->with('123456', 'stand-in-hash')->andReturnFalse();

    $this->withSession(['auth.password_reset_decoy' => ['count' => 1, 'at' => now()->timestamp]])
        ->post('/uz/forgot-password/verify', ['code' => '123456'])
        ->assertSessionHasErrors('code');
});

it('checks one password hash when an account has no usable reset code', function (?array $code): void {
    $user = User::factory()->create();

    if ($code !== null) {
        AuthVerificationCode::query()->create($code + [
            'user_id' => $user->id,
            'email' => $user->email,
            'purpose' => AuthCodeService::PURPOSE_PASSWORD_RESET,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(15),
        ]);
    }

    Hash::shouldReceive('isHashed')->andReturnTrue();
    Hash::shouldReceive('verifyConfiguration')->andReturnTrue();
    Hash::shouldReceive('make')->andReturn('stand-in-hash');
    Hash::shouldReceive('check')->once()->with('123456', 'stand-in-hash')->andReturnFalse();

    $this->withSession(['auth.password_reset_user_id' => $user->id])
        ->post('/uz/forgot-password/verify', ['code' => '123456'])
        ->assertSessionHasErrors('code');
})->with([
    'none' => [null],
    'expired' => [['expires_at' => '2020-01-01 00:00:00']],
    'spent' => [['attempts' => 20]],
]);
