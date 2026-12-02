<?php

use App\Events\UserNotificationsUpdated;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Notifications\NotificationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

function sid(string $name): string
{
    return substr(hash('sha256', $name), 0, 40);
}

function deviceForSession(User $user, string $sessionId, string $name = 'Chrome on Windows'): UserDevice
{
    return UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => sid($sessionId),
        'device_name' => $name,
        'last_used_at' => now(),
    ]);
}

function newDeviceAlert(User $user, ?int $originDeviceId, array $targetDeviceIds = []): Notification
{
    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'Yangi qurilmadan kirish',
        'message' => 'Akkauntingizga yangi qurilmadan kirildi.',
        'message_key' => 'notifications.account.new_device_message',
        'params' => ['device' => 'Chrome', 'location' => 'Local', 'time' => '01.01.2026 00:00'],
        'created_at' => now(),
    ]);

    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'origin_user_device_id' => $originDeviceId,
        'session_targeted' => $originDeviceId !== null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach ($targetDeviceIds as $deviceId) {
        DB::table('notification_recipient_session_targets')->insert([
            'notification_recipient_id' => $recipient->getKey(),
            'user_device_id' => $deviceId,
        ]);
    }

    return $notification;
}

function serviceBoundTo(User $user, string $sessionId): NotificationService
{
    $request = Request::create('/uz/notifications', 'GET');
    $session = new Store('web', new ArraySessionHandler(120), sid($sessionId));
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(fn (): User => $user);
    app()->instance('request', $request);

    return app(NotificationService::class);
}

it('hides the origin session own new-login alert from its list and counts but still lets it open the detail', function (): void {
    $user = User::factory()->create();
    $origin = deviceForSession($user, 'origin-session');
    $alert = newDeviceAlert($user, $origin->getKey(), targetDeviceIds: []);

    $service = serviceBoundTo($user, 'origin-session');

    // List + counts: excluded for the origin.
    expect(collect($service->recentForUser($user, 10))->pluck('uuid'))->not->toContain($alert->uuid);
    expect($service->totalCount($user))->toBe(0);
    expect($service->unreadCount($user))->toBe(0);

    // Detail by direct URL: reachable by the owner (no 404).
    $detail = $service->getByUuidForUser($user, $alert->uuid);
    expect($detail['uuid'])->toBe($alert->uuid);
});

it('shows a session-targeted new-login alert to the pre-existing target but not to the origin', function (): void {
    $user = User::factory()->create();
    $origin = deviceForSession($user, 'origin-session', 'New Firefox');
    $preExisting = deviceForSession($user, 'pre-existing-session', 'Old Chrome');
    $alert = newDeviceAlert($user, $origin->getKey(), targetDeviceIds: [$preExisting->getKey()]);

    // Pre-existing target sees it in the list and counts.
    $asTarget = serviceBoundTo($user, 'pre-existing-session');
    expect(collect($asTarget->recentForUser($user, 10))->pluck('uuid'))->toContain($alert->uuid);
    expect($asTarget->totalCount($user))->toBe(1);

    // Origin does not see it in the list/counts, but can still open the detail.
    $asOrigin = serviceBoundTo($user, 'origin-session');
    expect(collect($asOrigin->recentForUser($user, 10))->pluck('uuid'))->not->toContain($alert->uuid);
    expect($asOrigin->totalCount($user))->toBe(0);
    expect($asOrigin->getByUuidForUser($user, $alert->uuid)['uuid'])->toBe($alert->uuid);
});

it('never leaks the alert to another user by uuid', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $origin = deviceForSession($owner, 'owner-session');
    $alert = newDeviceAlert($owner, $origin->getKey(), targetDeviceIds: []);

    $service = serviceBoundTo($stranger, 'stranger-session');

    expect(fn () => $service->getByUuidForUser($stranger, $alert->uuid))
        ->toThrow(ModelNotFoundException::class);
});

