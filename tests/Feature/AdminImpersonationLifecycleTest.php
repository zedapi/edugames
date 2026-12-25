<?php

use App\Models\AdminAuditLog;
use App\Models\RefundRequest;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Auth\AuthenticatedSessionService;
use App\Services\Auth\DeviceSessionService;
use App\Services\Billing\SupportRefundRequestService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Billing\RefundRequestTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('broadcasting.default', 'null');
    config()->set('admin.impersonation.administrator_actor_id', 9_999_999);
});

function impersonationStartRequest(User $target): Request
{
    $request = Request::create('/admin/users/'.$target->getKey());
    $request->setLaravelSession(app('session.store'));
    app('session.store')->start();

    return $request;
}

function impersonationActiveSession(User $impersonator, User $webUser, string $returnUrl): Request
{
    $request = Request::create('/uz/impersonation/leave', 'POST');
    $request->setLaravelSession(app('session.store'));
    app('session.store')->start();

    Auth::guard('web')->login($webUser);
    $request->setUserResolver(fn () => Auth::guard('web')->user());

    $request->session()->put(impersonationSession($impersonator, $webUser, [
        'admin.impersonation_return_url' => $returnUrl,
    ]));

    return $request;
}

it('records an audit log when a superadmin starts impersonation', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create();

    $redirect = app(AdminImpersonationService::class)
        ->start(impersonationStartRequest($target), $superadmin, $target);

    expect(Auth::guard('web')->id())->toBe($target->getKey())
        ->and($redirect)->toContain('/dashboard')
        ->and(AdminAuditLog::query()
            ->where('action', 'user.impersonation_started')
            ->where('actor_user_id', $superadmin->getKey())
            ->where('target_user_id', $target->getKey())
            ->exists())->toBeTrue();
});

it('forbids a superadmin from impersonating themselves', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    expect(fn () => app(AdminImpersonationService::class)
        ->start(impersonationStartRequest($superadmin), $superadmin, $superadmin))
        ->toThrow(AuthorizationException::class);

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(AdminAuditLog::query()->where('action', 'user.impersonation_started')->exists())->toBeFalse();
});

it('restores the impersonator session and records an audit log on stop', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create();

    $returnUrl = url('/admin/users/'.$target->getKey());
    $request = impersonationActiveSession($superadmin, $target, $returnUrl);

    $redirect = app(AdminImpersonationService::class)->stop($request);

    expect(Auth::guard('web')->id())->toBe($superadmin->getKey())
        ->and($request->session()->get('admin.impersonator_id'))->toBeNull()
        ->and($redirect)->toBe($returnUrl)
        ->and(AdminAuditLog::query()
            ->where('action', 'user.impersonation_stopped')
            ->where('actor_user_id', $superadmin->getKey())
            ->exists())->toBeTrue();
});

it('neutralizes an off-panel return url to prevent open redirects on stop', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create();

    $request = impersonationActiveSession($superadmin, $target, 'https://evil.example.com/phishing');

    $redirect = app(AdminImpersonationService::class)->stop($request);

    expect($redirect)->not->toContain('evil.example.com')
        ->and($redirect)->toContain('/admin')
        ->and(Auth::guard('web')->id())->toBe($superadmin->getKey());
});

it('logs out to the login page when the impersonator no longer has admin access', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $formerSuperadmin = User::factory()->create();
    $target = User::factory()->create();

    $request = impersonationActiveSession($formerSuperadmin, $target, url('/admin'));
    $formerSuperadmin->syncRoles([]);

    $redirect = app(AdminImpersonationService::class)->stop($request);

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and($redirect)->toContain('/login')
        ->and(AdminAuditLog::query()->where('action', 'user.impersonation_stopped')->exists())->toBeFalse();
});

it('redirects back to the panel when leaving without an active impersonation session', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/impersonation/leave')
        ->assertRedirect(url('/'.trim((string) config('admin.panel.path', 'admin'), '/')));
});

