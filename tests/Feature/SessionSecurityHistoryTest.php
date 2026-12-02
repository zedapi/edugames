<?php

use App\Models\LoginEvent;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserKnownDevice;
use App\Services\Notifications\NotificationService;
use App\Support\RecentAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const SECURITY_HISTORY_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/150.0 Safari/537.36';

function historySessionId(string $key): string
{
    return substr(hash('sha256', $key), 0, 40);
}

function historySession(User $user, string $sessionId, ?string $signedInAt = null): UserDevice
{
    $sessionId = historySessionId($sessionId);

    DB::table('sessions')->updateOrInsert(
        ['id' => $sessionId],
        [
            'user_id' => $user->getKey(),
            'ip_address' => '10.20.30.40',
            'user_agent' => SECURITY_HISTORY_AGENT,
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
        ],
    );

    return UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $sessionId,
        'device_name' => 'Chrome 150.0, Windows',
        'user_agent_hash' => hash('sha256', SECURITY_HISTORY_AGENT),
        'ip_hash' => hash('sha256', '10.20.30.40'),
        'signed_in_at' => $signedInAt ? now()->parse($signedInAt) : now(),
        'last_used_at' => now(),
    ]);
}

function securityHistoryHeaders(): array
{
    return [
        'User-Agent' => SECURITY_HISTORY_AGENT,
        'Accept' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/profile',
    ];
}

function trustBrowser(User $user, string $token, string $firstSeenAt): void
{
    UserKnownDevice::query()->create([
        'user_id' => $user->getKey(),
        'fingerprint' => hash('sha256', $token),
        'recognition_hash' => hash('sha256', $token),
        'device_name' => 'Chrome 150.0, Windows',
        'user_agent_hash' => hash('sha256', SECURITY_HISTORY_AGENT),
        'first_seen_at' => now()->parse($firstSeenAt),
        'last_seen_at' => now(),
    ]);
}

function actingOnHistorySession(object $test, User $user, string $sessionKey): object
{
    return $test->actingAs($user)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->withCredentials()
        ->withCookie((string) config('session.cookie'), historySessionId($sessionKey))
        ->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
        ->withHeaders(securityHistoryHeaders());
}

it('blocks a fresh session from ending other sessions even on a long-trusted browser', function (): void {
    config()->set('session.driver', 'database');

    $user = User::factory()->create();
    $current = historySession($user, 'fresh-current', now()->subMinutes(5)->toDateTimeString());
    $other = historySession($user, 'fresh-other');
    $token = str_repeat('C', 43);
    trustBrowser($user, $token, now()->subDays(5)->toDateTimeString());

    $response = actingOnHistorySession($this, $user, 'fresh-current')
        ->withCookie((string) config('edugames.auth.known_device_cookie.name'), $token)
        ->deleteJson('/api/v1/me/devices/'.$other->getKey());

    $response->assertStatus(409)
        ->assertJsonPath('code', 'session_too_fresh')
        ->assertJsonPath('data.revocation.allowed', false);

    expect($other->fresh()->revoked_at)->toBeNull()
        ->and($current->fresh()->revoked_at)->toBeNull();
});

it('blocks a fresh session on an unknown browser from ending other sessions', function (): void {
    config()->set('session.driver', 'database');

    $user = User::factory()->create();
    historySession($user, 'unknown-current');
    $other = historySession($user, 'unknown-other');

    actingOnHistorySession($this, $user, 'unknown-current')
        ->deleteJson('/api/v1/me/devices/'.$other->getKey())
        ->assertStatus(409)
        ->assertJsonPath('code', 'session_too_fresh');

    expect($other->fresh()->revoked_at)->toBeNull();
});

it('allows a session older than the freshness window to end other sessions', function (): void {
    config()->set('session.driver', 'database');

    $user = User::factory()->create();
    historySession($user, 'aged-current', now()->subDays(2)->toDateTimeString());
    $other = historySession($user, 'aged-other');

    actingOnHistorySession($this, $user, 'aged-current')
        ->deleteJson('/api/v1/me/devices/'.$other->getKey())
        ->assertOk()
        ->assertJsonPath('data.revocation.allowed', true);

    expect($other->fresh()->revoked_at)->not->toBeNull();
});

it('never revokes the caller\'s own session, fresh or aged', function (): void {
    config()->set('session.driver', 'database');

    $user = User::factory()->create();
    $aged = historySession($user, 'self-aged', now()->subDays(2)->toDateTimeString());

    actingOnHistorySession($this, $user, 'self-aged')
        ->deleteJson('/api/v1/me/devices/'.$aged->getKey())
        ->assertStatus(409)
        ->assertJsonPath('code', 'current_device_revoke_forbidden');

    expect($aged->fresh()->revoked_at)->toBeNull();

    $fresh = historySession($user, 'self-fresh');

    actingOnHistorySession($this, $user, 'self-fresh')
        ->deleteJson('/api/v1/me/devices/'.$fresh->getKey())
        ->assertStatus(409)
        ->assertJsonPath('code', 'current_device_revoke_forbidden');

    expect($fresh->fresh()->revoked_at)->toBeNull();
});

it('falls open when the current session has no recorded sign-in time', function (): void {
    config()->set('session.driver', 'database');

    $user = User::factory()->create();
    $current = historySession($user, 'legacy-current');
    $current->forceFill(['signed_in_at' => null])->save();
    $other = historySession($user, 'legacy-other');

    actingOnHistorySession($this, $user, 'legacy-current')
        ->deleteJson('/api/v1/me/devices/'.$other->getKey())
        ->assertOk();

    expect($other->fresh()->revoked_at)->not->toBeNull();
});

