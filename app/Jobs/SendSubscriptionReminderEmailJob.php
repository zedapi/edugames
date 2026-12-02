<?php

namespace App\Jobs;

use App\Enums\SubscriptionStatus;
use App\Mail\Billing\SubscriptionReminderMail;
use App\Models\NotificationDeliveryAttempt;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\SubscriptionReminderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class SendSubscriptionReminderEmailJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    public function __construct(
        private readonly int $deliveryAttemptId,
    ) {}

    public function handle(): void
    {
        $attempt = NotificationDeliveryAttempt::query()
            ->with('recipient')
            ->find($this->deliveryAttemptId);

        if (! $attempt instanceof NotificationDeliveryAttempt || $attempt->channel !== NotificationDeliveryAttempt::CHANNEL_EMAIL) {
            return;
        }

        if (! NotificationDeliveryAttempt::claim((int) $attempt->getKey())) {
            return;
        }

        $attempt->refresh();

        $context = is_array($attempt->context) ? $attempt->context : [];
        $subscriptionId = (int) ($context['subscription_id'] ?? 0);
        // -1 is a live win-back offset, so an absent or unreadable value must land
        // outside both offset sets rather than on one of them.
        $days = is_numeric($context['days'] ?? null) ? (int) $context['days'] : PHP_INT_MIN;
        $periodKey = trim((string) ($context['period_key'] ?? ''));
        $frozenSets = is_numeric($context['sets'] ?? null) ? max(0, (int) $context['sets']) : 0;

        if ($this->isWinBack($days)) {
            $this->suppress($attempt, 'win_back_in_app_only');

            return;
        }

        $subscription = Subscription::query()
            ->with(['user', 'plan'])
            ->whereKey($subscriptionId)
            ->first();

        $reminders = app(SubscriptionReminderService::class);

        if ($days === SubscriptionReminderService::HELD_RENEWAL_DAYS) {
            if (! $subscription instanceof Subscription || (string) $reminders->heldRenewalIntent($subscription)?->public_id !== $periodKey) {
                $this->suppress($attempt, 'stale_subscription');

                return;
            }

            $this->send($attempt, $subscription, $days, 0, null);

            return;
        }

        $expectedNext = (int) ($context['next_subscription_id'] ?? 0);
        $planChange = $subscription instanceof Subscription ? $reminders->planChangeAhead($subscription) : null;

        if (! $subscription instanceof Subscription
            || ! $this->subscriptionStillMatches($subscription, $days, $periodKey)
            || (int) $planChange?->getKey() !== $expectedNext
            || ($expectedNext === 0 && $reminders->coverageContinues($subscription))) {
            $this->suppress($attempt, 'stale_subscription');

            return;
        }

        $this->send($attempt, $subscription, $days, $frozenSets, $planChange);
    }

    private function send(NotificationDeliveryAttempt $attempt, Subscription $subscription, int $days, int $frozenSets, ?Subscription $planChange): void
    {
        $user = $subscription->user;

        if (! $user instanceof User || trim((string) $user->email) === '') {
            $this->suppress($attempt, 'missing_recipient_email');

            return;
        }

        try {
            // sendNow: this is already a queued job, and SubscriptionReminderMail is ShouldQueue,
            // so send() would enqueue a second job and markSent() below would record a delivery
            // that never happened.
            Mail::to((string) $user->email, (string) ($user->name ?: $user->username))
                ->locale($user->preferredLocale())
                ->sendNow(new SubscriptionReminderMail($subscription, $days, $frozenSets, $planChange));
        } catch (Throwable $e) {
            $this->failForRetry($attempt, 'mail_send_failed', $e);
        }

        $attempt->markSent();
    }

    private function subscriptionStillMatches(Subscription $subscription, int $days, string $periodKey): bool
    {
        if ($periodKey === '') {
            return false;
        }

        $grantsAccess = in_array($subscription->statusValue(), SubscriptionStatus::accessGrantingValues(), true);

        if (! $grantsAccess || ! in_array($days, SubscriptionReminderService::REMIND_BEFORE, true)) {
            return false;
        }

        $endsAt = $subscription->effectivePeriodEndsAt();

        if (! $endsAt || $endsAt->format('Y-m-d') !== $periodKey) {
            return false;
        }

        return $endsAt->isBetween(
            now()->copy()->addDays($days)->startOfDay(),
            now()->copy()->addDays($days)->endOfDay(),
        );
    }

    private function isWinBack(int $days): bool
    {
        return in_array($days, SubscriptionReminderService::WIN_BACK_AFTER, true);
    }

    private function suppress(NotificationDeliveryAttempt $attempt, string $code): void
    {
        $attempt->markSuppressed($code);
    }

    private function failForRetry(NotificationDeliveryAttempt $attempt, string $code, Throwable $e): never
    {
        $attempt->markFailed($code, $this->backoff[min((int) $attempt->attempts, count($this->backoff) - 1)] ?? 60);

        Log::warning('notifications.email.subscription_reminder_failed', [
            'delivery_attempt_id' => (int) $attempt->getKey(),
            'notification_recipient_id' => (int) $attempt->notification_recipient_id,
            'exception' => $e::class,
        ]);

        throw new RuntimeException('subscription_reminder_email_failed', previous: $e);
    }
}
