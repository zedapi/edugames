<?php

use App\Events\UserNotificationsUpdated;
use App\Listeners\NotifyNewDeviceSignIn;
use App\Models\LoginEvent;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\TelegramConnection;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserKnownDevice;
use App\Services\Auth\AuthenticatedSessionService;
use App\Services\Auth\DeviceSessionService;
use App\Services\Auth\KnownDeviceSignInService;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\TelegramNotificationDeliveryService;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const NEW_DEVICE_CHROME_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/150.0 Safari/537.36';

const NEW_DEVICE_FIREFOX_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Gecko/20100101 Firefox/152.0';

function newDeviceRequest(
    User $user,
    string $sessionId,
    string $userAgent = NEW_DEVICE_FIREFOX_AGENT,
    ?string $deviceToken = null,
    string $ipAddress = '10.20.30.40',
): Request {
    $sessionId = substr(hash('sha256', $sessionId), 0, 40);
    $request = Request::create('/uz/login', 'POST');
    $session = new Store('new-device-test', new ArraySessionHandler(120));
    $session->setId($sessionId);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(fn (): User => $user);
    $request->headers->set('User-Agent', $userAgent);
    $request->server->set('REMOTE_ADDR', $ipAddress);

    if ($deviceToken !== null) {
        $request->cookies->set(
            (string) config('edugames.auth.known_device_cookie.name'),
            $deviceToken,
        );
    }

    return $request;
}

function securitySession(User $user, string $sessionId, string $userAgent): UserDevice
{
    $sessionId = substr(hash('sha256', $sessionId), 0, 40);

    return UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $sessionId,
        'device_name' => app(DeviceSessionService::class)->deviceNameForUserAgent($userAgent),
        'user_agent_hash' => hash('sha256', $userAgent),
        'ip_hash' => hash('sha256', '10.20.30.40'),
        'signed_in_at' => now(),
        'last_used_at' => now(),
    ]);
}

it('records one final session and structured audit data for a real HTTP password login', function (): void {
    Queue::fake();
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');

    $user = User::factory()->create([
        'email' => 'real-login@example.com',
        'username' => 'real_login',
        'password' => Hash::make('secret-password'),
    ]);

    $this
        ->withHeader('User-Agent', NEW_DEVICE_FIREFOX_AGENT)
        ->post('/uz/login', [
            'username' => $user->email,
            'password' => 'secret-password',
        ])
        ->assertRedirect('/uz/dashboard');

    $session = UserDevice::query()->where('user_id', $user->getKey())->sole();
    $event = LoginEvent::query()->where('user_id', $user->getKey())->where('successful', true)->sole();
    $recipient = NotificationRecipient::query()->where('user_id', $user->getKey())->sole();

    expect($session->signed_in_at)->not->toBeNull()
        ->and($event->auth_method)->toBe('password')
        ->and($event->user_device_id)->toBe($session->getKey())
        ->and($recipient->origin_user_device_id)->toBe($session->getKey())
        ->and(UserKnownDevice::query()->where('user_id', $user->getKey())->count())->toBe(1);

});

it('enrolls a verified first registration without producing a false alert', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $session = securitySession($user, 'registration-session', NEW_DEVICE_CHROME_AGENT);
    $request = newDeviceRequest($user, 'registration-session', NEW_DEVICE_CHROME_AGENT);

    app(KnownDeviceSignInService::class)->review($request, $user, $session, true);

    expect(UserKnownDevice::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(Notification::query()->count())->toBe(0);
});

it('renders new-device context in the account locale instead of the route locale', function (): void {
    Queue::fake();
    app()->setLocale('uz');

    $user = User::factory()->create(['locale' => 'de']);
    $session = securitySession($user, 'german-alert-session', NEW_DEVICE_FIREFOX_AGENT);
    $request = newDeviceRequest($user, 'german-alert-session', NEW_DEVICE_FIREFOX_AGENT);

    app(KnownDeviceSignInService::class)->review($request, $user, $session);

    $notification = Notification::query()->sole();
    $params = $notification->params;

    expect($notification->sender_type)->toBe(Notification::SENDER_TYPE_SYSTEM)
        ->and($notification->sender_id)->toBeNull()
        ->and($params['device'])->toBe(trans('profile.device_name_with_platform', [
            'browser' => 'Firefox 152.0',
            'platform' => 'Windows',
        ], 'de'))
        ->and($params['location'])->toBe(__('profile.location_local_network', [], 'de').' (10.20.30.x)')
        ->and(json_encode($notification->toArray(), JSON_UNESCAPED_UNICODE))->not->toContain('10.20.30.40')
        ->and(app()->getLocale())->toBe('uz');
});