it('blocks critical account and billing actions while preserving the original actor in audit', function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create();

    // A browser is sent back to the page it came from with the reason; the block
    // itself is unchanged, so the action never runs either way. The plan the seeder
    // published is selectable, so the absent session key is the refusal itself and
    // not a 404 on an empty catalogue.
    $this->actingAs($target)
        ->withSession(impersonationSession($superadmin, $target))
        ->post('/uz/checkout/select', ['plan_code' => 'premium'])
        ->assertRedirect()
        ->assertSessionMissing('billing.selected_plan_code')
        ->assertSessionHas('impersonation_blocked', __('common.impersonation.blocked'));

    // The reason has to reach the page, not just the session: an error bag no layout
    // renders made a blocked action look exactly like a successful one.
    $this->actingAs($target)
        ->withSession(impersonationSession($superadmin, $target, [
            'impersonation_blocked' => __('common.impersonation.blocked'),
        ]))
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee(__('common.impersonation.blocked'));

    // An API caller still gets the hard 403 the boundary has always answered.
    $this->actingAs($target)
        ->withSession(impersonationSession($superadmin, $target))
        ->postJson('/uz/checkout/select', ['plan_code' => 'premium'])
        ->assertForbidden()
        ->assertSessionMissing('billing.selected_plan_code');

    $audit = AdminAuditLog::query()
        ->where('action', 'user.impersonation_critical_action_blocked')
        ->firstOrFail();

    expect($audit->summary)->toBe(__('admin.audit.summaries.impersonation_critical_action_blocked'));

    expect($audit->actor_user_id)->toBe($superadmin->getKey())
        ->and($audit->target_user_id)->toBe($target->getKey())
        ->and(data_get($audit->context, 'impersonated_session'))->toBeTrue()
        ->and(data_get($audit->context, 'impersonated_subject_id'))->toBe($target->getKey());
});

it('refuses to restore the impersonator when the session subject is no longer the impersonated target', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create();
    $stranger = User::factory()->create();

    $request = impersonationActiveSession($superadmin, $target, url('/admin/users/'.$target->getKey()));

    Auth::guard('web')->login($stranger);

    Log::spy();

    $redirect = app(AdminImpersonationService::class)->stop($request);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'admin.impersonation.stop_refused'
            && ($context['reason'] ?? null) === 'target_mismatch'
            && ($context['impersonator_id'] ?? null) === $superadmin->getKey())
        ->once();

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and($redirect)->toContain('/login')
        ->and(AdminAuditLog::query()->where('action', 'user.impersonation_stopped')->exists())->toBeFalse();
});

it('clears impersonation state from the session on an explicit login', function (): void {
    Notification::fake();
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create();
    $stranger = User::factory()->create();

    $request = impersonationActiveSession($superadmin, $target, url('/admin'));

    app(AuthenticatedSessionService::class)->login($request, $stranger, false, 'password');

    expect(app(AdminImpersonationService::class)->isActive($request))->toBeFalse()
        ->and($request->session()->get('admin.impersonator_id'))->toBeNull()
        ->and($request->session()->get('admin.impersonator_name'))->toBeNull()
        ->and($request->session()->get('admin.impersonation_target_id'))->toBeNull()
        ->and($request->session()->get('admin.impersonation_return_url'))->toBeNull();
});

it('blocks a username change through the profile api while impersonating', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create(['username' => 'target_handle']);

    $this->actingAs($target)
        ->withSession(impersonationSession($superadmin, $target))
        ->withHeaders(trustedBrowserApiHeaders())
        ->patchJson('/api/v1/me/profile', [
            'name' => $target->name,
            'username' => 'stolen_handle',
            'country_id' => null,
        ])
        ->assertForbidden();

    expect($target->fresh()?->username)->toBe('target_handle');

    $audit = AdminAuditLog::query()
        ->where('action', 'user.impersonation_critical_action_blocked')
        ->firstOrFail();

    expect($audit->actor_user_id)->toBe($superadmin->getKey())
        ->and($audit->target_user_id)->toBe($target->getKey())
        ->and(data_get($audit->context, 'route'))->toBe('api.me.profile.update');
});

it('blocks the password confirmation challenge while impersonating', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create(['password_changed_at' => now()->subMonth()]);
    $hash = (string) $target->password;

    $this->actingAs($target)
        ->withSession(impersonationSession($superadmin, $target))
        ->post('/uz/confirm-password', ['password' => 'password'])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionMissing('recent_auth_confirmed')
        ->assertSessionHas('impersonation_blocked', __('common.impersonation.blocked'));

    $this->actingAs($target)
        ->withSession(impersonationSession($superadmin, $target))
        ->post('/uz/confirm-password', ['password' => 'wrong-password'])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('impersonation_blocked', __('common.impersonation.blocked'));

    expect((string) $target->fresh()?->password)->toBe($hash);
});