it('keeps a targeted alert scoped after its origin device projection is deleted', function (): void {
    $user = User::factory()->create();
    $origin = deviceForSession($user, 'deleted-origin-session', 'New Firefox');
    $target = deviceForSession($user, 'durable-target-session', 'Old Chrome');
    $future = deviceForSession($user, 'future-session', 'Future Safari');
    $alert = newDeviceAlert($user, $origin->getKey(), [$target->getKey()]);
    $recipient = NotificationRecipient::query()
        ->where('notification_id', $alert->getKey())
        ->sole();

    $origin->delete();
    $recipient->refresh();

    expect($recipient->origin_user_device_id)->toBeNull()
        ->and($recipient->hasSessionTargetedAudience())->toBeTrue()
        ->and(collect(serviceBoundTo($user, 'durable-target-session')->recentForUser($user, 10))->pluck('uuid'))
        ->toContain($alert->uuid)
        ->and(collect(serviceBoundTo($user, 'future-session')->recentForUser($user, 10))->pluck('uuid'))
        ->not->toContain($alert->uuid);

    $payload = (new UserNotificationsUpdated(
        (int) $user->getKey(),
        UserNotificationsUpdated::ACTION_READ,
        (int) $recipient->getKey(),
        sessionTargeted: $recipient->hasSessionTargetedAudience(),
    ))->broadcastWith();

    expect($payload['sessionTargeted'])->toBeTrue()
        ->and($payload['excludedDeviceId'])->toBeNull()
        ->and($payload['targetDeviceIds'])->toBe([$target->getKey()]);
});

it('never republishes a self-originated alert once its audience snapshot is gone', function (): void {
    $user = User::factory()->create();
    $origin = deviceForSession($user, 'lonely-origin-session');
    $alert = newDeviceAlert($user, $origin->getKey(), targetDeviceIds: []);

    // Nobody but the origin existed at sign-in time, so the alert has an
    // audience marker and no targets: it must stay hidden for good.
    expect(collect(serviceBoundTo($user, 'lonely-origin-session')->recentForUser($user, 10))->pluck('uuid'))
        ->not->toContain($alert->uuid);

    $origin->delete();
    deviceForSession($user, 'later-session');

    $laterView = serviceBoundTo($user, 'later-session');

    expect(collect($laterView->recentForUser($user, 10))->pluck('uuid'))->not->toContain($alert->uuid)
        ->and($laterView->totalCount($user))->toBe(0)
        ->and($laterView->unreadCount($user))->toBe(0);
});

it('keeps a deleted alert deleted after the signed out device fingerprint is cleared', function (): void {
    $user = User::factory()->create();
    $origin = deviceForSession($user, 'revoked-origin-session');
    $target = deviceForSession($user, 'reading-session');
    $alert = newDeviceAlert($user, $origin->getKey(), [$target->getKey()]);

    $service = serviceBoundTo($user, 'reading-session');
    expect(collect($service->recentForUser($user, 10))->pluck('uuid'))->toContain($alert->uuid);

    $service->deleteForUser($user, $alert->uuid);

    $origin->forceFill([
        'revoked_at' => now(),
        'user_agent_hash' => hash('sha256', 'Mozilla/5.0 recycled'),
        'ip_hash' => hash('sha256', '203.0.113.7'),
    ])->save();

    $reauthRequest = Request::create('/uz/login', 'POST');
    $reauthRequest->headers->set('User-Agent', 'Mozilla/5.0 recycled');
    $reauthRequest->server->set('REMOTE_ADDR', '203.0.113.7');
    $reauthRequest->setUserResolver(fn (): User => $user);

    app(\App\Services\Auth\DeviceSessionService::class)
        ->clearRevokedFingerprintForCurrentRequest($reauthRequest, $user);

    $afterReauth = serviceBoundTo($user, 'reading-session');

    expect(UserDevice::query()->whereKey($origin->getKey())->exists())->toBeTrue()
        ->and(NotificationRecipient::query()->sole()->origin_user_device_id)->toBe($origin->getKey())
        ->and(collect($afterReauth->recentForUser($user, 10))->pluck('uuid'))->not->toContain($alert->uuid)
        ->and($afterReauth->totalCount($user))->toBe(0);
});

it('broadcasts only the uuids marked read for the current session audience', function (): void {
    $user = User::factory()->create();
    $first = deviceForSession($user, 'read-all-first', 'First Chrome');
    $second = deviceForSession($user, 'read-all-second', 'Second Firefox');
    $firstAlert = newDeviceAlert($user, $second->getKey(), [$first->getKey()]);
    $secondAlert = newDeviceAlert($user, $first->getKey(), [$second->getKey()]);

    Event::fake([UserNotificationsUpdated::class]);

    $updated = serviceBoundTo($user, 'read-all-second')->markAllAsRead($user);

    expect($updated)->toBe(1)
        ->and(NotificationRecipient::query()
            ->where('notification_id', $firstAlert->getKey())
            ->sole()
            ->read_at)->toBeNull()
        ->and(NotificationRecipient::query()
            ->where('notification_id', $secondAlert->getKey())
            ->sole()
            ->read_at)->not->toBeNull();

    Event::assertDispatched(
        UserNotificationsUpdated::class,
        fn (UserNotificationsUpdated $event): bool => $event->broadcastWith()['notificationUuids'] === [$secondAlert->uuid],
    );
});
