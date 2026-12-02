<?php

use App\Models\User;
use App\Models\UserAuditLog;
use App\Models\UserDevice;
use App\Services\Audit\UserAuditLogService;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Auth\AuthEventLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

it('does not record authenticated state changing requests automatically', function (): void {
    Route::post('/audit-probe', fn () => response('ok', 201))
        ->middleware('web');

    $user = User::factory()->create();

    $this
        ->actingAs($user)
        ->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.15',
            'HTTP_USER_AGENT' => 'Audit Probe Browser',
        ])
        ->post('/audit-probe', [
            'password' => 'should-not-be-stored',
            'token' => 'secret-token',
        ])
        ->assertCreated();

    expect(UserAuditLog::query()->where('user_id', $user->getKey())->count())->toBe(0);
});

it('records explicit business audit events without raw request data', function (): void {
    Route::post('/audit-probe-action', function (Request $request, UserAuditLogService $audit) {
        $audit->recordAction($request->user(), 'material.saved.created', $request, [
            'entity_type' => 'saved_item',
            'entity_id' => 55,
            'uuid' => 'b4ab1a3f-cdb7-46a9-b73f-0b8c80bb6d2c',
            'item_type' => 'worksheet',
            'visibility' => 'private',
            'password' => 'should-not-be-stored',
            'token' => 'secret-token',
        ], 201);

        return response('ok', 201);
    })->middleware('web');

    $user = User::factory()->create();

    $this
        ->actingAs($user)
        ->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.15',
            'HTTP_USER_AGENT' => 'Audit Probe Browser',
        ])
        ->post('/audit-probe-action')
        ->assertCreated();

    $log = UserAuditLog::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($log->action)->toBe('material.saved.created')
        ->and($log->method)->toBe('POST')
        ->and($log->path)->toBe('audit-probe-action')
        ->and($log->status_code)->toBe(201)
        ->and($log->ip_hash)->toBe(hash('sha256', '203.0.113.15'))
        ->and($log->user_agent_hash)->toBe(hash('sha256', 'Audit Probe Browser'))
        ->and($log->metadata)->toMatchArray([
            'entity_type' => 'saved_item',
            'entity_id' => 55,
            'uuid' => 'b4ab1a3f-cdb7-46a9-b73f-0b8c80bb6d2c',
            'item_type' => 'worksheet',
            'visibility' => 'private',
        ])
        ->and(json_encode($log->metadata))->not->toContain('should-not-be-stored')
        ->and(json_encode($log->metadata))->not->toContain('secret-token');
});

it('separates a cookie-restored session from an interactive sign-in', function (): void {
    $user = User::factory()->create();
    $request = Request::create('/broadcasting/auth', 'POST', server: [
        'REMOTE_ADDR' => '203.0.113.15',
        'HTTP_USER_AGENT' => 'Audit Probe Browser',
    ]);
    $request->setUserResolver(fn (): User => $user);

    $events = app(AuthEventLogger::class);
    $events->loginAttempt($request, $user, $user->email, true, authMethod: 'remember_cookie');
    $events->loginAttempt($request, $user, $user->email, true, authMethod: 'password');
    $events->loginAttempt($request, $user, $user->email, true, authMethod: 'registration');

    expect(UserAuditLog::query()->where('user_id', $user->getKey())->orderBy('id')->pluck('action')->all())
        ->toBe(['auth.session.restored', 'auth.login.success', 'auth.registration.completed']);
});

