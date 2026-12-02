<?php

namespace App\Services\Billing;

use App\Enums\SubscriptionStatus;
use App\Exceptions\ReminderClaimClampedException;
use App\Jobs\SendSubscriptionReminderEmailJob;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\Providers\ClickCardTokenGateway;
use App\Services\Games\ContentFreeze;
use App\Support\Localization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubscriptionReminderService
{
    /**
     * Days before the period ends, then days after it ended. The win-back offsets
     * are negative so both directions share one claim row shape and one unique key
     * (O-28); `subscription_reminder_sends.days` is signed for exactly that.
     */
    public const REMIND_BEFORE = [3, 1, 0];

    public const WIN_BACK_AFTER = [-1, -7, -30];

    /**
     * The post-expiry message keys, owned here and read by every channel that
     * must refuse them (O-149, O-255): a win-back variant added anywhere else
     * would reach a channel this set was built to close.
     */
    public const POST_EXPIRY_MESSAGE_KEYS = [
        'default' => 'notifications.billing.subscription_lapsed_message',
        'freeze' => 'notifications.billing.subscription_lapsed_freeze_message',
    ];

    public const PLAN_CHANGE_NOTICE_DAYS = [3, 0];

    public const PLAN_CHANGE_CHARGE = 'charge';

    public const PLAN_CHANGE_PAID = 'paid';

    public const PLAN_CHANGE_GIFT = 'gift';

    public const HELD_RENEWAL_DAYS = -999;

    private const HELD_NOTICE_MAX_AGE_DAYS = 30;

    public function __construct(
        private readonly ContentFreeze $freeze,
        private readonly ClickCardTokenGateway $cards,
    ) {}

    public function sendDueReminders(): int
    {
        $count = $this->sendHeldRenewalNotices();

        foreach ([...self::REMIND_BEFORE, ...self::WIN_BACK_AFTER] as $days) {
            $count += $this->sendForDays($days);
        }

        return $count;
    }

    private function sendForDays(int $days): int
    {
        $start = now()->copy()->addDays($days)->startOfDay();
        $end = now()->copy()->addDays($days)->endOfDay();
        $sent = 0;

        Subscription::query()
            ->with(['user', 'plan'])
            ->when($days >= 0, fn (Builder $live) => $live->whereIn('status', SubscriptionStatus::accessGrantingValues()))
            ->when($days >= 0 && $this->cards->recurringEnabled(), fn (Builder $live) => $live->where(fn (Builder $due) => $due
                ->whereNot(fn (Builder $renewing) => $this->renewingLocally($renewing))
                ->orWhereExists(fn ($open) => $open->selectRaw('1')
                    ->from('payment_intents')
                    ->whereColumn('payment_intents.user_id', 'subscriptions.user_id')
                    ->whereIn('payment_intents.status', ['pending', 'expired'])
                    ->where('payment_intents.metadata->renewal_origin', true)
                    ->whereColumn('payment_intents.metadata->renewal_subscription_id', 'subscriptions.id'))))
            // The period end of an auto-renewing provider subscription is the date it
            // renews, not the date access stops, so warning about it states the opposite
            // of what happens. A cancelled or non-renewing one still expires and is kept.
            ->whereNot(fn (Builder $renewing) => $renewing->renewingWithProvider())
            // The free grant does not expire: FreeSubscriptionService re-opens its
            // window, so warning about that date states the opposite of what happens.
            ->whereHas('plan', fn (Builder $plan) => $plan->where('code', '!=', FreeSubscriptionService::PLAN_CODE))
            ->where(function ($query) use ($start, $end): void {
                $query->whereBetween('current_period_ends_at', [$start, $end])
                    ->orWhere(function ($legacy) use ($start, $end): void {
                        $legacy->whereNull('current_period_ends_at')
                            ->whereBetween('ends_at', [$start, $end]);
                    });
            })
            ->chunkById(100, function ($subscriptions) use ($days, &$sent): void {
                foreach ($subscriptions as $subscription) {
                    if (! $subscription->user) {
                        continue;
                    }

                    // A win-back chases an account that did not return. Buying again
                    // moves a different row into an access-granting status, and that
                    // account must never be told its plan ended.
                    if ($days < 0 && $this->holdsPaidAccess($subscription->user)) {
                        continue;
                    }

                    if ($days >= 0 && $this->renewsLocally($subscription)) {
                        continue;
                    }

                    $planChange = $days >= 0 ? $this->planChangeAhead($subscription) : null;

                    if ($days >= 0 && ! $planChange instanceof Subscription && $this->coverageContinues($subscription)) {
                        continue;
                    }

                    if ($planChange instanceof Subscription && ! in_array($days, self::PLAN_CHANGE_NOTICE_DAYS, true)) {
                        continue;
                    }

                    try {
                        DB::transaction(function () use ($subscription, $days, $planChange, &$sent): void {
                            // Unique-constraint claim: parallel runs both reach here, but the
                            // database accepts exactly one row per (subscription, days, period).
                            $periodKey = (string) $subscription->effectivePeriodEndsAt()?->format('Y-m-d');
                            $claimed = DB::table('subscription_reminder_sends')->insertOrIgnore([
                                'subscription_id' => $subscription->getKey(),
                                'days' => $days,
                                'period_key' => $periodKey,
                                'created_at' => now(),
                            ]);

                            if ($claimed === 0) {
                                return;
                            }

                            // MySQL's `IGNORE` clamps an out-of-range value and still reports the
                            // insert as a success, so a negative offset written before the column was
                            // widened lands as 0: the account is told its plan ends today and that
                            // period's day-0 claim is spent. Read the claim back instead of trusting
                            // the count, and roll the whole act back rather than send the wrong notice.
                            if ($days < 0 && ! DB::table('subscription_reminder_sends')
                                ->where('subscription_id', $subscription->getKey())
                                ->where('days', $days)
                                ->where('period_key', $periodKey)
                                ->exists()) {
                                throw new ReminderClaimClampedException;
                            }

                            $locale = $subscription->user->locale ?: app()->getLocale();
                            $sets = $planChange instanceof Subscription ? 0 : $this->freeze->wouldFreezeCount([(int) $subscription->user->getKey()]);
                            [$titleKey, $messageKey, $messageParams] = $this->notificationKeys($subscription, $days, $sets, $planChange);
                            $notification = Notification::query()->create([
                                'sender_type' => Notification::SENDER_TYPE_SYSTEM,
                                'type' => $days < 0 || $planChange instanceof Subscription ? 'info' : 'warning',
                                'title' => __($titleKey, $messageParams, $locale),
                                'message' => __($messageKey, $messageParams, $locale),
                                'message_key' => $messageKey,
                                'link' => $planChange instanceof Subscription
                                    ? route('dashboard', ['locale' => $locale])
                                    : route('pricing.index', ['locale' => $locale]),
                                'params' => [
                                    'subscription_id' => $subscription->getKey(),
                                    'days' => $days,
                                    'period_key' => $periodKey,
                                    ...$messageParams,
                                ],
                                'created_at' => now(),
                            ]);

                            $recipient = NotificationRecipient::query()->create([
                                'notification_id' => $notification->getKey(),
                                'user_id' => $subscription->user->getKey(),
                                'created_at' => now(),
                            ]);

                            // O-149: a win-back reaches the account in-app only. It is bulk
                            // re-engagement, and the transactional rail has no audience gate.
                            if ($days >= 0) {
                                $delivery = NotificationDeliveryAttempt::query()->firstOrCreate(
                                    [
                                        'notification_recipient_id' => $recipient->getKey(),
                                        'channel' => NotificationDeliveryAttempt::CHANNEL_EMAIL,
                                    ],
                                    [
                                        'state' => NotificationDeliveryAttempt::STATE_PENDING,
                                        'context' => [
                                            'kind' => 'subscription_reminder',
                                            'subscription_id' => (int) $subscription->getKey(),
                                            'days' => $days,
                                            'period_key' => $periodKey,
                                            // The figure the notification froze, so the mail cannot
                                            // name a different one for the same sweep.
                                            'sets' => $sets,
                                            'next_subscription_id' => $planChange?->getKey(),
                                        ],
                                    ],
                                );

                                DB::afterCommit(fn () => SendSubscriptionReminderEmailJob::dispatch((int) $delivery->getKey()));
                            }

                            $sent++;
                        });
                    } catch (ReminderClaimClampedException) {
                        Log::error('billing.reminder.claim_clamped', [
                            'subscription_id' => (int) $subscription->getKey(),
                            'days' => $days,
                        ]);
                    }
                }
            });

        return $sent;
    }

    public function heldRenewalIntent(Subscription $subscription): ?PaymentIntent
    {
        if (Subscription::query()->whereKey($subscription->getKey())->grantingAt(now())->exists()) {
            return null;
        }

        $intent = $this->currentRenewalIntent($subscription);

        return $intent instanceof PaymentIntent
            && app(CheckoutService::class)->isHeldRenewal($intent)
            && ! ($subscription->user instanceof User && $this->holdsPaidAccess($subscription->user))
                ? $intent
                : null;
    }

    public function currentRenewalIntent(Subscription $subscription): ?PaymentIntent
    {
        $intent = $this->unresolvedRenewalIntent($subscription);

        return $intent instanceof PaymentIntent && $this->renewsThisPeriod($subscription, $intent) ? $intent : null;
    }

    private function unresolvedRenewalIntent(Subscription $subscription): ?PaymentIntent
    {
        return PaymentIntent::query()
            ->unresolvedRenewal()
            ->where('user_id', $subscription->user_id)
            ->where('metadata->renewal_subscription_id', $subscription->getKey())
            ->latest('id')
            ->first();
    }

    private function sendHeldRenewalNotices(): int
    {
        $sent = 0;

        PaymentIntent::query()
            ->unresolvedRenewal()
            ->where('created_at', '>=', now()->subDays(self::HELD_NOTICE_MAX_AGE_DAYS))
            ->chunkById(100, function ($intents) use (&$sent): void {
                foreach ($intents as $intent) {
                    try {
                        $sent += (int) $this->sendHeldRenewalNotice($intent);
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                }
            });

        return $sent;
    }

    private function sendHeldRenewalNotice(PaymentIntent $intent): bool
    {
        $subscription = Subscription::query()
            ->with(['user', 'plan'])
            ->whereKey((int) data_get($intent->metadata, 'renewal_subscription_id'))
            ->first();

        if (! $subscription instanceof Subscription
            || ! $subscription->user instanceof User
            || ! $this->heldRenewalIntent($subscription)?->is($intent)) {
            return false;
        }

        return DB::transaction(function () use ($subscription, $intent): bool {
            $claimed = DB::table('subscription_reminder_sends')->insertOrIgnore([
                'subscription_id' => $subscription->getKey(),
                'days' => self::HELD_RENEWAL_DAYS,
                'period_key' => (string) $intent->public_id,
                'created_at' => now(),
            ]);

            if ($claimed === 0) {
                return false;
            }

            $user = $subscription->user;
            $locale = $user->locale ?: app()->getLocale();
            $params = ['plan' => $subscription->plan?->name ?: __('pricing.title')];
            $notification = Notification::query()->create([
                'sender_type' => Notification::SENDER_TYPE_SYSTEM,
                'type' => 'warning',
                'title' => __('notifications.billing.subscription_renewal_held_title', $params, $locale),
                'message' => __('notifications.billing.subscription_renewal_held_message', $params, $locale),
                'message_key' => 'notifications.billing.subscription_renewal_held_message',
                'link' => Localization::path('/pricing', $locale),
                'params' => ['subscription_id' => $subscription->getKey(), 'payment_intent_id' => $intent->getKey(), ...$params],
                'created_at' => now(),
            ]);
            $recipient = NotificationRecipient::query()->create([
                'notification_id' => $notification->getKey(),
                'user_id' => $user->getKey(),
                'created_at' => now(),
            ]);
            $delivery = NotificationDeliveryAttempt::query()->firstOrCreate(
                ['notification_recipient_id' => $recipient->getKey(), 'channel' => NotificationDeliveryAttempt::CHANNEL_EMAIL],
                [
                    'state' => NotificationDeliveryAttempt::STATE_PENDING,
                    'context' => [
                        'kind' => 'subscription_reminder',
                        'subscription_id' => (int) $subscription->getKey(),
                        'days' => self::HELD_RENEWAL_DAYS,
                        'period_key' => (string) $intent->public_id,
                    ],
                ],
            );

            DB::afterCommit(fn () => SendSubscriptionReminderEmailJob::dispatch((int) $delivery->getKey()));

            return true;
        });
    }

    /**
     * The warning names how many sets the fallback allowance would leave read-only
     * (O-77(d)), and says nothing about it when the answer is zero: an account with
     * nothing to freeze keeps the copy it has always received.
     */
    private function notificationKeys(Subscription $subscription, int $days, int $sets, ?Subscription $planChange = null): array
    {
        $plan = $subscription->plan?->name ?: __('pricing.title');
        $date = $subscription->effectivePeriodEndsAt()?->format('d.m.Y');

        $prefix = 'notifications.billing.subscription';

        if ($planChange instanceof Subscription) {
            return [
                $prefix.match (true) {
                    $days === 0 && $this->planChangeKind($planChange) === self::PLAN_CHANGE_CHARGE => '_plan_change_today_charge_title',
                    $days === 0 => '_plan_change_today_title',
                    default => '_plan_change_title',
                },
                $prefix.match (true) {
                    $days === 0 && $this->planChangeKind($planChange) === self::PLAN_CHANGE_CHARGE => '_plan_change_today_charge_message',
                    $days === 0 => '_plan_change_today_message',
                    $this->planChangeKind($planChange) === self::PLAN_CHANGE_CHARGE => '_plan_change_charge_message',
                    default => '_plan_change_message',
                },
                [
                    'current' => $plan,
                    'date' => $date,
                    'next' => $planChange->plan?->name ?: __('pricing.title'),
                    'end' => $planChange->effectivePeriodEndsAt()?->format('d.m.Y'),
                ],
            ];
        }
        $params = ['plan' => $plan, 'date' => $date];

        if ($sets > 0) {
            $params['sets'] = $sets;
        }

        if ($days < 0) {
            return [
                $prefix.'_lapsed_title',
                self::POST_EXPIRY_MESSAGE_KEYS[$sets > 0 ? 'freeze' : 'default'],
                $params,
            ];
        }

        if ($days === 0) {
            return [
                $prefix.'_ends_today_title',
                $prefix.($sets > 0 ? '_ends_today_freeze_message' : '_ends_today_message'),
                $params,
            ];
        }

        return [
            $prefix.'_expiring_title',
            $prefix.($sets > 0 ? '_expiring_freeze_message' : '_expiring_message'),
            [...$params, 'days' => $days],
        ];
    }

    /**
     * Any live entitlement above the free tier, read the way `User::activeSubscription()`
     * reads access: a local period lapses by date while its status stays `active`.
     */
    public function holdsPaidAccess(User $user): bool
    {
        return Subscription::query()
            ->where('user_id', $user->getKey())
            ->grantingAt(now())
            ->whereHas('plan', fn (Builder $plan) => $plan->where('code', '!=', FreeSubscriptionService::PLAN_CODE))
            ->exists();
    }

    /**
     * @param  Collection<int, Subscription>|null  $rows
     */
    public function coverageContinues(Subscription $subscription, ?Collection $rows = null, bool $beyondReminderWindow = false): bool
    {
        $end = $subscription->effectivePeriodEndsAt();

        if ($end === null) {
            return false;
        }

        $rows ??= SubscriptionQueue::rowsForUser((int) $subscription->user_id);
        $queued = SubscriptionQueue::queuedBehind($subscription, rows: $rows);
        $coverageEnd = $queued->last()?->effectivePeriodEndsAt() ?? $end;

        if ($coverageEnd->greaterThan($end)
            && (! $beyondReminderWindow || $coverageEnd->greaterThan(now()->addDays(max(self::REMIND_BEFORE))->endOfDay()))) {
            return true;
        }

        $head = SubscriptionQueue::head($subscription, $rows);
        $candidates = $head->is($subscription) ? $queued : $queued->push($head);

        return $candidates->contains(fn (Subscription $candidate): bool => $this->renewsLocally($candidate));
    }

    /**
     * @param  Collection<int, Subscription>|null  $rows
     */
    public function planChangeAhead(Subscription $subscription, ?Collection $rows = null): ?Subscription
    {
        $rows ??= SubscriptionQueue::rowsForUser((int) $subscription->user_id);
        $next = SubscriptionQueue::queuedBehind($subscription, rows: $rows)
            ->first(fn (Subscription $queued): bool => ! SubscriptionQueue::isZeroLength($queued) || $this->renewsLocally($queued));

        if (! $next instanceof Subscription) {
            $head = SubscriptionQueue::head($subscription, $rows);
            $next = ! $head->is($subscription) && $this->renewsLocally($head) ? $head : null;
        }

        return $next instanceof Subscription && (int) $next->plan_id !== (int) $subscription->plan_id ? $next : null;
    }

    public function planChangeKind(Subscription $next): string
    {
        $paid = Payment::query()
            ->where('subscription_id', $next->getKey())
            ->where('status', 'paid')
            ->where('amount_minor', '>', 0)
            ->where('is_synthetic', false);
        $start = $next->current_period_starts_at;

        if ($this->renewsLocally($next)) {
            $renewedAhead = $start !== null
                && ! SubscriptionQueue::isZeroLength($next)
                && $start->isFuture()
                && (clone $paid)->where('created_at', '>=', $start->copy()->subDays(max(1, (int) config('edugames.payments.click.recurring_renew_before_days', 1))))->exists();

            return $renewedAhead ? self::PLAN_CHANGE_PAID : self::PLAN_CHANGE_CHARGE;
        }

        return $paid->exists() ? self::PLAN_CHANGE_PAID : self::PLAN_CHANGE_GIFT;
    }

    public function renewsLocally(Subscription $subscription): bool
    {
        return (bool) $subscription->auto_renew
            && $subscription->payment_method_id !== null
            && $this->cards->recurringEnabled()
            && $this->renewingLocally(Subscription::query()->whereKey($subscription->getKey()))->exists()
            && ! $this->renewalStalled($subscription);
    }

    private function renewalStalled(Subscription $subscription): bool
    {
        $intent = $this->unresolvedRenewalIntent($subscription);

        return $intent instanceof PaymentIntent && ! $this->renewsThisPeriod($subscription, $intent);
    }

    private function renewsThisPeriod(Subscription $subscription, PaymentIntent $intent): bool
    {
        $ownEnd = $subscription->effectivePeriodEndsAt() ?? $subscription->current_period_ends_at;
        $coverageEnd = SubscriptionQueue::coverageEnd($subscription) ?? ($ownEnd ? CarbonImmutable::instance($ownEnd) : null);

        return (string) data_get($intent->metadata, 'renewal_period') === $coverageEnd?->format('Y-m-d H:i:s');
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    private function renewingLocally(Builder $query): Builder
    {
        return $query->locallyRenewed()
            ->where('auto_renew', true)
            ->whereNotNull('renewal_amount_minor')
            ->where('renewal_amount_minor', '>', 0)
            ->whereHas('paymentMethod', fn (Builder $card) => $card
                ->where('status', PaymentMethod::STATUS_ACTIVE)
                ->where(fn (Builder $expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', now())));
    }
}
