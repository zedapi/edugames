<?php

use App\Models\AdminAuditLog;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Auth\AdminUserManagementService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    config()->set('broadcasting.default', 'null');
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');
});

function seedManagedUserSession(User $user): void
{
    $sessionId = 'admin-role-mgmt-session-'.$user->getKey();
    $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '10.20.30.40',
        'user_agent' => $userAgent,
        'payload' => 'test-payload',
        'last_activity' => now()->subMinutes(3)->timestamp,
    ]);

    UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $sessionId,
        'device_name' => 'Chrome 135.0 on Windows',
        'user_agent_hash' => hash('sha256', $userAgent),
        'ip_hash' => hash('sha256', '10.20.30.40'),
        'last_used_at' => now()->subMinutes(3),
    ]);
}

it('forbids a non-superadmin admin from changing a user role', function (): void {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    $adminRoleId = Role::query()->where('name', config('admin.roles.admin'))->value('id');

    expect(fn () => app(AdminUserManagementService::class)->syncPrimaryRole($admin, $target, $adminRoleId))
        ->toThrow(AuthorizationException::class);

    expect($target->fresh()->roles()->count())->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'user.roles_changed')->exists())->toBeFalse();
});

it('hides the superadmin role from the options a non-superadmin admin can assign', function (): void {
    $admin = User::factory()->admin()->create();
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    $service = app(AdminUserManagementService::class);
    $adminOptions = $service->roleOptionsFor($admin);
    $superadminOptions = $service->roleOptionsFor($superadmin);

    expect(in_array(config('admin.roles.superadmin'), $adminOptions, true))->toBeFalse()
        ->and(in_array(config('admin.roles.superadmin'), $superadminOptions, true))->toBeTrue();
});

it('lets a superadmin change a role, revokes sessions, audits and notifies the user', function (): void {
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create();
    seedManagedUserSession($target);
    $adminRoleId = Role::query()->where('name', config('admin.roles.admin'))->value('id');

    $result = app(AdminUserManagementService::class)->syncPrimaryRole($superadmin, $target, $adminRoleId);

    expect($result)->toBeTrue()
        ->and($target->fresh()->hasRole(config('admin.roles.admin')))->toBeTrue()
        ->and(DB::table('sessions')->where('user_id', $target->getKey())->count())->toBe(0)
        ->and(UserDevice::query()->where('user_id', $target->getKey())->whereNull('revoked_at')->count())->toBe(0)
        ->and(AdminAuditLog::query()
            ->where('action', 'user.roles_changed')
            ->where('target_user_id', $target->getKey())
            ->exists())->toBeTrue()
        ->and(NotificationRecipient::query()->where('user_id', $target->getKey())->exists())->toBeTrue();
});

it('bans a user, revokes every active session, records an audit log and notifies the user', function (): void {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    seedManagedUserSession($target);

    $result = app(AdminUserManagementService::class)->setBanState($admin, $target, true);

    expect($result)->toBeTrue()
        ->and($target->fresh()->isBanned())->toBeTrue()
        ->and(DB::table('sessions')->where('user_id', $target->getKey())->count())->toBe(0)
        ->and(UserDevice::query()->where('user_id', $target->getKey())->whereNull('revoked_at')->count())->toBe(0)
        ->and(AdminAuditLog::query()
            ->where('action', 'user.banned')
            ->where('target_user_id', $target->getKey())
            ->exists())->toBeTrue();

    $recipient = NotificationRecipient::query()
        ->where('user_id', $target->getKey())
        ->with('notification')
        ->first();

    expect($recipient)->not->toBeNull()
        ->and($recipient->notification->type)->toBe('error');
});

it('unbans a user and records an audit log with a success notification', function (): void {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create(['is_ban' => true]);

    $result = app(AdminUserManagementService::class)->setBanState($admin, $target, false);

    expect($result)->toBeFalse()
        ->and($target->fresh()->isBanned())->toBeFalse()
        ->and(AdminAuditLog::query()->where('action', 'user.unbanned')->exists())->toBeTrue();

    $recipient = NotificationRecipient::query()
        ->where('user_id', $target->getKey())
        ->with('notification')
        ->first();

    expect($recipient?->notification?->type)->toBe('success');
});

it('verifies a user, sets email_verified_at, audits and notifies the user', function (): void {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->unverified()->create(['is_verified' => false]);

    $result = app(AdminUserManagementService::class)->setVerifyState($admin, $target, true);

    expect($result)->toBeTrue()
        ->and($target->fresh()->isVerified())->toBeTrue()
        ->and($target->fresh()->email_verified_at)->not->toBeNull()
        ->and(AdminAuditLog::query()->where('action', 'user.verified')->exists())->toBeTrue()
        ->and(NotificationRecipient::query()->where('user_id', $target->getKey())->exists())->toBeTrue();
});
