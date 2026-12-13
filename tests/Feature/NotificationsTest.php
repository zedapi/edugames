<?php

use App\Events\UserNotificationsUpdated;
use App\Models\MediaAsset;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Profile;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Support\UserProfileData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('broadcasting.default', 'null');
});

it('defaults actor-less notifications to the system sender without resolving a model', function () {
    $notification = Notification::query()->create([
        'type' => 'info',
        'title' => 'System default',
        'message' => 'Actor-less notification.',
        'created_at' => now(),
    ]);

    $notification = Notification::query()
        ->with('sender')
        ->findOrFail($notification->getKey());

    expect($notification->sender_type)->toBe(Notification::SENDER_TYPE_SYSTEM)
        ->and($notification->sender_id)->toBeNull()
        ->and($notification->sender)->toBeNull();

    expect(Notification::query()->findOrFail($notification->getKey())->sender)->toBeNull();
});

it('applies the system sender default to direct database inserts', function () {
    $uuid = (string) Str::uuid();

    DB::table('notifications')->insert([
        'uuid' => $uuid,
        'type' => 'info',
        'title' => 'Database default',
        'message' => 'Direct insert.',
        'created_at' => now(),
    ]);

    expect(DB::table('notifications')->where('uuid', $uuid)->value('sender_type'))
        ->toBe(Notification::SENDER_TYPE_SYSTEM);
});

it('lists only the authenticated users notifications and marks them all as read', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $ownNotification = Notification::query()->create([
        'type' => 'info',
        'title' => 'Mening xabarim',
        'message' => 'Bu foydalanuvchining notification xabari.',
        'created_at' => now(),
    ]);

    $otherNotification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'Begona xabar',
        'message' => 'Bu boshqa foydalanuvchi uchun.',
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $ownNotification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $otherNotification->getKey(),
        'user_id' => $otherUser->getKey(),
        'created_at' => now(),
    ]);

    $this->actingAs($user)
        ->get('/uz/notifications')
        ->assertOk()
        ->assertSee('Mening xabarim')
        ->assertSee(__('notifications.delete_confirm_title'))
        ->assertSee(__('notifications.delete_confirm_text'))
        ->assertSee(__('notifications.delete_confirm_no'))
        ->assertDontSee('Begona xabar');

    $this->actingAs($user)
        ->post('/uz/notifications/mark-all-read')
        ->assertRedirect('/uz/notifications');

    expect(NotificationRecipient::query()
        ->where('notification_id', $ownNotification->getKey())
        ->where('user_id', $user->getKey())
        ->firstOrFail()
        ->read_at)->not->toBeNull();

    expect(NotificationRecipient::query()
        ->where('notification_id', $otherNotification->getKey())
        ->where('user_id', $otherUser->getKey())
        ->firstOrFail()
        ->read_at)->toBeNull();
});

it('marks all notifications as read over json without requiring a page reload', function () {
    $user = User::factory()->create();

    $notification = Notification::query()->create([
        'type' => 'info',
        'title' => 'Navbar xabar',
        'message' => 'Navbar ichida o`qiladi.',
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    $this->actingAs($user)
        ->postJson('/uz/notifications/mark-all-read')
        ->assertOk()
        ->assertJsonPath('unreadCount', 0)
        ->assertJsonPath('totalCount', 1);

    expect(NotificationRecipient::query()
        ->where('notification_id', $notification->getKey())
        ->where('user_id', $user->getKey())
        ->firstOrFail()
        ->read_at)->not->toBeNull();
});

it('opens a notification by uuid and marks it as read', function () {
    $user = User::factory()->create();

    $notification = Notification::query()->create([
        'type' => 'success',
        'title' => 'UUID notification',
        'message' => 'To`liq notification matni.',
        'created_at' => now(),
    ]);

    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    $this->actingAs($user)
        ->get('/uz/notifications/'.$notification->uuid)
        ->assertOk()
        ->assertSee('UUID notification')
        ->assertSee('To`liq notification matni.');

    expect($recipient->fresh()->read_at)->not->toBeNull();
});

it('soft deletes a notification only for the authenticated user', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $notification = Notification::query()->create([
        'type' => 'info',
        'title' => 'Delete me',
        'message' => 'This notification should be hidden for one user.',
        'created_at' => now(),
    ]);

    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    $otherRecipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $otherUser->getKey(),
        'created_at' => now(),
    ]);

    $this->actingAs($user)
        ->deleteJson('/uz/notifications/'.$notification->uuid)
        ->assertOk()
        ->assertJson([
            'unreadCount' => 0,
            'totalCount' => 0,
        ]);

    expect($recipient->fresh()->is_delete)->toBeTrue()
        ->and($otherRecipient->fresh()->is_delete)->toBeFalse()
        ->and(Notification::query()->find($notification->getKey()))->not->toBeNull();

    $this->actingAs($user)
        ->get('/uz/notifications')
        ->assertOk()
        ->assertDontSee('Delete me');

    $this->actingAs($user)
        ->get('/uz/notifications/'.$notification->uuid)
        ->assertNotFound();
});

