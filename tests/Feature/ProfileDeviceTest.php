<?php

use App\Models\User;
use App\Models\UserDevice;
use App\Services\Auth\DeviceSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');
});

it('lists the current device and other active devices', function () {
    $user = User::factory()->create();
    $otherSessionId = 'other-session-1';
    $otherUserAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

    DB::table('sessions')->insert([
        'id' => $otherSessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '10.10.10.10',
        'user_agent' => $otherUserAgent,
        'payload' => 'test-payload',
        'last_activity' => now()->subMinutes(15)->timestamp,
    ]);

    $otherDevice = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $otherSessionId,
        'device_name' => 'Chrome 135.0 on Windows',
        'user_agent_hash' => hash('sha256', $otherUserAgent),
        'ip_hash' => hash('sha256', '10.10.10.10'),
        'last_used_at' => now()->subMinutes(15),
    ]);

    $response = $this
        ->actingAs($user)
        ->withHeaders(trustedBrowserContextHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_4 like Mac OS X) AppleWebKit/605.1.15 Version/18.4 Mobile/15E148 Safari/604.1']))
        ->getJson('/api/v1/me/devices');

    $response
        ->assertOk()
        ->assertJsonPath('data.devices.current.isCurrent', true)
        ->assertJsonPath('data.sessions.0.isCurrent', true)
        ->assertJsonPath('data.devices.others.0.id', $otherDevice->getKey())
        ->assertJsonPath(
            'data.devices.others.0.name',
            trans('profile.device_name_with_platform', ['browser' => 'Chrome 135.0', 'platform' => 'Windows'])
        );
});

it('localizes active device names for supported locales', function () {
    $user = User::factory()->create();
    $otherSessionId = 'other-session-localized';
    $otherUserAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

    DB::table('sessions')->insert([
        'id' => $otherSessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '10.10.10.40',
        'user_agent' => $otherUserAgent,
        'payload' => 'test-payload',
        'last_activity' => now()->subMinutes(5)->timestamp,
    ]);

    $device = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $otherSessionId,
        'device_name' => 'Chrome 135.0 on Windows',
        'user_agent_hash' => hash('sha256', $otherUserAgent),
        'ip_hash' => hash('sha256', '10.10.10.40'),
        'last_used_at' => now()->subMinutes(5),
    ]);

    foreach (['uz', 'ru', 'en', 'de', 'es'] as $locale) {
        $user->forceFill(['locale' => $locale])->save();

        $response = $this
            ->actingAs($user->fresh())
            ->withHeaders(trustedBrowserContextHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_4 like Mac OS X) AppleWebKit/605.1.15 Version/18.4 Mobile/15E148 Safari/604.1']))
            ->getJson('/api/v1/me/devices')
            ->assertOk();

        expect(collect($response->json('data.devices.others'))->pluck('name'))
            ->toContain(trans('profile.device_name_with_platform', ['browser' => 'Chrome 135.0', 'platform' => 'Windows'], $locale));
    }
});

it('revokes another active device session', function () {
    $user = User::factory()->create();
    $otherSessionId = 'other-session-2';
    $otherUserAgent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_4) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

    DB::table('sessions')->insert([
        'id' => $otherSessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '10.10.10.20',
        'user_agent' => $otherUserAgent,
        'payload' => 'test-payload',
        'last_activity' => now()->subMinutes(8)->timestamp,
    ]);

    $device = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $otherSessionId,
        'device_name' => 'Chrome 135.0 on macOS 14.4',
        'user_agent_hash' => hash('sha256', $otherUserAgent),
        'ip_hash' => hash('sha256', '10.10.10.20'),
        'last_used_at' => now()->subMinutes(8),
    ]);

    actingAsRecently($this, $user)
        ->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 Chrome/135.0 Mobile Safari/537.36',
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
            'Origin' => config('app.url'),
            'Referer' => config('app.url').'/uz/profile',
        ])
        ->deleteJson("/api/v1/me/devices/{$device->getKey()}")
        ->assertOk()
        ->assertJsonPath('message', __('profile.device_revoked'));

    $this->assertDatabaseMissing('sessions', [
        'id' => $otherSessionId,
        'user_id' => $user->getKey(),
    ]);

    $this->assertDatabaseHas('user_devices', [
        'id' => $device->getKey(),
        'user_id' => $user->getKey(),
    ]);

    expect($device->fresh()?->revoked_at)->not->toBeNull();
});

