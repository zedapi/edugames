<?php

use App\Models\User;
use App\Models\UserDevice;
use App\Services\Auth\DeviceSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('does not expose the device list to guests', function (): void {
    $this->getJson('/api/v1/me/devices')
        ->assertStatus(401)
        ->assertJsonPath('code', 'unauthenticated');
});

it('forbids revoking a device that belongs to another user', function (): void {
    $owner = User::factory()->create();
    $attacker = User::factory()->create();

    $victimDevice = UserDevice::query()->create([
        'user_id' => $owner->getKey(),
        'session_id' => 'victim-session',
        'device_name' => 'Owner browser',
        'last_used_at' => now(),
    ]);

    actingAsRecently($this, $attacker)
        ->withHeaders(browserApiHeaders())
        ->deleteJson("/api/v1/me/devices/{$victimDevice->getKey()}")
        ->assertStatus(404)
        ->assertJsonPath('code', 'device_not_found');

    expect($victimDevice->fresh())->not->toBeNull();
    expect($victimDevice->fresh()->revoked_at)->toBeNull();
});

it('refuses to revoke the caller\'s own current device', function (): void {
    $user = User::factory()->create();

    $request = Request::create('/api/v1/me/devices', 'DELETE');
    $session = app('session.store');
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(fn () => $user);

    $device = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $session->getId(),
        'device_name' => 'Current browser',
        'last_used_at' => now(),
    ]);

    expect(fn () => app(DeviceSessionService::class)->revoke($user, $device->getKey(), $request))
        ->toThrow(DomainException::class, 'current_device');

    expect($device->fresh()->revoked_at)->toBeNull();
});

it('reports device revocation as unavailable when sessions are not database-backed', function (): void {
    // Default test session driver is "array", which cannot support server-side
    // session revocation, so the API must fail closed with 503 rather than a
    // misleading success.
    $user = User::factory()->create();

    $device = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'ghost-session',
        'device_name' => 'Detached browser',
        'last_used_at' => now(),
    ]);

    actingAsRecently($this, $user)
        ->withHeaders(browserApiHeaders())
        ->deleteJson("/api/v1/me/devices/{$device->getKey()}")
        ->assertStatus(503)
        ->assertJsonPath('code', 'device_session_unavailable');

    expect($device->fresh()->revoked_at)->toBeNull();
});

it('rotates the owner remember token when a device is revoked', function (): void {
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');

    $user = User::factory()->create();
    $originalToken = $user->remember_token;
    $otherUserAgent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_4) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

    DB::table('sessions')->insert([
        'id' => 'rotate-session',
        'user_id' => $user->getKey(),
        'ip_address' => '10.10.10.60',
        'user_agent' => $otherUserAgent,
        'payload' => 'test-payload',
        'last_activity' => now()->subMinutes(5)->timestamp,
    ]);

    $device = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'rotate-session',
        'device_name' => 'Chrome 135.0 on macOS',
        'user_agent_hash' => hash('sha256', $otherUserAgent),
        'ip_hash' => hash('sha256', '10.10.10.60'),
        'last_used_at' => now()->subMinutes(5),
    ]);

    actingAsRecently($this, $user)
        ->withHeaders(browserApiHeaders())
        ->deleteJson("/api/v1/me/devices/{$device->getKey()}")
        ->assertOk();

    $freshToken = $user->fresh()->remember_token;

    expect($device->fresh()->revoked_at)->not->toBeNull();
    expect($freshToken)->not->toBe($originalToken);
    expect(strlen((string) $freshToken))->toBe(60);
    $this->assertDatabaseMissing('sessions', ['id' => 'rotate-session']);
});

it('logs out all other sessions but keeps the current device when recently authenticated', function (): void {
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');

    $user = User::factory()->create();
    $otherUserAgent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_4) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

    DB::table('sessions')->insert([
        'id' => 'terminate-other-session',
        'user_id' => $user->getKey(),
        'ip_address' => '10.10.10.70',
        'user_agent' => $otherUserAgent,
        'payload' => 'test-payload',
        'last_activity' => now()->subMinutes(5)->timestamp,
    ]);

    $otherDevice = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'terminate-other-session',
        'device_name' => 'Chrome 135.0 on macOS',
        'user_agent_hash' => hash('sha256', $otherUserAgent),
        'ip_hash' => hash('sha256', '10.10.10.70'),
        'last_used_at' => now()->subMinutes(5),
    ]);

    actingAsRecently($this, $user)
        ->withHeaders(browserApiHeaders())
        ->deleteJson('/api/v1/me/devices')
        ->assertOk()
        ->assertJsonPath('code', 'other_devices_revoked');

    expect($otherDevice->fresh()->revoked_at)->not->toBeNull();
    $this->assertDatabaseMissing('sessions', ['id' => 'terminate-other-session']);
});

