<?php

use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * The notification body is rendered raw at resources/views/pages/notifications/show.blade.php:176,
 * and it interpolates an administrator's display name. The sanitizer is the only thing between that
 * name and the reader, so the boundary is asserted through the presented payload rather than by
 * calling the private method.
 */
function presentedNotificationBody(string $message): string
{
    $user = User::factory()->create(['email_verified_at' => now()]);

    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'success',
        'title' => 'Plan activated',
        'message' => $message,
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return (string) app(NotificationService::class)->recentForUser($user, 5)[0]['messageHtml'];
}

/**
 * A protocol-relative href starts with "/", so an allow-check that tests only for a leading slash
 * accepts it; the browser then resolves it against the page's scheme and leaves the origin. The
 * grant copy places the administrator's name one line above a genuine support link, so an injected
 * link lands exactly where the copy has taught the reader to trust one.
 *
 * The URL parser removes tab, LF and CR before it parses, so the last three cases spell those
 * authority forms with a tab in front, which Chromium strips and resolves off-origin exactly like
 * the two above them. The parser decodes the attribute before it strips, so the entity spelling is
 * the same input and gets its own row. LF and CR get no case: normalizeMessageFormatting() folds
 * them to "\n" and the line is split, so they never reach the allow-check and a case for them
 * would pass whatever the allow-check does.
 */
it('refuses an href the browser would resolve against another origin', function (string $href): void {
    $html = presentedNotificationBody('assigned by <a href="'.$href.'">Confirm here</a>');

    expect($html)->toContain('href="#"')
        ->and($html)->not->toContain($href);
})->with([
    '//evil.example/p',
    '///evil.example/p',
    '/\\evil.example/p',
    'tab before the slash authority' => "/\t/evil.example/p",
    'tab before the backslash authority' => "/\t\\evil.example/p",
    'entity-spelled tab before the slash authority' => '/&Tab;/evil.example/p',
]);

/**
 * The stored body is HTML, so an "&" the administrator typed is stored as "&amp;". The browser
 * decodes it once, so a check that reads the source spelling and re-escapes it emits "&amp;amp;"
 * and the second parameter arrives named "amp;from".
 */
it('keeps the in-product links the copy actually uses', function (string $href): void {
    expect(presentedNotificationBody('<a href="'.$href.'">contact us</a>'))
        ->toContain('href="'.$href.'"');
})->with([
    '/support',
    '/en/support',
    'https://edugames.uz/en/support',
    'http://localhost/en/support',
    'https://edugames.uz/en/support?plan=pro&amp;from=mail',
]);

it('still strips every scripting vector from an administrator-controlled name', function (string $payload): void {
    $html = presentedNotificationBody('assigned by '.$payload);

    expect($html)->not->toContain('onerror')
        ->and($html)->not->toContain('onmouseover')
        ->and($html)->not->toContain('javascript:')
        ->and($html)->not->toContain('<script');
})->with([
    '<script>alert(1)</script>',
    '<img src=x onerror=alert(1)>',
    '<a href="javascript:alert(1)">x</a>',
    '<a href="/ok" onmouseover="alert(1)">x</a>',
]);
