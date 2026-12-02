<?php

use App\Filament\Pages\Auth\AdminLogin;
use App\Models\User;
use App\Services\Auth\AdminSecondFactorSession;
use App\Services\Auth\RememberCookieLifetime;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Cookie\QueueingFactory as CookieJar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Cookie;

uses(RefreshDatabase::class);

function adminRememberGuard(): SessionGuard
{
    $guard = Auth::guard('admin');

    assert($guard instanceof SessionGuard);

    return $guard;
}

function webRememberGuard(): SessionGuard
{
    $guard = Auth::guard('web');

    assert($guard instanceof SessionGuard);

    return $guard;
}

function adminRememberRecaller(User $admin): string
{
    return implode('|', [
        $admin->getAuthIdentifier(),
        $admin->getRememberToken(),
        adminRememberGuard()->hashPasswordForCookie($admin->getAuthPassword()),
    ]);
}

function adminRememberMarker(User $admin, string $recaller, int $issuedAt, int $expiresAt): string
{
    return json_encode([
        'version' => 1,
        'user_id' => (string) $admin->getAuthIdentifier(),
        'issued_at' => $issuedAt,
        'expires_at' => $expiresAt,
        'recaller_fingerprint' => hash_hmac('sha256', $recaller, (string) config('app.key')),
    ], JSON_THROW_ON_ERROR);
}

function adminSessionPassedSecondFactor(User $admin): void
{
    app(AdminSecondFactorSession::class)->markPassed(app('session')->driver(), $admin);
}

it('accepts an admin remember cookie while its bound lifetime marker is valid', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create(['remember_token' => 'admin-bounded-remember']);
    $guard = adminRememberGuard();
    $recaller = adminRememberRecaller($admin);
    $issuedAt = now()->timestamp;

    adminSessionPassedSecondFactor($admin);

    $this->withCookies([
        $guard->getRecallerName() => $recaller,
        app(RememberCookieLifetime::class)->markerName($guard) => adminRememberMarker($admin, $recaller, $issuedAt, $issuedAt + 86400),
    ])->followingRedirects()->get('/admin')->assertOk();

    expect(Auth::guard('admin')->id())->toBe($admin->getKey());
});

it('rejects an admin remember cookie whose bounded lifetime marker has expired', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create(['remember_token' => 'admin-expired-remember']);
    $guard = adminRememberGuard();
    $recallerName = $guard->getRecallerName();
    $recaller = adminRememberRecaller($admin);
    $markerName = app(RememberCookieLifetime::class)->markerName($guard);

    $this->withCookies([
        $recallerName => $recaller,
        $markerName => adminRememberMarker($admin, $recaller, now()->subDays(31)->timestamp, now()->subMinute()->timestamp),
    ])->get('/admin')
        ->assertRedirectContains('/admin/login')
        ->assertCookieExpired($recallerName)
        ->assertCookieExpired($markerName);

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('rejects an admin remember cookie that carries no lifetime marker', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create(['remember_token' => 'admin-legacy-remember']);
    $guard = adminRememberGuard();
    $recallerName = $guard->getRecallerName();

    $this->withCookie($recallerName, adminRememberRecaller($admin))
        ->get('/admin')
        ->assertRedirectContains('/admin/login')
        ->assertCookieExpired($recallerName);

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('refuses an admin remember cookie that is only covered by the web marker', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create(['remember_token' => 'admin-crossed-remember']);
    $guard = adminRememberGuard();
    $recallerName = $guard->getRecallerName();
    $recaller = adminRememberRecaller($admin);
    $issuedAt = now()->timestamp;

    $this->withCookies([
        $recallerName => $recaller,
        app(RememberCookieLifetime::class)->markerName(webRememberGuard()) => adminRememberMarker($admin, $recaller, $issuedAt, $issuedAt + 86400),
    ])->get('/admin')
        ->assertRedirectContains('/admin/login')
        ->assertCookieExpired($recallerName);

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('keeps a remembered web session and a remembered admin session alive on one panel request', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create(['remember_token' => 'admin-parallel-remember']);
    $adminGuard = adminRememberGuard();
    $webGuard = webRememberGuard();
    $lifetime = app(RememberCookieLifetime::class);
    $recaller = adminRememberRecaller($admin);
    $issuedAt = now()->timestamp;
    $marker = adminRememberMarker($admin, $recaller, $issuedAt, $issuedAt + 86400);
    adminSessionPassedSecondFactor($admin);

    $this->withCookies([
        $adminGuard->getRecallerName() => $recaller,
        $lifetime->markerName($adminGuard) => $marker,
        $webGuard->getRecallerName() => $recaller,
        $lifetime->markerName($webGuard) => $marker,
    ])->followingRedirects()->get('/admin')
        ->assertOk()
        ->assertCookieMissing($adminGuard->getRecallerName())
        ->assertCookieMissing($lifetime->markerName($adminGuard))
        ->assertCookieMissing($webGuard->getRecallerName())
        ->assertCookieMissing($lifetime->markerName($webGuard));

    expect(Auth::guard('admin')->id())->toBe($admin->getKey());
});

it('issues an admin-scoped lifetime marker when the panel login is remembered', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();

    app()->rebinding('request', function ($app, Request $request): void {
        $request->setLaravelSession($app['session.store']);
    });

    $code = fixAdminPanelSignInCode();

    Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $admin->email,
            'password' => 'password',
            'remember' => true,
        ])
        ->call('authenticate')
        ->set('data.multiFactor.email_code.code', $code)
        ->call('authenticate');

    $guard = adminRememberGuard();
    $lifetime = app(RememberCookieLifetime::class);
    $markerName = $lifetime->markerName($guard);

    $queued = collect(app(CookieJar::class)->getQueuedCookies())
        ->keyBy(fn (Cookie $cookie): string => $cookie->getName());

    expect($markerName)->not->toBe($lifetime->markerName(webRememberGuard()))
        ->and($queued->has($guard->getRecallerName()))->toBeTrue()
        ->and($queued->has($markerName))->toBeTrue();

    $marker = json_decode((string) $queued->get($markerName)?->getValue(), true);

    expect($marker['user_id'])->toBe((string) $admin->getKey())
        ->and($marker['expires_at'] - $marker['issued_at'])
        ->toBe(config('edugames.security.remember_me_days') * 86400);
});