it('trusts the random browser token but not a matching user agent', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $knownToken = str_repeat('A', 43);
    $unknownToken = str_repeat('B', 43);
    $knownSession = securitySession($user, 'known-token-session', NEW_DEVICE_FIREFOX_AGENT);

    UserKnownDevice::query()->create([
        'user_id' => $user->getKey(),
        'fingerprint' => hash('sha256', $knownToken),
        'recognition_hash' => hash('sha256', $knownToken),
        'device_name' => $knownSession->device_name,
        'user_agent_hash' => hash('sha256', NEW_DEVICE_FIREFOX_AGENT),
        'last_user_device_id' => $knownSession->getKey(),
        'first_seen_at' => now()->subDay(),
        'last_seen_at' => now()->subDay(),
    ]);

    app(KnownDeviceSignInService::class)->review(
        newDeviceRequest($user, 'known-token-session', NEW_DEVICE_FIREFOX_AGENT, $knownToken),
        $user,
        $knownSession,
        authMethod: 'remember_cookie',
    );

    expect(Notification::query()->count())->toBe(0);

    $unknownSession = securitySession($user, 'unknown-token-session', NEW_DEVICE_FIREFOX_AGENT);
    app(KnownDeviceSignInService::class)->review(
        newDeviceRequest($user, 'unknown-token-session', NEW_DEVICE_FIREFOX_AGENT, $unknownToken),
        $user,
        $unknownSession,
        authMethod: 'password',
    );
    $repeatedSession = securitySession($user, 'repeated-token-session', NEW_DEVICE_FIREFOX_AGENT);
    app(KnownDeviceSignInService::class)->review(
        newDeviceRequest($user, 'repeated-token-session', NEW_DEVICE_FIREFOX_AGENT, $unknownToken),
        $user,
        $repeatedSession,
        authMethod: 'password',
    );

    $alerts = Notification::query()->orderBy('id')->pluck('message_key')->all();

    expect($alerts)->toBe(['notifications.account.new_device_message'])
        ->and(NotificationRecipient::query()->orderBy('id')->pluck('origin_user_device_id')->all())
        ->toBe([$unknownSession->getKey()]);
});

