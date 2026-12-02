<?php

use App\Enums\EmailNotificationCategory;
use App\Mail\Notifications\BroadcastNotificationMail;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Services\Notifications\EmailNotificationDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();

    config()->set('edugames.notifications.email.broadcast_enabled', true);
    config()->set('edugames.notifications.email.broadcast_frozen', false);
    config()->set('mail.return_path.address', 'bounce@edugames.uz');
    config()->set('edugames.notifications.email.webhook_secret', 'feedback-secret');
});

/**
 * Drives the real delivery path and hands back the HTML part the recipient's client renders,
 * because the defect is the delivery service's choice of source field, not the template.
 */
function broadcastBodyHtml(string $message): string
{
    $user = User::factory()->create();
    $user->forceFill(['email_verified_at' => now(), 'is_ban' => false])->save();

    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'info',
        'title' => 'Plan update',
        'message' => $message,
        'params' => ['delivery' => ['email' => true, 'email_category' => EmailNotificationCategory::Updates->value]],
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Mail::fake();

    app(EmailNotificationDeliveryService::class)->sendForRecipient(
        NotificationRecipient::query()->where('notification_id', $notification->getKey())->firstOrFail()
    );

    $captured = '';

    Mail::assertSent(BroadcastNotificationMail::class, function (BroadcastNotificationMail $mail) use (&$captured): bool {
        $captured = $mail->bodyHtml;

        return true;
    });

    return $captured;
}

/**
 * The web surface refuses a protocol-relative href because the browser resolves it against the
 * page scheme and leaves the origin. The mail body was built from the unsanitized `message`
 * field instead of the checked one, so the form the web refuses was delivered intact.
 */
it('refuses in the mail body the href the web surface refuses', function (string $href): void {
    $body = broadcastBodyHtml('<p>See <a href="'.$href.'">the notice</a></p>');

    expect($body)->not->toContain($href)
        ->and($body)->not->toContain('evil.example');
})->with([
    '//evil.example/p',
    '///evil.example/p',
    'tab before the slash authority' => "/\t/evil.example/p",
    'entity-spelled tab before the slash authority' => '/&Tab;/evil.example/p',
]);

/**
 * The stored body is HTML, so an "&" the administrator typed is stored as "&amp;". The browser and
 * the mail client both decode it once, so a check that reads the source spelling and re-escapes it
 * delivers "&amp;amp;" and the second parameter arrives named "amp;from".
 */
it('keeps the in-product links the copy actually uses', function (string $href): void {
    expect(broadcastBodyHtml('<p>Read <a href="'.$href.'">support</a></p>'))->toContain('href="'.$href.'"');
})->with([
    '/support',
    'https://edugames.uz/en/support',
    'https://edugames.uz/en/support?plan=pro&amp;from=mail',
]);

/**
 * Born green by construction, and disclosed as such: it pins the remedy shape the owner chose.
 * Sending `messageHtml` would also close the href hole, but it narrows the tag set to
 * <a><b><strong><code><em><i>, so a composed broadcast would arrive with its headings, lists and
 * quotes stripped and its sentences glued together. This case reddens if that remedy is adopted.
 */
it('keeps the rich formatting an administrator composed', function (): void {
    $body = broadcastBodyHtml('<h2>Heading</h2><ul><li>First</li><li>Second</li></ul><blockquote>Note</blockquote>');

    expect($body)->toContain('<h2>Heading</h2>')
        ->and($body)->toContain('<li>First</li>')
        ->and($body)->toContain('<blockquote>Note</blockquote>');
});
