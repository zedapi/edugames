<?php

use App\Filament\Pages\Auth\AdminLogin;
use App\Models\LoginEvent;
use App\Models\User;
use App\Services\Auth\AuthRateLimiterService;
use App\Services\Auth\KnownDeviceSignInService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

/**
 * The panel shares the public form's per-account failure budget, which is what a spray from
 * rotating addresses cannot burn: the twenty-first failure locks the account whatever the IP.
 */
it('refuses a panel sign-in once the account failure budget is spent', function (): void {
    $admin = User::factory()->admin()->create([
        'email' => 'sprayed@example.com',
        'password' => Hash::make('correct-password'),
    ]);

    $limiter = app(AuthRateLimiterService::class);

    foreach (range(1, 20) as $attempt) {
        $limiter->recordFailedLogin($admin->email);
    }

    Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $admin->email,
            'password' => 'correct-password',
            'remember' => false,
        ])
        ->call('authenticate')
        ->assertHasFormErrors();

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('records a failed panel sign-in against the account and in the login history', function (): void {
    $admin = User::factory()->admin()->create([
        'email' => 'watched@example.com',
        'password' => Hash::make('correct-password'),
    ]);

    $limiter = app(AuthRateLimiterService::class);

    Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $admin->email,
            'password' => 'wrong-password',
            'remember' => false,
        ])
        ->call('authenticate')
        ->assertHasFormErrors();

    expect(RateLimiter::attempts($limiter->accountFailureKey($admin->email)))->toBe(1)
        ->and(LoginEvent::query()
            ->where('user_id', $admin->getKey())
            ->where('successful', false)
            ->where('auth_method', 'admin_panel')
            ->count())->toBe(1);
});

/**
 * `2026-09-25-security.md` SEC-01: one account is one budget. Keyed on the typed string, a
 * username and an e-mail (and any spelling the column collation folds onto the same row) each
 * opened a fresh twenty-failure bucket; keyed on the resolved account they share one.
 */
it('spends one budget for an account whichever identifier the failures typed', function (): void {
    $admin = User::factory()->admin()->create([
        'email' => 'shared-budget@example.com',
        'username' => 'shared_budget',
        'password' => Hash::make('correct-password'),
    ]);

    $limiter = app(AuthRateLimiterService::class);

    foreach (range(1, 20) as $attempt) {
        $limiter->recordFailedLogin($admin->username);
    }

    expect($limiter->accountIsLockedOut($admin->email))->toBeTrue();

    Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $admin->email,
            'password' => 'correct-password',
            'remember' => false,
        ])
        ->call('authenticate')
        ->assertHasFormErrors();

    expect(Auth::guard('admin')->check())->toBeFalse();
});

/**
 * ARCH-04 (`reports/full-audit/2026-09-28-audit.md`): a successful panel sign-in runs the same
 * finalizer the public form runs, so the most privileged accounts leave a success row in the
 * login history and meet the known-device review like every other sign-in.
 */
it('records a successful panel sign-in and reviews its device like the public form does', function (): void {
    $admin = User::factory()->admin()->create([
        'email' => 'finalized@example.com',
        'password' => Hash::make('correct-password'),
        'last_login_at' => null,
    ]);

    $this->mock(KnownDeviceSignInService::class)
        ->shouldReceive('review')
        ->once()
        ->withArgs(fn ($request, User $user, $session, bool $initial, string $method): bool => (int) $user->getKey() === (int) $admin->getKey()
            && $initial === false
            && $method === 'admin_panel');

    // Livewire's test harness skips middleware, so StartSession never runs.
    app()->rebinding('request', function ($app, Request $request): void {
        $request->setLaravelSession($app['session.store']);
    });

    $code = fixAdminPanelSignInCode();

    Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $admin->email,
            'password' => 'correct-password',
            'remember' => false,
        ])
        ->call('authenticate')
        ->set('data.multiFactor.email_code.code', $code)
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect(Auth::guard('admin')->check())->toBeTrue()
        ->and(LoginEvent::query()
            ->where('user_id', $admin->getKey())
            ->where('successful', true)
            ->where('auth_method', 'admin_panel')
            ->count())->toBe(1)
        ->and($admin->fresh()->last_login_at)->not->toBeNull()
        ->and(LoginEvent::query()->where('user_id', $admin->getKey())->where('successful', true)->count())->toBe(1)
        ->and(app(\App\Services\Auth\LoginHistoryService::class)->recentForUser($admin)[0]['methodLabel'] ?? null)
        ->toBe('Admin panel');
});

/**
 * SEC-01 (`reports/full-audit/2026-09-28-security-02.md`): Filament answers its own rate limit
 * with `null` and signs nobody in. That answer must not run the success bookkeeping for an admin
 * already signed in on the panel, which would clear the failure budget of whichever account the
 * form names and record a sign-in that never happened.
 */
it('runs no success bookkeeping when the panel form is rate limited', function (): void {
    $admin = User::factory()->admin()->create(['email' => 'signed-in@example.com']);
    $victim = User::factory()->create(['email' => 'victim@example.com']);
    $limiter = app(AuthRateLimiterService::class);

    foreach (range(1, 3) as $attempt) {
        $limiter->recordFailedLogin($victim->email);
    }

    $formKey = 'livewire-rate-limiter:'.sha1(AdminLogin::class.'|authenticate|127.0.0.1');

    foreach (range(1, 5) as $attempt) {
        RateLimiter::hit($formKey, 60);
    }

    $component = Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $victim->email,
            'password' => 'wrong-password',
        ]);

    $this->actingAs($admin, 'admin');

    $component->call('authenticate');

    expect(RateLimiter::attempts($limiter->accountFailureKey($victim->email)))->toBe(3)
        ->and(LoginEvent::query()->where('user_id', $admin->getKey())->where('successful', true)->exists())->toBeFalse();
});

/**
 * QA-04 (`reports/full-audit/2026-09-30-qa.md`): a missing locale line falls back to the `en`
 * text, so each locale's own label is asserted as a literal; `uz` shares the `en` wording.
 */
it('labels a panel sign-in in every published locale', function (string $locale, string $label): void {
    $admin = User::factory()->admin()->create();
    LoginEvent::query()->create([
        'user_id' => $admin->getKey(),
        'email' => $admin->email,
        'successful' => true,
        'auth_method' => 'admin_panel',
        'created_at' => now(),
    ]);

    app()->setLocale($locale);

    expect(app(\App\Services\Auth\LoginHistoryService::class)->recentForUser($admin)[0]['methodLabel'] ?? null)
        ->toBe($label);
})->with([
    'en' => ['en', 'Admin panel'],
    'uz' => ['uz', 'Admin panel'],
    'ru' => ['ru', 'Админ-панель'],
    'de' => ['de', 'Adminbereich'],
    'es' => ['es', 'Panel de administración'],
]);