it('does not list expired sessions as active devices', function () {
    $user = User::factory()->create();

    DB::table('sessions')->insert([
        'id' => 'expired-session-1',
        'user_id' => $user->getKey(),
        'ip_address' => '10.10.10.30',
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/135.0 Safari/537.36',
        'payload' => 'test-payload',
        'last_activity' => now()->subHours(5)->timestamp,
    ]);

    $response = $this
        ->actingAs($user)
        ->withHeaders(trustedBrowserContextHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_4 like Mac OS X) AppleWebKit/605.1.15 Version/18.4 Mobile/15E148 Safari/604.1']))
        ->getJson('/api/v1/me/devices');

    $response
        ->assertOk()
        ->assertJsonPath('data.devices.current.isCurrent', true)
        ->assertJsonCount(0, 'data.devices.others');
});

it('detects a revoked current session before it is synced again', function () {
    $user = User::factory()->create();
    $request = Request::create('/uz/dashboard', 'GET');
    $session = app('session.store');
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(fn () => $user);
    $sessionId = $session->getId();

    UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $sessionId,
        'device_name' => 'Revoked browser',
        'last_used_at' => now(),
        'revoked_at' => now(),
    ]);

    expect(app(DeviceSessionService::class)->isCurrentSessionRevoked($request, $user))->toBeTrue();
});

it('updates last used only for the current active session when multiple devices exist', function () {
    $now = Carbon::create(2026, 5, 17, 18, 30, 0, 'Asia/Tashkent');
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $otherSessionId = 'other-session-sync';
    $currentUserAgent = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_4 like Mac OS X) AppleWebKit/605.1.15 Version/18.4 Mobile/15E148 Safari/604.1';
    $otherUserAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

    $request = Request::create('/api/v1/me/devices', 'GET');
    $session = app('session.store');
    $session->start();
    $currentSessionId = $session->getId();
    $request->setLaravelSession($session);
    $request->setUserResolver(fn () => $user);
    $request->headers->set('User-Agent', $currentUserAgent);
    $request->server->set('REMOTE_ADDR', '10.10.10.51');

    DB::table('sessions')->insert([
        [
            'id' => $currentSessionId,
            'user_id' => $user->getKey(),
            'ip_address' => '10.10.10.51',
            'user_agent' => $currentUserAgent,
            'payload' => 'test-payload',
            'last_activity' => $now->copy()->subMinutes(2)->timestamp,
        ],
        [
            'id' => $otherSessionId,
            'user_id' => $user->getKey(),
            'ip_address' => '10.10.10.52',
            'user_agent' => $otherUserAgent,
            'payload' => 'test-payload',
            'last_activity' => $now->copy()->subMinutes(14)->timestamp,
        ],
    ]);

    $currentDevice = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $currentSessionId,
        'device_name' => 'Safari on iPhone',
        'user_agent_hash' => hash('sha256', $currentUserAgent),
        'ip_hash' => hash('sha256', '10.10.10.51'),
        'last_used_at' => $now->copy()->subHours(2),
    ]);

    $otherDevice = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $otherSessionId,
        'device_name' => 'Chrome on Windows',
        'user_agent_hash' => hash('sha256', $otherUserAgent),
        'ip_hash' => hash('sha256', '10.10.10.52'),
        'last_used_at' => $now->copy()->subHours(3),
    ]);

    $service = app(DeviceSessionService::class);
    $service->syncCurrentSession($request, $user);
    $devices = $service->listForUser($user, $request);

    $currentDevice = $currentDevice->fresh();
    $otherDevice = $otherDevice->fresh();

    expect($currentDevice->last_used_at?->diffInSeconds($now->copy()->utc()))->toEqual(0);
    expect($otherDevice->last_used_at?->lt($currentDevice->last_used_at))->toBeTrue();
    expect($devices['current']['id'] ?? null)->toBe($currentDevice->getKey());
    expect(collect($devices['others'])->pluck('id')->all())->toContain($otherDevice->getKey());

    Carbon::setTestNow();
});

