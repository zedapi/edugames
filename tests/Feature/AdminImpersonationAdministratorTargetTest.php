<?php

use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('broadcasting.default', 'null');
    $this->seed(RolesAndPermissionsSeeder::class);
});

function administratorTargetRequest(User $target): Request
{
    $request = Request::create('/admin/users/'.$target->getKey());
    $request->setLaravelSession(app('session.store'));
    app('session.store')->start();

    return $request;
}

function administratorTargetSuperadmin(): User
{
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    return $superadmin;
}

it('ships with the owner account as the only actor that may enter as an administrator', function (): void {
    expect((int) config('admin.impersonation.administrator_actor_id'))->toBe(2);
});

it('forbids a superadmin who is not the owner account from entering as another administrator', function (): void {
    $superadmin = administratorTargetSuperadmin();
    $owner = administratorTargetSuperadmin();
    $target = User::factory()->admin()->create();

    config()->set('admin.impersonation.administrator_actor_id', $owner->getKey());

    expect($target->hasAdminAccess())->toBeTrue()
        ->and($superadmin->can('update', $target))->toBeTrue()
        ->and(app(AdminImpersonationService::class)->mayImpersonate($superadmin, $target))->toBeFalse();

    expect(fn () => app(AdminImpersonationService::class)
        ->start(administratorTargetRequest($target), $superadmin, $target))
        ->toThrow(AuthorizationException::class);

    expect(Auth::guard('web')->check())->toBeFalse();
});

it('lets the owner account enter as another administrator', function (): void {
    $owner = administratorTargetSuperadmin();
    $target = User::factory()->admin()->create();

    config()->set('admin.impersonation.administrator_actor_id', $owner->getKey());

    $redirect = app(AdminImpersonationService::class)
        ->start(administratorTargetRequest($target), $owner, $target);

    expect(app(AdminImpersonationService::class)->mayImpersonate($owner, $target))->toBeTrue()
        ->and(Auth::guard('web')->id())->toBe($target->getKey())
        ->and($redirect)->toContain('/dashboard');
});

it('forbids a superadmin from entering as the owner account', function (): void {
    $superadmin = administratorTargetSuperadmin();
    $owner = User::factory()->create();

    config()->set('admin.impersonation.administrator_actor_id', $owner->getKey());

    expect($owner->hasAdminAccess())->toBeFalse()
        ->and(app(AdminImpersonationService::class)->mayImpersonate($superadmin, $owner))->toBeFalse();

    expect(fn () => app(AdminImpersonationService::class)
        ->start(administratorTargetRequest($owner), $superadmin, $owner))
        ->toThrow(AuthorizationException::class);

    expect(Auth::guard('web')->check())->toBeFalse();
});

it('refuses every impersonation when no owner account is configured', function (): void {
    $superadmin = administratorTargetSuperadmin();
    $administrator = User::factory()->admin()->create();
    $ordinary = User::factory()->create();

    config()->set('admin.impersonation.administrator_actor_id', 0);

    $service = app(AdminImpersonationService::class);

    expect($service->mayImpersonate($superadmin, $administrator))->toBeFalse()
        ->and($service->mayImpersonate($superadmin, $ordinary))->toBeFalse();

    expect(fn () => $service->start(administratorTargetRequest($administrator), $superadmin, $administrator))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $service->start(administratorTargetRequest($ordinary), $superadmin, $ordinary))
        ->toThrow(AuthorizationException::class);
});

it('refuses a banned actor and a deleted target', function (): void {
    $banned = administratorTargetSuperadmin();
    $banned->forceFill(['is_ban' => true])->save();
    $owner = administratorTargetSuperadmin();
    $target = User::factory()->create();

    config()->set('admin.impersonation.administrator_actor_id', $owner->getKey());

    $service = app(AdminImpersonationService::class);

    expect($service->mayImpersonate($banned, $target))->toBeFalse();

    expect(fn () => $service->start(administratorTargetRequest($target), $banned, $target))
        ->toThrow(AuthorizationException::class);

    $target->delete();

    expect($service->mayImpersonate($owner, $target))->toBeFalse();

    expect(fn () => $service->start(administratorTargetRequest($target), $owner, $target))
        ->toThrow(AuthorizationException::class);

    expect(Auth::guard('web')->check())->toBeFalse();
});

it('still lets a superadmin who is not the owner account enter as an ordinary user', function (): void {
    $superadmin = administratorTargetSuperadmin();
    $owner = administratorTargetSuperadmin();
    $target = User::factory()->create();
    $target->assignRole(config('admin.roles.user'));

    config()->set('admin.impersonation.administrator_actor_id', $owner->getKey());

    $redirect = app(AdminImpersonationService::class)
        ->start(administratorTargetRequest($target), $superadmin, $target);

    expect($target->hasAdminAccess())->toBeFalse()
        ->and(Auth::guard('web')->id())->toBe($target->getKey())
        ->and($redirect)->toContain('/dashboard');
});

it('re-checks the administrator rule at redemption rather than trusting the issued token', function (): void {
    config([
        'admin.panel.domain' => 'admin.impersonation.test',
        'app.url' => 'http://localhost',
        'app.public_url' => 'http://localhost',
    ]);

    $owner = administratorTargetSuperadmin();
    $target = User::factory()->admin()->create();

    config()->set('admin.impersonation.administrator_actor_id', $owner->getKey());

    $url = app(AdminImpersonationService::class)
        ->start(administratorTargetRequest($target), $owner, $target);

    $token = (string) Str::afterLast($url, '/');

    expect($token)->not->toBe('')
        ->and($url)->toContain('/impersonation/enter/');

    config()->set('admin.impersonation.administrator_actor_id', 0);

    expect(fn () => app(AdminImpersonationService::class)
        ->redeem(administratorTargetRequest($target), $token))
        ->toThrow(AuthorizationException::class);

    expect(Auth::guard('web')->check())->toBeFalse();
});
