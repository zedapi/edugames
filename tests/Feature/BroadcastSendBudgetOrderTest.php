<?php

use App\Enums\EmailNotificationCategory;
use App\Exceptions\BroadcastBudgetExhausted;
use App\Models\EmailSuppression;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Services\Notifications\BroadcastSendBudget;
use App\Services\Notifications\EmailAudienceResolver;
use App\Services\Notifications\EmailNotificationDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

function budgetRecipient(User $user): NotificationRecipient
{
    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'info',
        'title' => 'Budget order',
        'message' => 'Budget order body',
        'params' => ['delivery' => ['email' => true, 'email_category' => EmailNotificationCategory::Updates->value]],
        'created_at' => now(),
    ]);

    return NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);
}

function budgetUser(): User
{
    $user = User::factory()->create();
    $user->forceFill(['email_verified_at' => now(), 'is_ban' => false])->save();

    return $user->fresh();
}

beforeEach(function (): void {
    Mail::fake();
    config()->set('edugames.notifications.email.broadcast_enabled', true);
    config()->set('edugames.notifications.email.broadcast_frozen', false);
    config()->set('mail.return_path.address', 'bounce@edugames.uz');
    config()->set('edugames.notifications.email.webhook_secret', 'feedback-secret');
    config()->set('edugames.notifications.email.per_minute', 1000);
    config()->set('edugames.notifications.email.daily_limit', 10);
});

/**
 * The warm-up ceiling is a count of sends. A recipient who is never mailed must not
 * spend a slot the day's ceiling then denies to one who would have received it.
 */
it('spends no send budget on a recipient the gate refuses', function (): void {
    $user = budgetUser();
    app(EmailAudienceResolver::class)->suppress((string) $user->email, EmailSuppression::REASON_BOUNCE);

    $recipient = budgetRecipient($user->fresh());

    app(EmailNotificationDeliveryService::class)->sendForRecipient($recipient);

    expect(app(BroadcastSendBudget::class)->sentToday())->toBe(0);
    Mail::assertNothingSent();
});

it('spends one slot for a recipient that is actually mailed', function (): void {
    $recipient = budgetRecipient(budgetUser());

    app(EmailNotificationDeliveryService::class)->sendForRecipient($recipient);

    expect(app(BroadcastSendBudget::class)->sentToday())->toBe(1);
});

/**
 * A budget refusal is a wait, not a try: counting it would let a low warm-up ceiling walk
 * an attempt to MAX_ATTEMPTS without one delivery ever being offered to the mail host.
 */
it('does not burn a delivery attempt when the ceiling refuses the send', function (): void {
    config()->set('edugames.notifications.email.daily_limit', 1);

    $spent = budgetRecipient(budgetUser());
    app(EmailNotificationDeliveryService::class)->sendForRecipient($spent);

    $blocked = budgetRecipient(budgetUser());

    expect(fn () => app(EmailNotificationDeliveryService::class)->sendForRecipient($blocked))
        ->toThrow(BroadcastBudgetExhausted::class);

    $attempt = NotificationDeliveryAttempt::query()
        ->where('notification_recipient_id', $blocked->getKey())
        ->firstOrFail();

    expect($attempt->state)->toBe(NotificationDeliveryAttempt::STATE_PENDING)
        ->and((int) $attempt->attempts)->toBe(0)
        ->and($attempt->next_retry_at)->not->toBeNull();
});

/**
 * The slot is taken before it is judged, so a refusal has to hand it back. Without that
 * the per-minute ceiling would quietly eat the day's dial: a rate-limited minute would
 * spend daily budget on messages that never left.
 */
it('gives the day slot back when the per-minute ceiling refuses', function (): void {
    config()->set('edugames.notifications.email.daily_limit', 10);
    config()->set('edugames.notifications.email.per_minute', 1);

    $budget = app(BroadcastSendBudget::class);

    expect($budget->claim())->toBeNull()
        ->and($budget->claim())->toBeGreaterThan(0)
        ->and($budget->sentToday())->toBe(1)
        ->and($budget->remainingToday())->toBe(9);
});

it('hands out exactly the day ceiling and no slot more', function (): void {
    config()->set('edugames.notifications.email.daily_limit', 3);
    config()->set('edugames.notifications.email.per_minute', 100);

    $budget = app(BroadcastSendBudget::class);
    $granted = 0;

    foreach (range(1, 6) as $ignored) {
        if ($budget->claim() === null) {
            $granted++;
        }
    }

    expect($granted)->toBe(3)
        ->and($budget->sentToday())->toBe(3)
        ->and($budget->remainingToday())->toBe(0);
});
