<?php

use App\Rules\SafeNotificationLink;
use App\Support\NotificationLink;
use Illuminate\Support\Facades\Validator;

it('rejects javascript notification links', function (): void {
    $validator = Validator::make([
        'link' => 'javascript:alert(1)',
    ], [
        'link' => [new SafeNotificationLink],
    ]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('link'))->toBe(__('admin.validation.notification_link_invalid'));
});

it('rejects data notification links', function (): void {
    $validator = Validator::make([
        'link' => 'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
    ], [
        'link' => [new SafeNotificationLink],
    ]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('link'))->toBe(__('admin.validation.notification_link_invalid'));
});

it('accepts https notification links', function (): void {
    $validator = Validator::make([
        'link' => 'https://example.com/payments',
    ], [
        'link' => [new SafeNotificationLink],
    ]);

    expect($validator->fails())->toBeFalse()
        ->and(NotificationLink::toSafeHref('https://example.com/payments'))->toBe('https://example.com/payments')
        ->and(NotificationLink::opensInNewTab('https://example.com/payments'))->toBeTrue();
});

it('accepts app relative notification links', function (): void {
    $validator = Validator::make([
        'link' => '/dashboard',
    ], [
        'link' => [new SafeNotificationLink],
    ]);

    expect($validator->fails())->toBeFalse()
        ->and(NotificationLink::toSafeHref('/dashboard'))->toBe('/dashboard')
        ->and(NotificationLink::opensInNewTab('/dashboard'))->toBeFalse();
});

/**
 * The dashboard banner renders this helper's return as a bare href, so the authority forms the
 * notification body refuses have to be refused here too, or one product carries two href
 * allow-checks that disagree. The browser removes tab, LF and CR before it parses, so the tab
 * spelling is the same input as the bare "//" one.
 */
it('refuses the off-origin authority forms the notification body refuses', function (string $link): void {
    $validator = Validator::make(['link' => $link], ['link' => [new SafeNotificationLink]]);

    expect(NotificationLink::toSafeHref($link))->toBeNull()
        ->and(NotificationLink::toFrontendUrl($link))->toBeNull()
        ->and($validator->fails())->toBeTrue();
})->with([
    '//evil.example/p',
    '///evil.example/p',
    'backslash authority' => '/\\evil.example/p',
    'tab before the slash authority' => "/\t/evil.example/p",
    'tab before the backslash authority' => "/\t\\evil.example/p",
]);

it('accepts any http or https host and refuses every other scheme', function (string $link, bool $accepted): void {
    expect(NotificationLink::toSafeHref($link))->toBe($accepted ? $link : null)
        ->and(NotificationLink::isValid($link))->toBe($accepted);
})->with([
    'own host' => ['https://edugames.uz/pricing', true],
    'another host' => ['https://partner.example/offer?x=1#top', true],
    'another host over http' => ['http://partner.example:8080/offer', true],
    'app path' => ['/pricing', true],
    'ftp' => ['ftp://partner.example/file', false],
    'mail address' => ['mailto:info@partner.example', false],
    'no scheme' => ['partner.example/offer', false],
    'script' => ['javascript:void(0)', false],
]);

it('renders only sanitized links in the admin notification infolist', function (): void {
    $source = file_get_contents(app_path('Filament/Resources/Notifications/Schemas/NotificationInfolist.php'));

    expect(NotificationLink::toSafeHref('javascript:alert(1)'))->toBeNull()
        ->and(NotificationLink::toSafeHref('https://example.com/secure'))->toBe('https://example.com/secure')
        ->and($source)->toContain('NotificationLink::toSafeHref')
        ->toContain('target="_blank" rel="noopener noreferrer"');
});
