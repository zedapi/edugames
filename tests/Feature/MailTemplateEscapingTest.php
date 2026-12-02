<?php

use App\Mail\Auth\AdminPasswordChangedMail;
use App\Models\User;
use Illuminate\Support\Facades\Blade;

it('escapes recipient names in auth email greetings', function (string $template): void {
    $source = file_get_contents(resource_path("views/emails/auth/{$template}.blade.php"));

    expect($source)->toContain('{{ $greeting }}')
        ->not->toContain('{!! $greeting !!}');

    $rendered = Blade::render('{{ $greeting }}', [
        'greeting' => 'Dear <img src=x onerror=alert(1)>,',
    ]);

    expect($rendered)->toContain('&lt;img')
        ->not->toContain('<img');
})->with(['code', 'welcome']);

it('delivers uz apostrophes unescaped in the plain-text part', function (): void {
    $notice = (string) __('auth.mail.admin_password_changed_security_notice', [], 'uz');

    expect($notice)->toContain("'");

    (new AdminPasswordChangedMail(
        new User(['name' => 'Recipient', 'email' => 'recipient@example.test', 'locale' => 'uz']),
        new User(['name' => 'Administrator', 'email' => 'staff@example.test']),
    ))
        ->assertSeeInText($notice)
        ->assertDontSeeInText('&#039;');
});

it('delivers ru copy and interpolated names unescaped in the plain-text part', function (): void {
    $mail = new AdminPasswordChangedMail(
        new User(['name' => "O'Brien & Sons", 'email' => 'recipient@example.test', 'locale' => 'ru']),
        new User(['name' => 'Administrator', 'email' => 'staff@example.test']),
    );

    $mail->assertSeeInText((string) __('auth.mail.password_reset_link_greeting', ['name' => "O'Brien & Sons"], 'ru'))
        ->assertSeeInText((string) __('auth.mail.admin_password_changed_intro', ['actor' => 'Administrator'], 'ru'))
        ->assertDontSeeInText('&#039;')
        ->assertDontSeeInText('&amp;');
});

/**
 * The broadcast text part is the one every bulk recipient with a plain-text
 * client reads. It carried `{{ }}`, so uz copy arrived as `o&#039;qituvchi`.
 */
it('delivers broadcast copy unescaped in the plain-text part', function (): void {
    $user = new User(['name' => 'Recipient', 'email' => 'recipient@example.test', 'locale' => 'uz']);
    $note = (string) __('notifications.email.category_note_opt_out', [
        'category' => App\Enums\EmailNotificationCategory::Updates->label('uz'),
    ], 'uz');

    expect($note)->toContain("'");

    (new App\Mail\Notifications\BroadcastNotificationMail(
        "O'qituvchilar & maktablar",
        'Preheader',
        "Assalomu alaykum, o'qituvchi",
        '<p>Body</p>',
        "Yangi o'yin & darslik qo'shildi",
        'https://edugames.uz/a?x=1&y=2',
        "Ko'rish",
        App\Support\EmailUnsubscribeLink::url($user->forceFill(['id' => 1]), App\Enums\EmailNotificationCategory::Updates),
        'uz',
        App\Enums\EmailNotificationCategory::Updates,
        'ref.1',
        [],
    ))
        ->assertSeeInText("Yangi o'yin & darslik qo'shildi")
        ->assertSeeInText($note)
        ->assertDontSeeInText('&#039;')
        ->assertDontSeeInText('&amp;');
});

it('never uses an html-escaping echo in a plain-text mail view', function (): void {
    $views = glob(resource_path('views/emails/*/*-text.blade.php'));

    expect($views)->not->toBeEmpty();

    $offenders = array_map('basename', array_filter(
        $views,
        static fn (string $view): bool => str_contains((string) file_get_contents($view), '{{'),
    ));

    expect(array_values($offenders))->toBe([]);
});

it('keeps escaping the html part of the same mailable', function (): void {
    (new AdminPasswordChangedMail(
        new User(['name' => "O'Brien & Sons", 'email' => 'recipient@example.test', 'locale' => 'ru']),
        new User(['name' => 'Administrator', 'email' => 'staff@example.test']),
    ))->assertSeeInHtml("O'Brien & Sons");
});
