<?php

use App\Models\LoginEvent;
use App\Models\User;
use App\Services\Auth\AuthRateLimiterService;
use App\Support\RecentAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->owner = User::factory()->create([
        'email_verified_at' => now(),
        'password' => 'owner pass 2026',
        'password_changed_at' => now()->subMonth(),
        'registered_via' => 'email',
    ]);
});

function submitStepUp(string $action, string $password): Illuminate\Testing\TestResponse
{
    $client = test()->actingAs(test()->owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp]);

    return match ($action) {
        'confirm_password' => $client->post('/uz/confirm-password', ['password' => $password]),
        'update_password' => $client->withHeaders(trustedBrowserApiHeaders())->putJson('/api/v1/me/profile/password', [
            'current_password' => $password,
            'password' => 'new pass 2026',
            'password2' => 'new pass 2026',
        ]),
        'delete_account' => $client->withHeaders(trustedBrowserApiHeaders())->deleteJson('/api/v1/me/account', [
            'current_password' => $password,
        ]),
    };
}

dataset('step-up actions', ['confirm_password', 'update_password', 'delete_account']);

it('logs a wrong password without its value', function (string $action): void {
    Log::spy();

    submitStepUp($action, 'Wrong-Pass-2026');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'auth.step_up.failed'
            && $context === ['user_id' => $this->owner->getKey(), 'action' => $action])
        ->once();
})->with('step-up actions');

it('logs nothing for a correct or an absent password', function (string $action): void {
    Log::spy();

    submitStepUp($action, '');
    submitStepUp($action, 'owner pass 2026');

    Log::shouldNotHaveReceived('warning', fn (string $message): bool => $message === 'auth.step_up.failed');
})->with('step-up actions');

it('leaves the sign-in budget and history alone after a wrong password', function (string $action): void {
    submitStepUp($action, 'Wrong-Pass-2026');

    $budget = app(AuthRateLimiterService::class)->accountFailureKey((string) $this->owner->email);

    expect(RateLimiter::attempts($budget))->toBe(0)
        ->and(LoginEvent::query()->where('user_id', $this->owner->getKey())->where('successful', false)->exists())->toBeFalse();
})->with('step-up actions');

it('accepts the correct password while the sign-in budget is spent', function (): void {
    foreach (range(1, 20) as $attempt) {
        app(AuthRateLimiterService::class)->recordFailedLogin((string) $this->owner->email);
    }

    expect(app(AuthRateLimiterService::class)->accountIsLockedOut((string) $this->owner->email))->toBeTrue();

    submitStepUp('confirm_password', 'owner pass 2026')
        ->assertSessionHasNoErrors()
        ->assertSessionHas('recent_auth_confirmed', true);
});