it('does not show a zero notification summary on the empty notifications page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/notifications')
        ->assertOk()
        ->assertSee('notifications.length === 0', false)
        ->assertDontSee('0 ta bildirishnoma');
});

it('dispatches a realtime event when a notification recipient is created', function () {
    Event::fake([UserNotificationsUpdated::class]);

    $user = User::factory()->create();

    $notification = Notification::query()->create([
        'type' => 'info',
        'title' => 'Realtime notification',
        'message' => 'Realtime notification body.',
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    Event::assertDispatched(UserNotificationsUpdated::class);
});

it('builds clean uuid avatar urls for realtime notification payloads', function () {
    $sender = User::factory()->create();
    $recipientUser = User::factory()->create();

    Storage::disk('local')->put('avatars/'.$sender->getKey().'/sender.webp', 'avatar');

    $asset = MediaAsset::query()->create([
        'user_id' => $sender->getKey(),
        'disk' => 'local',
        'path' => 'avatars/'.$sender->getKey().'/sender.webp',
        'original_name' => 'sender.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 6,
        'kind' => 'avatar',
    ]);

    Profile::query()->create([
        'user_id' => $sender->getKey(),
        'avatar_media_id' => $asset->getKey(),
        'display_name' => $sender->name,
        'locale' => 'uz',
    ]);

    $notification = Notification::query()->create([
        'sender_type' => User::class,
        'sender_id' => $sender->getKey(),
        'type' => 'info',
        'title' => 'Realtime avatar notification',
        'message' => 'Avatar URL should stay valid in realtime payloads.',
        'created_at' => now(),
    ]);

    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $recipientUser->getKey(),
        'created_at' => now(),
    ]);

    $payload = app(NotificationService::class)->presentRecipientById((int) $recipient->getKey());

    expect($payload)->not->toBeNull()
        ->and($payload['senderAvatarUrl'])->toStartWith('/uz/images/'.$asset->uuid)
        ->and($payload['senderAvatarUrl'])->not->toContain('.webp')
        // The avatar resolver is self-scoped, so a refresh URL for another account both
        // published that account's internal id to every recipient and refreshed the
        // wrong face. The sender's id must not appear anywhere in the payload.
        ->and($payload['senderAvatarRefreshUrl'])->toBeNull()
        ->and(json_encode($payload))->not->toContain('/api/v1/users/'.$sender->getKey().'/avatar-url')
        ->and(UserProfileData::defaultAvatarUrl())->toBe('/images/placeholders/default.svg');
});