it('stays silent when a trusted browser signs in again from the same network', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $token = str_repeat('E', 43);

    foreach (['first-quiet-session', 'second-quiet-session', 'third-quiet-session'] as $sessionName) {
        app(KnownDeviceSignInService::class)->review(
            newDeviceRequest($user, $sessionName, NEW_DEVICE_CHROME_AGENT, $token),
            $user,
            securitySession($user, $sessionName, NEW_DEVICE_CHROME_AGENT),
            authMethod: 'password',
        );
    }

    // GitHub/Google contract: the unrecognised browser is announced once, and
    // every later sign-in from that same trusted browser and network is silent.
    expect(Notification::query()->pluck('message_key')->all())
        ->toBe(['notifications.account.new_device_message'])
        ->and(UserKnownDevice::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('raises a new-location alert when a trusted browser signs in from another network', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $token = str_repeat('F', 43);

    app(KnownDeviceSignInService::class)->review(
        newDeviceRequest($user, 'home-session', NEW_DEVICE_CHROME_AGENT, $token, '203.0.113.10'),
        $user,
        securitySession($user, 'home-session', NEW_DEVICE_CHROME_AGENT),
        authMethod: 'password',
    );

    app(KnownDeviceSignInService::class)->review(
        newDeviceRequest($user, 'travel-session', NEW_DEVICE_CHROME_AGENT, $token, '198.51.100.20'),
        $user,
        securitySession($user, 'travel-session', NEW_DEVICE_CHROME_AGENT),
        authMethod: 'password',
    );

    expect(Notification::query()->orderBy('id')->pluck('message_key')->all())->toBe([
        'notifications.account.new_device_message',
        'notifications.account.known_device_message',
    ])
        ->and(UserKnownDevice::query()->where('user_id', $user->getKey())->sole()->last_ip_hash)
        ->toBe(hash('sha256', '198.51.100.20'));
});

it('renders the sign-in alert as Telegram-style labelled lines with a masked origin network', function (): void {
    Queue::fake();

    $user = User::factory()->create(['locale' => 'en']);

    app(KnownDeviceSignInService::class)->review(
        newDeviceRequest($user, 'formatted-session', NEW_DEVICE_CHROME_AGENT, str_repeat('G', 43), '203.0.113.55'),
        $user,
        securitySession($user, 'formatted-session', NEW_DEVICE_CHROME_AGENT),
        authMethod: 'password',
    );

    $recipient = NotificationRecipient::query()->sole();
    $notification = $recipient->notification;
    $presented = app(NotificationService::class)->presentRecipient($recipient);

    expect($presented['message'])->toContain("<b>Browser:</b> Chrome 150.0 on Windows\n")
        ->and($presented['message'])->toContain('<b>Location:</b> ')
        ->and($presented['message'])->toContain('203.0.113.x')
        ->and($presented['messageHtml'])->toContain('<p><b>Browser:</b> Chrome 150.0 on Windows</p>')
        ->and($presented['messagePlain'])->toContain("Browser: Chrome 150.0 on Windows\n")
        ->and($presented['messagePlain'])->not->toContain('<b>')
        ->and($presented['preview'])->not->toContain('<b>')
        ->and($notification->title)->not->toContain('203.0.113.55')
        ->and($notification->message)->not->toContain('203.0.113.55')
        ->and(json_encode($notification->params, JSON_UNESCAPED_UNICODE))->not->toContain('203.0.113.55')
        ->and(json_encode($presented, JSON_UNESCAPED_UNICODE))->not->toContain('203.0.113.55');
});

it('snapshots only sessions that existed before the unknown login', function (): void {
    Queue::fake();
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');

    $user = User::factory()->create();
    $olderSession = securitySession($user, 'snapshot-older-session', NEW_DEVICE_CHROME_AGENT);
    $originSession = securitySession($user, 'snapshot-origin-session', NEW_DEVICE_FIREFOX_AGENT);

    DB::table('sessions')->insert([
        [
            'id' => $olderSession->session_id,
            'user_id' => $user->getKey(),
            'ip_address' => '10.20.30.40',
            'user_agent' => NEW_DEVICE_CHROME_AGENT,
            'payload' => '',
            'last_activity' => now()->timestamp,
        ],
        [
            'id' => $originSession->session_id,
            'user_id' => $user->getKey(),
            'ip_address' => '10.20.30.40',
            'user_agent' => NEW_DEVICE_FIREFOX_AGENT,
            'payload' => '',
            'last_activity' => now()->timestamp,
        ],
    ]);

    app(KnownDeviceSignInService::class)->review(
        newDeviceRequest(
            $user,
            'snapshot-origin-session',
            NEW_DEVICE_FIREFOX_AGENT,
            str_repeat('D', 43),
        ),
        $user,
        $originSession,
    );

    $recipient = NotificationRecipient::query()->sole();
    $targetDeviceIds = DB::table('notification_recipient_session_targets')
        ->where('notification_recipient_id', $recipient->getKey())
        ->pluck('user_device_id')
        ->map(fn ($deviceId): int => (int) $deviceId)
        ->all();

    expect($recipient->origin_user_device_id)->toBe($originSession->getKey())
        ->and($targetDeviceIds)->toBe([$olderSession->getKey()]);
});

it('shows the alert to an older session, hides it from the origin, and broadcasts on the user channel', function (): void {
    Queue::fake();
    Event::fake([UserNotificationsUpdated::class]);

    $user = User::factory()->create();
    $olderSession = securitySession($user, 'older-session', NEW_DEVICE_CHROME_AGENT);
    $originSession = securitySession($user, 'origin-session', NEW_DEVICE_FIREFOX_AGENT);
    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'New device sign-in',
        'message_key' => 'notifications.account.new_device_message',
        'params' => [
            'device' => 'Firefox 152.0, Windows',
            'location' => 'Local network',
            'time' => '24.07.2026 12:00',
        ],
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'origin_user_device_id' => $originSession->getKey(),
        'created_at' => now(),
    ]);
    DB::table('notification_recipient_session_targets')->insert([
        'notification_recipient_id' => $recipient->getKey(),
        'user_device_id' => $olderSession->getKey(),
    ]);
    $futureSession = securitySession($user, 'future-session', NEW_DEVICE_FIREFOX_AGENT);

    $olderView = new NotificationService(
        app(DeviceSessionService::class),
        newDeviceRequest($user, 'older-session', NEW_DEVICE_CHROME_AGENT),
    );
    $originView = new NotificationService(
        app(DeviceSessionService::class),
        newDeviceRequest($user, 'origin-session', NEW_DEVICE_FIREFOX_AGENT),
    );
    $futureView = new NotificationService(
        app(DeviceSessionService::class),
        newDeviceRequest($user, 'future-session', NEW_DEVICE_FIREFOX_AGENT),
    );

    expect($olderView->recentForUser($user))->toHaveCount(1)
        ->and($originView->recentForUser($user))->toBe([])
        ->and($originView->unreadCount($user))->toBe(0)
        ->and($futureView->recentForUser($user))->toBe([])
        ->and($futureView->unreadCount($user))->toBe(0);

    Event::assertDispatched(
        UserNotificationsUpdated::class,
        function (UserNotificationsUpdated $event) use (
            $user,
            $olderSession,
            $originSession,
            $futureSession,
            $recipient,
        ): bool {
            $payload = $event->broadcastWith();

            return $event->broadcastOn()->name === 'private-users.'.$user->getKey().'.notifications'
                && $payload['excludedDeviceId'] === $originSession->getKey()
                && $payload['targetDeviceIds'] === [$olderSession->getKey()]
                && data_get($payload, "countsByDeviceId.{$olderSession->getKey()}.unreadCount") === 1
                && data_get($payload, "countsByDeviceId.{$originSession->getKey()}.unreadCount") === 0
                && data_get($payload, "countsByDeviceId.{$futureSession->getKey()}.unreadCount") === 0
                && data_get($payload, 'notification.excludedDeviceId') === $originSession->getKey()
                && data_get($payload, 'notification.uuid') === $recipient->notification->uuid;
        },
    );
});

