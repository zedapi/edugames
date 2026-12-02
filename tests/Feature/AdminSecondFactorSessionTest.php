<?php

use App\Filament\Pages\Auth\AdminLogin;
use App\Models\User;
use App\Services\Auth\AdminSecondFactorSession;
use App\Services\Auth\RememberCookieLifetime;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = User::factory()->admin()->create([
        'password' => Hash::make('correct-password'),
        'remember_token' => 'pre-deploy-remember',
    ]);
});

function adminGuardWithoutSecondFactor(User $admin): void
{
    $guard = Auth::guard('admin');
    assert($guard instanceof SessionGuard);
    $guard->setUser($admin);
}

it('sends a panel session that never passed the e-mail code back to the login', function (): void {
    adminGuardWithoutSecondFactor($this->admin);

    $this->get('/admin')->assertRedirect('/admin/login');

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('sends a remember-me restore back through the e-mail code', function (): void {
    $guard = Auth::guard('admin');
    assert($guard instanceof SessionGuard);

    $recaller = implode('|', [
        $this->admin->getAuthIdentifier(),
        $this->admin->getRememberToken(),
        $guard->hashPasswordForCookie($this->admin->getAuthPassword()),
    ]);
    $issuedAt = now()->timestamp;

    $this->withCookies([
        $guard->getRecallerName() => $recaller,
        app(RememberCookieLifetime::class)->markerName($guard) => json_encode([
            'version' => 1,
            'user_id' => (string) $this->admin->getAuthIdentifier(),
            'issued_at' => $issuedAt,
            'expires_at' => $issuedAt + 86400,
            'recaller_fingerprint' => hash_hmac('sha256', $recaller, (string) config('app.key')),
        ], JSON_THROW_ON_ERROR),
    ])->get('/admin')->assertRedirect('/admin/login');

    expect(Auth::guard('admin')->check())->toBeFalse()
        ->and($this->admin->fresh()->getRememberToken())->toBe('pre-deploy-remember');
});

it('does not accept a second factor another account passed in the same session', function (): void {
    $other = User::factory()->admin()->create();

    $this->withSession(['admin_panel.second_factor' => ['user_id' => (string) $other->getKey(), 'passed_at' => now()->timestamp]]);
    adminGuardWithoutSecondFactor($this->admin);

    $this->get('/admin')->assertRedirect('/admin/login');

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('lets a session that passed the e-mail code reach the dashboard', function (): void {
    app()->rebinding('request', function ($app, Request $request): void {
        $request->setLaravelSession($app['session.store']);
    });

    $code = fixAdminPanelSignInCode();

    Livewire::test(AdminLogin::class)
        ->fillForm(['login' => $this->admin->email, 'password' => 'correct-password'])
        ->call('authenticate')
        ->set('data.multiFactor.email_code.code', $code)
        ->call('authenticate')
        ->assertHasNoErrors();

    $this->get('/admin')->assertOk();

    expect(Auth::guard('admin')->id())->toBe($this->admin->getKey());
});

it('refuses a Livewire update from a panel session that never passed the e-mail code', function (): void {
    $this->withSession([AdminSecondFactorSession::SESSION_KEY => ['user_id' => (string) $this->admin->getKey(), 'passed_at' => now()->timestamp]]);
    adminGuardWithoutSecondFactor($this->admin);

    $page = $this->get('/admin')->assertOk()->getContent();
    $snapshot = htmlspecialchars_decode((string) str($page)->betweenFirst('wire:snapshot="', '"'), ENT_QUOTES);

    expect(json_decode($snapshot, true))->toHaveKey('memo.path');

    $update = fn () => $this->withHeaders(['X-Livewire' => 'true'])
        ->postJson(EndpointResolver::updatePath(), [
            '_token' => csrf_token(),
            'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => [], 'metadata' => []]]]],
        ]);

    $update()->assertOk()->assertJsonStructure(['components' => [['snapshot', 'effects']]]);

    app(AdminSecondFactorSession::class)->forget(session()->driver());
    Livewire::flushState();

    $refused = $update();

    $refused->assertRedirect('/admin/login');

    expect($refused->getContent())->not->toContain('"components"')
        ->and(Auth::guard('admin')->check())->toBeFalse();
});