it('uses sender icons instead of placeholder avatars for system and admin notifications', function () {
    $user = User::factory()->create();

    $systemNotification = Notification::query()->create([
        'sender_type' => 'system',
        'type' => 'success',
        'title' => 'System message',
        'message' => 'System body.',
        'created_at' => now(),
    ]);

    $adminNotification = Notification::query()->create([
        'sender_type' => 'admin',
        'type' => 'info',
        'title' => 'Admin message',
        'message' => 'Admin body.',
        'created_at' => now(),
    ]);

    $systemRecipient = NotificationRecipient::query()->create([
        'notification_id' => $systemNotification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    $adminRecipient = NotificationRecipient::query()->create([
        'notification_id' => $adminNotification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    $service = app(NotificationService::class);
    $systemPayload = $service->presentRecipientById((int) $systemRecipient->getKey());
    $adminPayload = $service->presentRecipientById((int) $adminRecipient->getKey());

    expect($systemPayload['senderAvatarUrl'])->toBeNull()
        ->and($systemPayload['senderIcon'])->toBe('notification')
        ->and($systemPayload['senderKind'])->toBe('system')
        ->and($adminPayload['senderAvatarUrl'])->toBeNull()
        ->and($adminPayload['senderIcon'])->toBe('admin-panel')
        ->and($adminPayload['senderKind'])->toBe('admin');
});

it('publishes the verified sender state for notifications and exposes the badge on every notification surface', function () {
    $sender = User::factory()->create(['is_verified' => true]);
    $recipientUser = User::factory()->create();
    $notification = Notification::query()->create([
        'sender_type' => User::class,
        'sender_id' => $sender->getKey(),
        'type' => 'info',
        'title' => 'Verified sender',
        'message' => 'This message has a verified sender.',
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $recipientUser->getKey(),
        'created_at' => now(),
    ]);

    $payload = app(NotificationService::class)->presentRecipient($recipient);

    expect($payload['senderIsVerified'])->toBeTrue();

    $dropdown = file_get_contents(resource_path('views/components/header/notification-dropdown.blade.php'));
    $index = file_get_contents(resource_path('views/pages/notifications/index.blade.php'));
    $show = file_get_contents(resource_path('views/pages/notifications/show.blade.php'));

    expect($dropdown)->toContain('notification.senderIsVerified')
        ->and($index)->toContain('notification.senderIsVerified')
        ->and($show)->toContain("\$notification['senderIsVerified']")
        ->and($show)->toContain('images/icons/verified.svg');
});

it('ships the notification sound as a static file that no php route claims', function () {
    expect(is_file(public_path('assets/notification/new-notification.mp3')))->toBeTrue();

    $this->get('/assets/notification/new-notification.mp3')->assertNotFound();
});

it('keeps notification details and target links as separate actions in list templates', function () {
    $dropdownView = file_get_contents(resource_path('views/components/header/notification-dropdown.blade.php'));
    $indexView = file_get_contents(resource_path('views/pages/notifications/index.blade.php'));

    expect($dropdownView)
        ->toContain(':href="notification.detailUrl"')
        ->toContain(':href="notification.linkUrl"')
        ->not->toContain('notification.targetUrl || notification.detailUrl');

    // The full notifications page now opens the detail view for every row; the target
    // ("Havolaga o'tish") action lives on the detail page only, not in the list.
    expect($indexView)
        ->toContain(':href="notification.detailUrl"')
        ->not->toContain(':href="notification.linkUrl"')
        ->not->toContain('notification.targetUrl || notification.detailUrl');
});

/**
 * The Filament rich editor stores block HTML with no newline between the blocks, and every reader
 * splits on "\n" before strip_tags(), which substitutes no whitespace for a tag. Without a
 * separator at the block boundary the whole body arrives as one run of glued words.
 */
it('keeps an administrator-composed body readable on every surface', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'info',
        'title' => 'Plan update',
        'message' => '<h2>Heading</h2><p>First paragraph.</p><ul><li>Alpha</li><li>Beta</li></ul>',
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $presented = app(NotificationService::class)->recentForUser($user, 5)[0];

    expect($presented['messageHtml'])->toBe('<p>Heading</p><p>First paragraph.</p><p>Alpha</p><p>Beta</p>')
        ->and($presented['messagePlain'])->toBe("Heading\nFirst paragraph.\nAlpha\nBeta")
        ->and($presented['previewHtml'] ?? null)->toBe('Heading');
});

it('keeps push previews on the outcome line while preserving links for plain text delivery', function (): void {
    $user = User::factory()->create(['locale' => 'en', 'name' => 'Dilnoza']);
    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'Payment update',
        'message' => "Hello, {$user->name}\nYour payment needs attention.\n<a href=\"/support\">Contact the help desk</a>",
        'created_at' => now(),
    ]);

    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $presented = app(NotificationService::class)->presentRecipient($recipient);

    expect($presented['preview'])->toBe('Your payment needs attention.')
        ->and($presented['messagePlain'])->toBe("Hello, {$user->name}\nYour payment needs attention.\nContact the help desk: /support")
        ->and($presented['preview'])->not->toContain('/support');
});

it('localizes stored organization notifications and derives their title key', function (): void {
    $user = User::factory()->create(['locale' => 'en', 'name' => 'Dilnoza']);
    $notification = Notification::query()->create([
        'type' => 'success',
        'title' => 'Old title',
        'message' => 'Old message',
        'message_key' => 'organization.notifications.seat_activated',
        'params' => [
            'actor' => 'Alex',
            'organization' => 'Green School',
        ],
        'created_at' => now(),
    ]);

    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $presented = app(NotificationService::class)->presentRecipient($recipient);

    expect($presented['title'])->toBe(__('organization.notifications.seat_activated_title', [], 'en'))
        ->and($presented['message'])->toBe(__('organization.notifications.seat_activated', [
            'actor' => 'Alex',
            'organization' => 'Green School',
            'name' => 'Dilnoza',
            'thanks' => __('notifications.common.thanks_service', [], 'en'),
        ], 'en'))
        ->and($presented['message'])->not->toContain(':actor')
        ->and($presented['message'])->not->toContain(':organization')
        ->and($presented['preview'])->toBe('Alex added you to Green School. Your plan now comes through the school.');
});

it('backfills the shared gratitude line for an older keyed notification row', function (): void {
    $user = User::factory()->create(['locale' => 'uz', 'name' => 'Dilnoza']);
    $notification = Notification::query()->create([
        'type' => 'success',
        'title' => 'Old title',
        'message' => 'Old message',
        'message_key' => 'notifications.billing.payment_success_started_message',
        'params' => [
            'tarifname' => 'Premium',
            'expire_date' => '31.12.2026',
            'amount' => '100 000',
            'currency' => "so'm",
            'payment_id' => 'PAY-1',
            'provider' => 'Card',
            'platform' => 'EduGames.uz',
        ],
        'created_at' => now(),
    ]);

    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $presented = app(NotificationService::class)->presentRecipient($recipient);

    expect($presented['message'])->toContain(__('notifications.common.thanks_choice', [], 'uz'))
        ->and($presented['message'])->not->toContain(':thanks');
});

// The detail page kept its only h1 in the body beside the sender avatar and put
// a bare text link where every other page has its header (O-377).
it('gives the notification page one header with the title and a back tile', function () {
    $user = User::factory()->create();

    $notification = Notification::query()->create([
        'type' => 'success',
        'title' => 'PLUS tarifi biriktirildi',
        'message' => 'Tabriklaymiz.',
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    $html = (string) $this->actingAs($user)
        ->get('/uz/notifications/'.$notification->uuid)
        ->assertOk()
        ->getContent();

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('dashboard-page-tile--back')
        ->and($html)->toContain('dashboard-page-title');
});