it('audits ending another session', function (): void {
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');

    $user = User::factory()->create();
    $userAgent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_4) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

    DB::table('sessions')->insert([
        'id' => 'audited-revoke-session',
        'user_id' => $user->getKey(),
        'ip_address' => '10.10.10.80',
        'user_agent' => $userAgent,
        'payload' => 'test-payload',
        'last_activity' => now()->subMinutes(5)->timestamp,
    ]);

    $device = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'audited-revoke-session',
        'device_name' => 'Chrome 135.0 on macOS',
        'user_agent_hash' => hash('sha256', $userAgent),
        'ip_hash' => hash('sha256', '10.10.10.80'),
        'last_used_at' => now()->subMinutes(5),
    ]);

    actingAsRecently($this, $user)
        ->withHeaders(browserApiHeaders())
        ->deleteJson("/api/v1/me/devices/{$device->getKey()}")
        ->assertOk();

    $log = UserAuditLog::query()
        ->where('user_id', $user->getKey())
        ->where('action', 'auth.session.revoked')
        ->firstOrFail();

    expect($log->metadata)->toMatchArray([
        'entity_type' => 'user_device',
        'entity_id' => $device->getKey(),
    ]);
});

it('audits ending every other session', function (): void {
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');

    $user = User::factory()->create();

    actingAsRecently($this, $user)
        ->withHeaders(browserApiHeaders())
        ->deleteJson('/api/v1/me/devices')
        ->assertOk();

    expect(UserAuditLog::query()
        ->where('user_id', $user->getKey())
        ->where('action', 'auth.session.revoked_others')
        ->exists())->toBeTrue();
});

it('ties every row a single request writes to one correlation id', function (): void {
    Route::post('/audit-probe-correlated', function (Request $request, UserAuditLogService $audit) {
        $audit->recordAction($request->user(), 'material.saved.created', $request);
        $audit->recordAction($request->user(), 'material.saved.updated', $request);

        return response('ok');
    })->middleware('web');

    $user = User::factory()->create();

    $this->actingAs($user)->post('/audit-probe-correlated')->assertOk();

    $requestIds = UserAuditLog::query()->where('user_id', $user->getKey())->pluck('request_id');

    expect($requestIds)->toHaveCount(2)
        ->and($requestIds->first())->not->toBeNull()
        ->and($requestIds->unique())->toHaveCount(1);
});

it('records the impersonator as the actor and the impersonated account as the subject', function (): void {
    Route::post('/audit-probe-impersonated', function (Request $request, UserAuditLogService $audit) {
        $audit->recordAction($request->user(), 'profile.details.updated', $request);

        return response('ok');
    })->middleware('web');

    $subject = User::factory()->create();
    $admin = User::factory()->create();

    $this->actingAs($subject)
        ->withSession([AdminImpersonationService::SESSION_IMPERSONATOR_ID => $admin->getKey()])
        ->post('/audit-probe-impersonated')
        ->assertOk();

    $log = UserAuditLog::query()->where('user_id', $subject->getKey())->firstOrFail();

    expect($log->getAttribute('actor_user_id'))->toBe($admin->getKey());
});

it('records the account itself as the actor outside an impersonated session', function (): void {
    $user = User::factory()->create();

    app(UserAuditLogService::class)->record($user, 'notification.telegram.linked');

    $log = UserAuditLog::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($log->getAttribute('actor_user_id'))->toBe($user->getKey());
});

it('leaves the status code empty when the writer never observed one', function (): void {
    Route::post('/audit-probe-status', function (Request $request, UserAuditLogService $audit) {
        $audit->recordAction($request->user(), 'profile.avatar.updated', $request);

        return response('ok');
    })->middleware('web');

    $user = User::factory()->create();

    $this->actingAs($user)->post('/audit-probe-status')->assertOk();

    expect(UserAuditLog::query()->where('user_id', $user->getKey())->firstOrFail()->status_code)->toBeNull();
});

it('refuses to modify or delete an audit row', function (): void {
    $user = User::factory()->create();

    app(UserAuditLogService::class)->record($user, 'auth.logout');

    $log = UserAuditLog::query()->where('user_id', $user->getKey())->firstOrFail();

    expect(fn () => $log->update(['action' => 'auth.login.success']))->toThrow(RuntimeException::class)
        ->and(fn () => $log->delete())->toThrow(RuntimeException::class)
        ->and(UserAuditLog::query()->where('user_id', $user->getKey())->firstOrFail()->action)->toBe('auth.logout');
});