it('blocks a refund request filed through an impersonated session', function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    ['user' => $target, 'payment' => $payment] = RefundRequestTestSupport::scenario();

    $this->actingAs($target)
        ->withSession(impersonationSession($superadmin, $target))
        ->postJson('/uz/support/refunds', [
            'payment_id' => $payment->public_id,
            'reason' => 'Pulni qaytarishni soraman.',
        ])
        ->assertForbidden();

    expect(RefundRequest::query()->count())->toBe(0)
        ->and(SupportTicket::query()->count())->toBe(0)
        ->and(app(SupportRefundRequestService::class)->eligibility($target->fresh(), $payment->fresh())->allowed)->toBeTrue();

    $audit = AdminAuditLog::query()
        ->where('action', 'user.impersonation_critical_action_blocked')
        ->firstOrFail();

    expect($audit->actor_user_id)->toBe($superadmin->getKey())
        ->and($audit->target_user_id)->toBe($target->getKey())
        ->and(data_get($audit->context, 'route'))->toBe('support.refunds.store');
});

it('blocks a team seat selection filed through an impersonated session', function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create();

    $this->actingAs($target)
        ->withSession(impersonationSession($superadmin, $target))
        ->post('/uz/checkout/team/select', ['seats' => 10, 'channel' => 'card'])
        ->assertRedirect()
        ->assertSessionMissing('team_checkout')
        ->assertSessionHas('impersonation_blocked', __('common.impersonation.blocked'));

    $audit = AdminAuditLog::query()
        ->where('action', 'user.impersonation_critical_action_blocked')
        ->firstOrFail();

    expect($audit->actor_user_id)->toBe($superadmin->getKey())
        ->and($audit->target_user_id)->toBe($target->getKey())
        ->and(data_get($audit->context, 'route'))->toBe('checkout.team.select');
});

it('refuses a critical action and ends the session after the impersonator loses admin access', function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create();
    $session = impersonationSession($superadmin, $target);

    $superadmin->syncRoles([]);

    $this->actingAs($target)
        ->withSession($session)
        ->postJson('/uz/checkout/select', ['plan_code' => 'premium'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'session_revoked')
        ->assertSessionMissing('billing.selected_plan_code')
        ->assertSessionMissing('admin.impersonator_id');

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(AdminAuditLog::query()->where('action', 'user.impersonation_critical_action_blocked')->exists())->toBeFalse();
});

/**
 * @return array{0: User, 1: User}
 */
function startedImpersonation(): array
{
    test()->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create(['email_verified_at' => now()]);

    app(AdminImpersonationService::class)->start(
        impersonationStartRequest($target),
        $superadmin,
        $target,
        url('/admin/users/'.$target->getKey()),
    );

    return [$superadmin, $target];
}

function leaveImpersonation(): string
{
    $request = Request::create('/uz/impersonation/leave', 'POST');
    $request->setLaravelSession(app('session.store'));
    $request->setUserResolver(fn () => Auth::guard('web')->user());

    return app(AdminImpersonationService::class)->stop($request);
}

dataset('ended authority', [
    'the administrator account is closed' => [fn (User $superadmin) => $superadmin->delete()],
    'the administrator is no longer a superadmin' => [fn (User $superadmin) => $superadmin->syncRoles([config('admin.roles.admin')])],
    'the administrator is banned' => [fn (User $superadmin) => $superadmin->forceFill(['is_ban' => true])->save()],
    'the administrator password changed' => [fn (User $superadmin) => $superadmin->forceFill(['password' => 'Another-Pass-2026'])->save()],
    'the administrator ended every other session' => [fn (User $superadmin) => app(DeviceSessionService::class)->revokeOtherSessions($superadmin, Request::create('/'))],
    'the account became an administrator' => [fn (User $superadmin, User $target) => $target->assignRole(config('admin.roles.admin'))],
    'the start time is absent' => [fn () => session()->forget('admin.impersonation_started_at')],
    'the epoch is absent' => [fn () => session()->forget('admin.impersonation_epoch')],
    'more than one hour passed' => [fn () => test()->travel(61)->minutes()],
]);

