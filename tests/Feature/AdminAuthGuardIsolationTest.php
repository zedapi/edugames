<?php

use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('admin.impersonation.administrator_actor_id', 9_999_999);
});

function impersonationRequest(User $target): Request
{
    $request = Request::create('/admin/users/'.$target->getKey());
    $request->setLaravelSession(app('session.store'));
    app('session.store')->start();

    return $request;
}

it('keeps a web-only session from reaching the admin panel even for an admin account', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->get('/admin')
        ->assertRedirect();

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('authenticates the admin guard independently of the web guard', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();

    $this->followingRedirects()
        ->actingAs($admin, 'admin')
        ->get('/admin')
        ->assertOk();

    expect(Auth::guard('admin')->id())->toBe($admin->getKey())
        ->and(Auth::guard('web')->check())->toBeFalse();
});

it('logs the target user into the web guard when a superadmin starts impersonation from the panel', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create();

    $this->actingAs($superadmin, 'admin');

    app(AdminImpersonationService::class)->start(impersonationRequest($target), $superadmin, $target);

    expect(Auth::guard('web')->id())->toBe($target->getKey())
        ->and(Auth::guard('admin')->id())->toBe($superadmin->getKey());
});

it('forbids a non-superadmin admin from starting impersonation', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();

    $this->actingAs($admin, 'admin');

    expect(fn () => app(AdminImpersonationService::class)->start(impersonationRequest($target), $admin, $target))
        ->toThrow(AuthorizationException::class);

    expect(Auth::guard('web')->check())->toBeFalse();
});