it('keeps two active Firefox sessions separate and exposes their sign-in times', function (): void {
    $user = User::factory()->create();
    $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:152.0) Gecko/20100101 Firefox/152.0';
    $firstSignedInAt = now()->subMinutes(30);
    $secondSignedInAt = now()->subMinutes(5);
    $firstSessionId = str_repeat('a', 40);
    $secondSessionId = str_repeat('b', 40);

    DB::table('sessions')->insert([
        [
            'id' => $firstSessionId,
            'user_id' => $user->getKey(),
            'ip_address' => '10.10.10.81',
            'user_agent' => $userAgent,
            'payload' => 'test-payload',
            'last_activity' => now()->subMinute()->timestamp,
        ],
        [
            'id' => $secondSessionId,
            'user_id' => $user->getKey(),
            'ip_address' => '10.10.10.82',
            'user_agent' => $userAgent,
            'payload' => 'test-payload',
            'last_activity' => now()->subMinutes(2)->timestamp,
        ],
    ]);

    $first = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $firstSessionId,
        'device_name' => 'Firefox 152.0, Windows',
        'user_agent_hash' => hash('sha256', $userAgent),
        'ip_hash' => hash('sha256', '10.10.10.81'),
        'signed_in_at' => $firstSignedInAt,
        'last_used_at' => now()->subMinute(),
    ]);
    $second = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $secondSessionId,
        'device_name' => 'Firefox 152.0, Windows',
        'user_agent_hash' => hash('sha256', $userAgent),
        'ip_hash' => hash('sha256', '10.10.10.82'),
        'signed_in_at' => $secondSignedInAt,
        'last_used_at' => now()->subMinutes(2),
    ]);

    $request = Request::create('/api/v1/me/devices', 'GET');
    $session = app('session.store');
    $session->setId($firstSessionId);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(fn () => $user);
    $request->headers->set('User-Agent', $userAgent);
    $request->server->set('REMOTE_ADDR', '10.10.10.81');

    $sessions = app(DeviceSessionService::class)->listForUser($user, $request);

    expect($sessions['current']['id'])->toBe($first->getKey())
        ->and($sessions['others'])->toHaveCount(1)
        ->and($sessions['others'][0]['id'])->toBe($second->getKey())
        ->and($sessions['current']['name'])->toBe($sessions['others'][0]['name'])
        ->and($sessions['current']['signedInAt'])->not->toBe($sessions['others'][0]['signedInAt']);
});