it('finalizes remember-cookie restoration through the centralized login contract', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $request = newDeviceRequest($user, 'remembered-session', NEW_DEVICE_CHROME_AGENT);

    (new NotifyNewDeviceSignIn($request, app(AuthenticatedSessionService::class)))
        ->handle(new Login('web', $user, true));

    $session = UserDevice::query()->where('user_id', $user->getKey())->sole();
    $event = LoginEvent::query()->where('user_id', $user->getKey())->sole();

    expect($session->signed_in_at)->not->toBeNull()
        ->and($event->successful)->toBeTrue()
        ->and($event->auth_method)->toBe('remember_cookie')
        ->and($event->user_device_id)->toBe($session->getKey())
        ->and(UserKnownDevice::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('claims parallel remember-cookie finalization once across regenerated sessions', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $guard = Auth::guard('web');
    $recallerName = $guard->getRecallerName();
    $recaller = 'same-bounded-recaller-'.bin2hex(random_bytes(8));
    $firstRequest = newDeviceRequest($user, 'remembered-session-a', NEW_DEVICE_CHROME_AGENT);
    $secondRequest = newDeviceRequest($user, 'remembered-session-b', NEW_DEVICE_CHROME_AGENT);
    $firstRequest->cookies->set($recallerName, $recaller);
    $secondRequest->cookies->set($recallerName, $recaller);

    (new NotifyNewDeviceSignIn($firstRequest, app(AuthenticatedSessionService::class)))
        ->handle(new Login('web', $user, true));
    (new NotifyNewDeviceSignIn($secondRequest, app(AuthenticatedSessionService::class)))
        ->handle(new Login('web', $user, true));

    expect(LoginEvent::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(Notification::query()->count())->toBe(1);
});

it('suppresses known-device enrollment, audit, and alerts during impersonation', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $request = newDeviceRequest($user, 'impersonated-session');
    $request->attributes->set(NotifyNewDeviceSignIn::IMPERSONATION_ATTRIBUTE, true);

    (new NotifyNewDeviceSignIn($request, app(AuthenticatedSessionService::class)))
        ->handle(new Login('web', $user, false));

    expect(UserKnownDevice::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0)
        ->and(LoginEvent::query()->count())->toBe(0);
});

it('delivers the security alert to linked Telegram exactly once', function (): void {
    Queue::fake();
    Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);
    config()->set('edugames.notifications.telegram.enabled', true);
    config()->set('edugames.notifications.telegram.bot_token', '123456:test-token');
    config()->set('edugames.notifications.telegram.bot_username', 'EduGamesTestBot');
    config()->set('edugames.notifications.telegram.webhook_secret', str_repeat('s', 32));

    $user = User::factory()->create(['locale' => 'uz']);
    $session = securitySession($user, 'telegram-origin-session', NEW_DEVICE_FIREFOX_AGENT);
    TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => '8801',
        'telegram_chat_id' => '8801',
        'active_identity' => '8801:8801',
        'locale' => 'uz',
        'categories' => ['system'],
        'linked_at' => now(),
    ]);

    app(KnownDeviceSignInService::class)->review(
        newDeviceRequest($user, 'telegram-origin-session', NEW_DEVICE_FIREFOX_AGENT, str_repeat('C', 43)),
        $user,
        $session,
    );

    $recipient = NotificationRecipient::query()->sole();
    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);
    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

    expect(data_get($recipient->notification->params, 'delivery.telegram'))->toBeTrue()
        ->and(NotificationDeliveryAttempt::query()
            ->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)
            ->where('state', NotificationDeliveryAttempt::STATE_SENT)
            ->count())->toBe(1);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => str_contains(
        (string) data_get($request->data(), 'text'),
        __('notifications.account.new_device_title', locale: 'uz'),
    ));
    Http::assertSent(fn ($request): bool => ! str_contains(
        (string) data_get($request->data(), 'text'),
        '10.20.30.40',
    ) && str_contains((string) data_get($request->data(), 'text'), '10.20.30.x'));
});