it('ends the impersonated session on the next page once', function (Closure $change): void {
    [$superadmin, $target] = startedImpersonation();
    $this->get('/uz/dashboard')->assertOk();

    $change($superadmin, $target);

    $this->get('/uz/dashboard')
        ->assertRedirect(url('/uz/login'))
        ->assertSessionHas('status', __('profile.device_revoked'))
        ->assertSessionMissing('admin.impersonator_id');

    expect(Auth::guard('web')->check())->toBeFalse();

    $this->get('/uz/login')->assertOk();
})->with('ended authority');

it('answers a json request with the ended-session refusal once', function (Closure $change): void {
    [$superadmin, $target] = startedImpersonation();
    $this->withHeaders(trustedBrowserApiHeaders(['Accept-Language' => 'uz']))->getJson('/api/v1/me/devices')->assertOk();

    $change($superadmin, $target);

    $this->withHeaders(trustedBrowserApiHeaders(['Accept-Language' => 'uz']))->getJson('/api/v1/me/devices')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'session_revoked')
        ->assertJsonPath('data.redirect', url('/uz/login'));

    expect(Auth::guard('web')->check())->toBeFalse();
})->with('ended authority');

it('leaves signed out instead of returning the administrator once', function (Closure $change): void {
    [$superadmin, $target] = startedImpersonation();

    $change($superadmin, $target);

    expect(leaveImpersonation())->toBe(url('/uz/login'))
        ->and(Auth::guard('web')->check())->toBeFalse()
        ->and(session()->has('admin.impersonator_id'))->toBeFalse()
        ->and(AdminAuditLog::query()->where('action', 'user.impersonation_stopped')->exists())->toBeFalse();
})->with('ended authority');

it('leaves signed out through the leave route after the hour', function (): void {
    startedImpersonation();
    $this->travel(61)->minutes();

    $this->post('/uz/impersonation/leave')->assertRedirect(url('/uz/login'));

    expect(Auth::guard('web')->check())->toBeFalse();
});

it('keeps the session and returns the administrator within the hour', function (): void {
    [$superadmin, $target] = startedImpersonation();
    $this->travel(59)->minutes();

    $this->get('/uz/dashboard')->assertOk();
    expect(Auth::guard('web')->id())->toBe($target->getKey());

    $this->post('/uz/impersonation/leave')->assertRedirect(url('/admin/users/'.$target->getKey()));
    expect(Auth::guard('web')->id())->toBe($superadmin->getKey());
});

it('dates the returned administrator session from the moment of leaving', function (): void {
    [$superadmin] = startedImpersonation();
    $this->travel(10)->minutes();
    $this->freezeSecond();

    leaveImpersonation();

    $device = UserDevice::query()->where('user_id', $superadmin->getKey())->whereNull('revoked_at')->sole();

    expect($device->signed_in_at?->timestamp)->toBe(now()->timestamp);
});

it('stays open while the administrator signs in with a remembered session elsewhere', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $superadmin->forceFill(['remember_token' => null])->save();
    $target = User::factory()->create(['email_verified_at' => now()]);

    app(AdminImpersonationService::class)->start(impersonationStartRequest($target), $superadmin, $target);

    Auth::guard('admin')->login(User::query()->findOrFail($superadmin->getKey()), true);

    $this->get('/uz/dashboard')->assertOk();

    expect(Auth::guard('web')->id())->toBe($target->getKey());
});

it('keeps the remembered devices of the entered account when the session ends', function (): void {
    [, $target] = startedImpersonation();
    $token = $target->fresh()->getRememberToken();
    $this->travel(61)->minutes();

    $this->get('/uz/dashboard')->assertRedirect(url('/uz/login'));

    expect($token)->not->toBeEmpty()
        ->and($target->fresh()->getRememberToken())->toBe($token);
});

it('stores no credential material in the impersonated session', function (): void {
    [$superadmin] = startedImpersonation();
    $stored = (string) json_encode(session()->all());

    expect(session('admin.impersonation_epoch'))->toBeString()->toHaveLength(64)
        ->and($stored)->not->toContain((string) $superadmin->fresh()->getRememberToken())
        ->and($stored)->not->toContain(trim((string) json_encode($superadmin->fresh()->getAuthPassword()), '"'));
});
