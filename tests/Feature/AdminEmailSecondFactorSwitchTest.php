<?php

use App\Filament\Pages\Auth\AdminLogin;
use App\Models\LoginEvent;
use App\Models\User;
use App\Notifications\Auth\AdminPanelSignInCodeNotification;
use App\Services\Auth\AdminSecondFactorSession;
use App\Services\Auth\AuthRateLimiterService;
use App\Services\Auth\RememberCookieLifetime;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Cookie\QueueingFactory as CookieJar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();

    app()->rebinding('request', function ($app, Request $request): void {
        $request->setLaravelSession($app['session.store']);
    });

    $this->admin = User::factory()->admin()->create([
        'email' => 'switch-admin@example.com',
        'password' => Hash::make('correct-password'),
    ]);
});

function switchAdminSecondFactor(bool $enabled): void
{
    config(['admin.second_factor.email_enabled' => $enabled]);
}

function signInAdminWithPassword(User $admin, string $password = 'correct-password', bool $remember = false): mixed
{
    return Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $admin->email,
            'password' => $password,
            'remember' => $remember,
        ])
        ->call('authenticate');
}

it('signs the panel in on the password alone and mails no code when the e-mail second factor is off', function (): void {
    switchAdminSecondFactor(false);

    signInAdminWithPassword($this->admin, remember: true)
        ->assertHasNoErrors()
        ->assertSet('userUndertakingMultiFactorAuthentication', null);

    $guard = Auth::guard('admin');
    assert($guard instanceof SessionGuard);

    expect($guard->id())->toBe($this->admin->getKey())
        ->and(collect(app(CookieJar::class)->getQueuedCookies())->map->getName()->all())
        ->toContain(app(RememberCookieLifetime::class)->markerName($guard))
        ->and(LoginEvent::query()->where('user_id', $this->admin->getKey())->where('successful', true)->where('auth_method', 'admin_panel')->count())
        ->toBe(1);

    Notification::assertNotSentTo($this->admin, AdminPanelSignInCodeNotification::class);

    $this->get('/admin')->assertOk();
});

it('lets a panel session without a passed code through while the switch is off', function (): void {
    switchAdminSecondFactor(false);

    $guard = Auth::guard('admin');
    assert($guard instanceof SessionGuard);
    $guard->setUser($this->admin);

    expect(app(AdminSecondFactorSession::class)->passedFor(session()->driver(), $this->admin))->toBeFalse();

    $this->get('/admin')->assertOk();

    expect(Auth::guard('admin')->id())->toBe($this->admin->getKey());
});

it('keeps the wrong-password refusal and the account lockout when the switch is off', function (): void {
    switchAdminSecondFactor(false);

    signInAdminWithPassword($this->admin, 'wrong-password')
        ->assertHasErrors(['data.login']);

    expect(Auth::guard('admin')->check())->toBeFalse();

    $limiter = app(AuthRateLimiterService::class);

    foreach (range(1, 20) as $attempt) {
        $limiter->recordFailedLogin($this->admin->email);
    }

    signInAdminWithPassword($this->admin)
        ->assertHasErrors(['data.login']);

    expect(Auth::guard('admin')->check())->toBeFalse();

    Notification::assertNotSentTo($this->admin, AdminPanelSignInCodeNotification::class);
});

it('demands and mails the code when the switch is on', function (): void {
    switchAdminSecondFactor(true);

    signInAdminWithPassword($this->admin)
        ->assertHasNoFormErrors()
        ->assertSet('userUndertakingMultiFactorAuthentication', fn (?string $value): bool => filled($value));

    expect(Auth::guard('admin')->check())->toBeFalse();

    Notification::assertSentToTimes($this->admin, AdminPanelSignInCodeNotification::class, 1);
});

it('sends a session signed in while the switch was off back through the code once it is on again', function (): void {
    switchAdminSecondFactor(false);

    signInAdminWithPassword($this->admin)->assertHasNoErrors();

    $this->get('/admin')->assertOk();

    switchAdminSecondFactor(true);

    $this->get('/admin')->assertRedirect('/admin/login');

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('demands the code when the switch key is absent from the configuration', function (): void {
    config(['admin.second_factor' => []]);

    signInAdminWithPassword($this->admin)
        ->assertSet('userUndertakingMultiFactorAuthentication', fn (?string $value): bool => filled($value));

    expect(Auth::guard('admin')->check())->toBeFalse();

    Notification::assertSentToTimes($this->admin, AdminPanelSignInCodeNotification::class, 1);
});

function adminConfigWithSecondFactorEnv(?string $value): array
{
    $key = 'ADMIN_EMAIL_SECOND_FACTOR_ENABLED';
    $saved = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];

    unset($_SERVER[$key], $_ENV[$key]);
    putenv($key);

    if ($value !== null) {
        $_SERVER[$key] = $value;
        $_ENV[$key] = $value;
        putenv($key.'='.$value);
    }

    try {
        return require config_path('admin.php');
    } finally {
        unset($_SERVER[$key], $_ENV[$key]);
        putenv($key);

        if ($saved[0] !== null) {
            $_SERVER[$key] = $saved[0];
        }

        if ($saved[1] !== null) {
            $_ENV[$key] = $saved[1];
        }

        if ($saved[2] !== false) {
            putenv($key.'='.$saved[2]);
        }
    }
}

it('reads the switch fail-closed from the environment', function (?string $value, bool $enabled): void {
    expect(adminConfigWithSecondFactorEnv($value)['second_factor']['email_enabled'])->toBe($enabled);
})->with([
    'unset' => [null, true],
    'blank' => ['', true],
    'null' => ['null', true],
    'typo' => ['flase', true],
    'true' => ['true', true],
    'false' => ['false', false],
    'zero' => ['0', false],
    'off' => ['off', false],
]);
