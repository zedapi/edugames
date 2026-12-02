<?php

use App\Mail\Billing\AdminSubscriptionGrantedMail;
use App\Mail\Billing\SubscriptionReminderMail;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\SubscriptionLifecycleMailService;
use Illuminate\Support\Facades\Mail;

it('constructs and renders without the fatal locale() override', function (): void {
    // Before the fix, autoloading this class fataled: a private locale() narrowed
    // the visibility of Mailable::locale(). This exercises envelope() + content().
    $mail = new SubscriptionReminderMail(new Subscription, 3);

    expect($mail->envelope()->subject)->toBeString()->not->toBe('');
    expect($mail->content()->view)->toBe('emails.billing.subscription-reminder');
});

it('renders the same-day reminder variant', function (): void {
    $mail = new SubscriptionReminderMail(new Subscription, 0);

    expect($mail->envelope()->subject)->toBeString()->not->toBe('');
});

it('queues email reminders for both requested billing offsets', function (): void {
    Mail::fake();

    $user = new User([
        'name' => 'Reminder Recipient',
        'email' => 'recipient@example.test',
        'locale' => 'en',
    ]);
    $subscription = (new Subscription)->setRelation('user', $user);
    $service = app(SubscriptionLifecycleMailService::class);

    expect($service->queueReminder($subscription, 3))->toBeTrue()
        ->and($service->queueReminder($subscription, 1))->toBeTrue();

    Mail::assertQueued(SubscriptionReminderMail::class, 2);
    Mail::assertQueued(SubscriptionReminderMail::class, fn (SubscriptionReminderMail $mail): bool => $mail->days === 3);
    Mail::assertQueued(SubscriptionReminderMail::class, fn (SubscriptionReminderMail $mail): bool => $mail->days === 1);
});

it('never exposes an administrator email as the actor label', function (): void {
    $target = new User([
        'name' => 'Recipient',
        'email' => 'recipient@example.test',
        'locale' => 'en',
    ]);
    $actor = new User([
        'name' => '',
        'email' => 'staff-secret@edugames.uz',
    ]);
    $subscription = (new Subscription)->setRelation('plan', new Plan([
        'code' => 'plus',
        'name' => 'Plus',
    ]));

    $content = (new AdminSubscriptionGrantedMail($target, $subscription, $actor))->content();
    $intro = (string) ($content->with['intro'] ?? '');

    expect($intro)->not->toContain('staff-secret@edugames.uz')
        ->and($intro)->toContain(__('notifications.senders.admin', [], 'en'));
});