it('reports the live session activity for an ajax-only device instead of a stale last used timestamp', function () {
    $now = Carbon::create(2026, 5, 17, 18, 30, 0, 'Asia/Tashkent');
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $currentUserAgent = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_4 like Mac OS X) AppleWebKit/605.1.15 Version/18.4 Mobile/15E148 Safari/604.1';
    $otherUserAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';
    $otherSessionId = 'other-session-live';

    $request = Request::create('/api/v1/me/devices', 'GET');
    $session = app('session.store');
    $session->start();
    $currentSessionId = $session->getId();
    $request->setLaravelSession($session);
    $request->setUserResolver(fn () => $user);
    $request->headers->set('User-Agent', $currentUserAgent);
    $request->server->set('REMOTE_ADDR', '10.10.10.61');

    $liveActivity = $now->copy()->subMinutes(2);
    $staleLastUsed = $now->copy()->subHours(3);

    DB::table('sessions')->insert([
        [
            'id' => $currentSessionId,
            'user_id' => $user->getKey(),
            'ip_address' => '10.10.10.61',
            'user_agent' => $currentUserAgent,
            'payload' => 'test-payload',
            'last_activity' => $now->timestamp,
        ],
        [
            'id' => $otherSessionId,
            'user_id' => $user->getKey(),
            'ip_address' => '10.10.10.62',
            'user_agent' => $otherUserAgent,
            'payload' => 'test-payload',
            'last_activity' => $liveActivity->timestamp,
        ],
    ]);

    $otherDevice = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $otherSessionId,
        'device_name' => 'Chrome on Windows',
        'user_agent_hash' => hash('sha256', $otherUserAgent),
        'ip_hash' => hash('sha256', '10.10.10.62'),
        'last_used_at' => $staleLastUsed,
    ]);

    $devices = app(DeviceSessionService::class)->listForUser($user, $request);
    $reported = collect($devices['others'])->firstWhere('id', $otherDevice->getKey());

    expect($reported)->not->toBeNull();
    expect(Carbon::parse($reported['lastUsedAt'])->timestamp)->toBe($liveActivity->timestamp);
    expect(Carbon::parse($reported['lastUsedAt'])->timestamp)->not->toBe($staleLastUsed->timestamp);

    Carbon::setTestNow();
});

it('labels each device with its own elapsed activity time', function () {
    $timezone = (string) (config('app.timezone') ?: 'UTC');
    $now = Carbon::create(2026, 7, 24, 8, 41, 0, $timezone);
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $currentUserAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Gecko/20100101 Firefox/152.0';
    $recentUserAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/150.0 Safari/537.36';
    $olderUserAgent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_4) AppleWebKit/537.36 Chrome/150.0 Safari/537.36';

    $request = Request::create('/api/v1/me/devices', 'GET');
    $session = app('session.store');
    $session->start();
    $currentSessionId = $session->getId();
    $request->setLaravelSession($session);
    $request->setUserResolver(fn () => $user);
    $request->headers->set('User-Agent', $currentUserAgent);
    $request->server->set('REMOTE_ADDR', '10.10.10.71');

    $recentActivity = $now->copy()->subMinutes(3);
    $olderActivity = $now->copy()->subMinutes(95);

    DB::table('sessions')->insert([
        [
            'id' => $currentSessionId,
            'user_id' => $user->getKey(),
            'ip_address' => '10.10.10.71',
            'user_agent' => $currentUserAgent,
            'payload' => 'test-payload',
            'last_activity' => $now->timestamp,
        ],
        [
            'id' => 'label-session-recent',
            'user_id' => $user->getKey(),
            'ip_address' => '10.10.10.72',
            'user_agent' => $recentUserAgent,
            'payload' => 'test-payload',
            'last_activity' => $recentActivity->timestamp,
        ],
        [
            'id' => 'label-session-older',
            'user_id' => $user->getKey(),
            'ip_address' => '10.10.10.73',
            'user_agent' => $olderUserAgent,
            'payload' => 'test-payload',
            'last_activity' => $olderActivity->timestamp,
        ],
    ]);

    $devices = app(DeviceSessionService::class)->listForUser($user, $request);

    $recentDevice = UserDevice::query()->where('session_id', 'label-session-recent')->firstOrFail();
    $olderDevice = UserDevice::query()->where('session_id', 'label-session-older')->firstOrFail();
    $recent = collect($devices['others'])->firstWhere('id', $recentDevice->getKey());
    $older = collect($devices['others'])->firstWhere('id', $olderDevice->getKey());

    expect($devices['current']['lastSeenLabel'])->toBe(__('profile.just_now'));
    expect($recent['lastSeenLabel'])->toBe(trans_choice('profile.minutes_ago', 3, ['count' => 3]));
    expect($older['lastSeenLabel'])->toBe(trans_choice('profile.hours_ago', 1, ['count' => 1]));
    expect($recent['lastUsedLabel'])->toBe($recentActivity->format('d.m.Y H:i'));
    expect($recentDevice->last_used_at?->timestamp)->toBe($recentActivity->timestamp);

    Carbon::setTestNow();
});
