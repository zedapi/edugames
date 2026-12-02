<?php

use App\Filament\Pages\Auth\AdminLogin;
use App\Http\Middleware\SyncAuthenticatedDevice;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Auth\DeviceSessionService;
use App\Services\Auth\SessionRevocationPolicy;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const ADMIN_DEVICE_TEST_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

beforeEach(function (): void {
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');
});

function revokedFingerprintDevice(User $user, string $sessionId): UserDevice
{
    return UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $sessionId,
        'device_name' => 'Chrome 135.0 on Windows',
        'user_agent_hash' => hash('sha256', ADMIN_DEVICE_TEST_UA),
        'ip_hash' => hash('sha256', '127.0.0.1'),
        'last_used_at' => now()->subMinute(),
        'revoked_at' => now()->subMinute(),
    ]);
}

it('does not lock a fresh admin session out because of a revoked site fingerprint', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->admin()->create();

    revokedFingerprintDevice($admin, 'old-site-session');

    $this->followingRedirects()
        ->actingAs($admin, 'admin')
        ->withHeader('User-Agent', ADMIN_DEVICE_TEST_UA)
        ->get('/admin')
        ->assertOk();

    expect(Auth::guard('admin')->check())->toBeTrue();
});

it('bounces an exactly revoked admin session and flashes a visible notification', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->admin()->create();

    $request = Request::create('/admin', 'GET');
    $session = app('session.store');
    $session->start();
    $request->setLaravelSession($session);
    $route = new RoutingRoute(['GET'], '/admin', []);
    $route->name('filament.'.config('admin.panel.id').'.pages.dashboard');
    $request->setRouteResolver(fn () => $route);

    Auth::shouldUse('admin');
    Auth::guard('admin')->setUser($admin);

    UserDevice::query()->create([
        'user_id' => $admin->getKey(),
        'session_id' => $session->getId(),
        'device_name' => 'Admin browser',
        'last_used_at' => now(),
        'revoked_at' => now(),
    ]);

    $response = app(SyncAuthenticatedDevice::class)->handle($request, fn () => response('next'));

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toContain('/admin/login')
        ->and(Auth::guard('admin')->check())->toBeFalse()
        ->and(session()->get('filament.notifications'))->not->toBeEmpty();
});

it('does not lock a fresh web session out because of a revoked fingerprint from an earlier logout', function (): void {
    $user = User::factory()->create();

    revokedFingerprintDevice($user, 'old-web-session');

    $this->actingAs($user)
        ->withHeaders(trustedBrowserContextHeaders(['User-Agent' => ADMIN_DEVICE_TEST_UA]))
        ->getJson('/api/v1/me/devices')
        ->assertOk();

    expect(Auth::guard('web')->check())->toBeTrue();
});

it('keeps the fingerprint kill switch on when sessions are not stored in the database', function (): void {
    config()->set('session.driver', 'file');

    $user = User::factory()->create();
    $device = revokedFingerprintDevice($user, 'file-driver-session');

    $revoked = app(DeviceSessionService::class)->isCurrentSessionRevoked(
        tap(Request::create('/', 'GET', server: ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => ADMIN_DEVICE_TEST_UA]), function (Request $request) use ($user, $device): void {
            $session = app('session.store');
            $session->setId($device->session_id.'-other');
            $session->start();
            $request->setLaravelSession($session);
            $request->setUserResolver(fn () => $user);
        }),
        $user,
        exactSessionOnly: true,
    );

    expect($revoked)->toBeTrue();
});

it('stamps the sign-in time on a panel login so the revocation freshness gate applies', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->admin()->create();

    // Livewire's test harness skips middleware, so StartSession never runs.
    app()->rebinding('request', function ($app, Request $request): void {
        $request->setLaravelSession($app['session.store']);
    });

    $code = fixAdminPanelSignInCode();

    Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $admin->email,
            'password' => 'password',
        ])
        ->call('authenticate')
        ->set('data.multiFactor.email_code.code', $code)
        ->call('authenticate');

    $device = UserDevice::query()->where('user_id', $admin->getKey())->sole();

    $request = Request::create('/admin', 'GET');
    $request->setLaravelSession(app('session.store'));

    expect($device->signed_in_at)->not->toBeNull()
        ->and($device->session_id)->toBe(app('session.store')->getId())
        ->and(app(SessionRevocationPolicy::class)->availableAt($request, $admin))->not->toBeNull()
        ->and(app(SessionRevocationPolicy::class)->allowsRevokingOtherSessions($request, $admin))->toBeFalse();
});

it('keeps fingerprint matching for admin checks when sessions are not database-backed', function (): void {
    config()->set('session.driver', 'file');

    $user = User::factory()->create();

    revokedFingerprintDevice($user, 'another-session');

    $request = Request::create('/admin', 'GET');
    $request->headers->set('User-Agent', ADMIN_DEVICE_TEST_UA);
    $session = app('session.store');
    $session->start();
    $request->setLaravelSession($session);

    expect(app(DeviceSessionService::class)->isCurrentSessionRevoked($request, $user, exactSessionOnly: true))->toBeTrue();
});