it('keeps a session-targeted alert out of the counts once its audience snapshot is pruned', function (): void {
    $user = User::factory()->create();
    $origin = historySession($user, 'pruned-origin');
    $target = historySession($user, 'pruned-target');

    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'New sign-in',
        'message' => 'New sign-in',
        'message_key' => 'notifications.account.new_device_message',
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'origin_user_device_id' => $origin->getKey(),
        'session_targeted' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('notification_recipient_session_targets')->insert([
        'notification_recipient_id' => $recipient->getKey(),
        'user_device_id' => $target->getKey(),
    ]);

    $this->actingAs($user);

    // While the snapshot survives, the alert counts for the session it targets.
    expect(app(NotificationService::class)->unreadCountByUserId((int) $user->getKey()))->toBe(1);

    $origin->delete();
    $target->delete();

    // Once every session it was scoped to is gone there is nobody left who was
    // meant to see it. Promoting it to the generic audience would resurface the
    // owner's own historical sign-ins in every later session; the record stays
    // reachable through the sign-in history and the direct notification URL.
    expect(app(NotificationService::class)->unreadCount($user->fresh()))->toBe(0);
});

it('returns the owner-scoped sign-in history with device and failure context', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    LoginEvent::query()->create([
        'user_id' => $user->getKey(),
        'successful' => true,
        'auth_method' => 'password',
        'device_label' => 'Chrome 150.0, Windows',
        'location_label' => 'Tashkent, Uzbekistan',
        'created_at' => now()->subMinute(),
    ]);
    LoginEvent::query()->create([
        'user_id' => $user->getKey(),
        'successful' => false,
        'auth_method' => 'password',
        'failure_reason' => 'invalid_credentials',
        'created_at' => now(),
    ]);
    LoginEvent::query()->create([
        'user_id' => $other->getKey(),
        'successful' => true,
        'auth_method' => 'password',
        'created_at' => now(),
    ]);

    $response = $this->actingAs($user)
        ->withHeaders(securityHistoryHeaders())
        ->getJson('/api/v1/me/login-history');

    $response->assertOk()
        ->assertJsonCount(2, 'data.entries')
        ->assertJsonMissingPath('data.entries.0.id')
        ->assertJsonMissingPath('data.entries.1.id')
        ->assertJsonPath('data.entries.0.successful', false)
        ->assertJsonPath('data.entries.0.reasonLabel', __('auth.login_history.reasons.invalid_credentials'))
        ->assertJsonPath('data.entries.1.successful', true)
        ->assertJsonPath('data.entries.1.deviceLabel', 'Chrome 150.0, Windows')
        ->assertJsonPath('data.entries.1.locationLabel', 'Tashkent, Uzbekistan');
});

it('filters and paginates sign-in history for the owner only', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 4) as $index) {
        LoginEvent::query()->create([
            'user_id' => $user->getKey(),
            'successful' => $index % 2 === 0,
            'auth_method' => 'password',
            'failure_reason' => $index % 2 === 0 ? null : 'invalid_credentials',
            'created_at' => now()->subMinutes(5 - $index),
        ]);
    }

    $this->actingAs($user)
        ->withHeaders(securityHistoryHeaders())
        ->getJson('/api/v1/me/login-history?status=failure&per_page=1&page=2')
        ->assertOk()
        ->assertJsonCount(1, 'data.entries')
        ->assertJsonPath('data.filters.status', 'failure')
        ->assertJsonPath('data.meta.currentPage', 2)
        ->assertJsonPath('data.meta.lastPage', 2)
        ->assertJsonPath('data.meta.perPage', 1)
        ->assertJsonPath('data.meta.total', 2)
        ->assertJsonPath('data.entries.0.successful', false);
});

it('renders the initial profile page with the first login-history page metadata', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 25) as $index) {
        LoginEvent::query()->create([
            'user_id' => $user->getKey(),
            'successful' => true,
            'auth_method' => 'password',
            'created_at' => now()->subMinutes(30 - $index),
        ]);
    }

    $this->actingAs($user)
        ->get('/uz/profile')
        ->assertOk()
        ->assertViewHas('loginHistoryMeta', fn (array $meta): bool => $meta === [
            'currentPage' => 1,
            'lastPage' => 2,
            'perPage' => 20,
            'total' => 25,
            'from' => 1,
            'to' => 20,
            'hasMorePages' => true,
        ]);
});

it('rejects sign-in history for guests', function (): void {
    $this->getJson('/api/v1/me/login-history')->assertUnauthorized();
});

it('keeps a newly signed-in session alive when an older revoked session shares its browser and address', function (): void {
    config()->set('session.driver', 'database');

    $user = User::factory()->create();

    $old = historySession($user, 'reused-old', now()->subHours(3)->toDateTimeString());
    $old->forceFill(['revoked_at' => now()->subHours(2)])->save();
    DB::table('sessions')->where('id', historySessionId('reused-old'))->delete();

    historySession($user, 'reused-new');

    actingOnHistorySession($this, $user, 'reused-new')
        ->getJson('/api/v1/me/devices')
        ->assertOk();

    expect(UserDevice::query()
        ->where('session_id', historySessionId('reused-new'))
        ->value('revoked_at'))->toBeNull();
});

it('still terminates a session whose own device row was revoked', function (): void {
    config()->set('session.driver', 'database');

    $user = User::factory()->create();
    $device = historySession($user, 'revoked-self');
    $device->forceFill(['revoked_at' => now()])->save();

    actingOnHistorySession($this, $user, 'revoked-self')
        ->getJson('/api/v1/me/devices')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'session_revoked');
});
