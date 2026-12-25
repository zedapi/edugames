<?php

use App\Models\User;
use App\Models\UserAuditLog;
use App\Services\Billing\ProviderCancellationService;
use App\Services\Games\GameHubCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function closingUser(string $registeredVia): User
{
    $user = User::factory()->create([
        'email' => 'closing@example.test',
        'password' => Hash::make('oldpass123'),
        'password_changed_at' => now()->subDay(),
        'registered_via' => $registeredVia,
        'remember_token' => 'remembered',
    ]);
    $user->socialAccounts()->create(['provider' => 'google', 'provider_id' => 'closing-sub', 'email' => $user->email]);

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'token', 'expires_in' => 3600]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'closing-sub',
            'email' => $user->email,
            'email_verified' => true,
        ]),
    ]);

    return $user;
}

function requestClosure(object $test, User $user): object
{
    $test->actingAs($user);

    return (string) $user->registered_via === 'google'
        ? $test->withCookie('locale', 'uz')->withSession([
            'auth.google_state' => 'state',
            'auth.google_action' => 'account_delete',
            'auth.google_delete_user_id' => $user->getKey(),
        ])->get('/auth/google/callback?state=state&code=code')
        : $test->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'uz']))
            ->deleteJson('/api/v1/me/account', ['current_password' => 'oldpass123']);
}

function closureAuditRows(User $user): array
{
    return UserAuditLog::query()
        ->where('user_id', $user->getKey())
        ->where('action', 'like', 'profile.account.%')
        ->orderBy('id')
        ->pluck('action')
        ->all();
}

it('keeps the person signed in and records why the account stayed open', function (string $registeredVia): void {
    Exceptions::fake();
    $this->mock(ProviderCancellationService::class)
        ->shouldReceive('request')->once()->andThrow(new RuntimeException('Cancellation is unavailable'));
    $user = closingUser($registeredVia);

    $response = requestClosure($this, $user);

    if ($registeredVia === 'google') {
        $response->assertRedirect('/uz/profile')
            ->assertSessionHasErrors(['account' => "Hisobni o'chirishda xatolik yuz berdi."]);
        $this->get('/uz/profile')
            ->assertOk()
            ->assertSee("\$store.toasts.push({ type: 'danger', message: 'Hisobni o\\u0027chirishda xatolik yuz berdi.'", false);
    } else {
        $response->assertStatus(500)
            ->assertJsonPath('code', 'account_delete_failed')
            ->assertJsonPath('message', "Hisobni o'chirishda xatolik yuz berdi.");
    }

    $this->assertAuthenticatedAs($user);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === ($registeredVia === 'google'
        ? 'profile.account_deletion_failed: RuntimeException'
        : 'Cancellation is unavailable'));

    expect($user->fresh())->not->toBeNull()
        ->and($user->fresh()->getRememberToken())->toBe('remembered')
        ->and(closureAuditRows($user))->toBe(['profile.account.deleted', 'profile.account.delete_failed'])
        ->and(UserAuditLog::query()->where('action', 'profile.account.delete_failed')->sole()->metadata)
        ->toMatchArray(['failure_reason' => 'RuntimeException']);
})->with(['email', 'google']);

it('passes on the reason a closure was refused and records the refusal', function (): void {
    $this->mock(ProviderCancellationService::class)
        ->shouldReceive('request')->once()->andThrow(ValidationException::withMessages(['account' => 'Refused for a reason']));
    $user = closingUser('email');

    requestClosure($this, $user)
        ->assertUnprocessable()
        ->assertJsonPath('errors.account.0.message', 'Refused for a reason');

    $this->assertAuthenticatedAs($user);

    expect(closureAuditRows($user))->toBe(['profile.account.deleted', 'profile.account.delete_failed']);
});

it('signs the person out when only the clean-up after the closure failed', function (string $registeredVia): void {
    Exceptions::fake();
    $this->mock(GameHubCacheService::class)
        ->shouldReceive('invalidateForMutation')->andThrow(new RuntimeException('Cache is unavailable'));
    $user = closingUser($registeredVia);

    $response = requestClosure($this, $user);

    $registeredVia === 'google'
        ? $response->assertRedirect('/uz')->assertSessionHasNoErrors()
        : $response->assertOk()->assertJsonPath('code', 'account_deleted');

    $this->assertGuest();
    $this->assertSoftDeleted('users', ['id' => $user->getKey()]);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === ($registeredVia === 'google'
        ? 'profile.account_deletion_failed: RuntimeException'
        : 'Cache is unavailable'));

    expect(closureAuditRows($user))->toBe(['profile.account.deleted']);
})->with(['email', 'google']);

it('signs the person out and leaves no remembered sign-in after a closure', function (string $registeredVia): void {
    $user = closingUser($registeredVia);

    $response = requestClosure($this, $user);

    $registeredVia === 'google' ? $response->assertRedirect('/uz') : $response->assertOk();

    $this->assertGuest();

    expect(User::query()->withTrashed()->findOrFail($user->getKey())->getAttribute('remember_token'))->toBeNull()
        ->and(closureAuditRows($user))->toBe(['profile.account.deleted']);
})->with(['email', 'google']);