it('keeps new-device translation placeholders aligned in all five locales', function (): void {
    $expected = [':device', ':location', ':time'];

    $keys = [
        'notifications.account.new_device_message',
        'notifications.account.known_device_message',
    ];

    foreach ($keys as $key) {
        foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
            $message = __($key, locale: $locale);
            preg_match_all('/:[A-Za-z_]+/', $message, $matches);

            expect($matches[0])->toBe($expected);
        }
    }
});

/**
 * QA-02 (`reports/full-audit/2026-09-28-qa-02.md`): the panel guard restores a remembered
 * session through the same `Login` event, and that restore is finalized like the public one:
 * a login-history row and the known-device review.
 */
it('finalizes a panel remember-cookie restoration like the public one', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $request = newDeviceRequest($user, 'remembered-panel-session', NEW_DEVICE_CHROME_AGENT);

    (new NotifyNewDeviceSignIn($request, app(AuthenticatedSessionService::class)))
        ->handle(new Login('admin', $user, true));

    $session = UserDevice::query()->where('user_id', $user->getKey())->sole();
    $event = LoginEvent::query()->where('user_id', $user->getKey())->sole();

    expect($event->successful)->toBeTrue()
        ->and($event->auth_method)->toBe('remember_cookie')
        ->and($event->user_device_id)->toBe($session->getKey())
        ->and(UserKnownDevice::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('claims parallel panel remember-cookie finalization once on the panel guard recaller', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $recallerName = Auth::guard('admin')->getRecallerName();
    $recaller = 'same-panel-recaller-'.bin2hex(random_bytes(8));
    $firstRequest = newDeviceRequest($user, 'remembered-panel-a', NEW_DEVICE_CHROME_AGENT);
    $secondRequest = newDeviceRequest($user, 'remembered-panel-b', NEW_DEVICE_CHROME_AGENT);
    $firstRequest->cookies->set($recallerName, $recaller);
    $secondRequest->cookies->set($recallerName, $recaller);

    (new NotifyNewDeviceSignIn($firstRequest, app(AuthenticatedSessionService::class)))
        ->handle(new Login('admin', $user, true));
    (new NotifyNewDeviceSignIn($secondRequest, app(AuthenticatedSessionService::class)))
        ->handle(new Login('admin', $user, true));

    expect(LoginEvent::query()->where('user_id', $user->getKey())->where('auth_method', 'remember_cookie')->count())->toBe(1);
});