it('rotates the owner remember token when logging out all other sessions', function (): void {
    // The primary account-recovery action must invalidate a stolen recaller
    // cookie held on another device, not only delete that device's session row.
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');

    $user = User::factory()->create();
    $originalToken = $user->remember_token;
    $otherUserAgent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_4) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

    DB::table('sessions')->insert([
        'id' => 'terminate-token-session',
        'user_id' => $user->getKey(),
        'ip_address' => '10.10.10.80',
        'user_agent' => $otherUserAgent,
        'payload' => 'test-payload',
        'last_activity' => now()->subMinutes(5)->timestamp,
    ]);

    UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'terminate-token-session',
        'device_name' => 'Chrome 135.0 on macOS',
        'user_agent_hash' => hash('sha256', $otherUserAgent),
        'ip_hash' => hash('sha256', '10.10.10.80'),
        'last_used_at' => now()->subMinutes(5),
    ]);

    actingAsRecently($this, $user)
        ->withHeaders(browserApiHeaders())
        ->deleteJson('/api/v1/me/devices')
        ->assertOk();

    $freshToken = $user->fresh()->remember_token;

    expect($freshToken)->not->toBe($originalToken);
    expect(strlen((string) $freshToken))->toBe(60);
});

it('does not re-revoke or re-rotate for an already revoked device', function (): void {
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');

    $user = User::factory()->create();

    $device = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'already-revoked-session',
        'device_name' => 'Retired browser',
        'last_used_at' => now()->subDay(),
        'revoked_at' => now()->subHour(),
    ]);

    $originalToken = $user->fresh()->remember_token;

    actingAsRecently($this, $user)
        ->withHeaders(browserApiHeaders())
        ->deleteJson("/api/v1/me/devices/{$device->getKey()}")
        ->assertStatus(404)
        ->assertJsonPath('code', 'device_not_found');

    expect($user->fresh()->remember_token)->toBe($originalToken);
});

it('throttles repeated single-session revoke requests', function (): void {
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');

    $user = User::factory()->create();
    $test = actingAsRecently($this, $user);

    $status = 200;
    for ($attempt = 0; $attempt < 25 && $status !== 429; $attempt++) {
        $status = $test
            ->withHeaders(browserApiHeaders())
            ->deleteJson('/api/v1/me/devices/999999')
            ->getStatusCode();
    }

    expect($status)->toBe(429);
});

it('requires recent authentication to log out other sessions', function (): void {
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');

    $user = User::factory()->create();

    DB::table('sessions')->insert([
        'id' => 'stale-other-session',
        'user_id' => $user->getKey(),
        'ip_address' => '10.10.10.71',
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/135.0 Safari/537.36',
        'payload' => 'test-payload',
        'last_activity' => now()->subMinutes(5)->timestamp,
    ]);

    $otherDevice = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'stale-other-session',
        'device_name' => 'Chrome on Windows',
        'last_used_at' => now()->subMinutes(5),
    ]);

    $this->actingAs($user)
        ->withHeaders(browserApiHeaders())
        ->deleteJson('/api/v1/me/devices')
        ->assertStatus(403)
        ->assertJsonPath('code', 'recent_auth_required');

    expect($otherDevice->fresh()->revoked_at)->toBeNull();
    $this->assertDatabaseHas('sessions', ['id' => 'stale-other-session']);
});

/**
 * The freshness delay has no re-authentication escape hatch. `RecentAuthentication` is
 * stamped by an ordinary sign-in as well as by a password challenge, so honouring it here
 * would hand the attacker the very window this gate exists to deny.
 */
it('still withholds revocation from a session that just signed in and holds a fresh auth stamp', function (): void {
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');
    config()->set('edugames.security.session_revocation_freshness_hours', 24);

    $user = User::factory()->create();
    $request = Request::create('/profile', 'GET');
    $session = app('session.store');
    $session->start();
    $session->put(\App\Support\RecentAuthentication::SESSION_KEY, now()->timestamp);
    $request->setLaravelSession($session);

    UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $session->getId(),
        'device_name' => 'Current browser',
        'signed_in_at' => now(),
        'last_used_at' => now(),
    ]);

    $policy = app(\App\Services\Auth\SessionRevocationPolicy::class);

    expect($policy->availableAt($request, $user))->not->toBeNull()
        ->and($policy->allowsRevokingOtherSessions($request, $user))->toBeFalse();
});
